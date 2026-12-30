<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Exceptions\HolidayDataUnreadableException;
use Wttks\JaHoliday\Exceptions\HolidayDownloadException;
use Wttks\JaHoliday\Exceptions\HolidayUpdateRejectedException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\Listeners\SendHolidayUpdateMail;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;
use Wttks\JaHoliday\Review\RuleBasedReviewer;

/**
 * 内閣府の祝日 CSV を取得して storage に保存する。
 *
 * 1. ロックを取る（取得から保存まで。同時に走った更新で古いデータに巻き戻さない）
 * 2. 取得（HTTP 200 だけ）。--force=識別子 のときは取得せず、確認役が止めたときに取っておいた保留データを使う
 *    （識別子＝保留データの中身のハッシュ。止めたときの出力・メールに載せ、人が確かめたものと一致するときだけ入れる）
 * 3. 読み込み → データ全体の検証（HolidayDataValidator）→ 同梱より古いなら保存しない（使われないため）
 * 4. いまのデータと比べる。いまのデータの年の範囲で今日より前の日付が変わっていたら壊れたデータとして止める
 * 5. 変更が無ければ保存だけ。変更があれば確認役に渡す。止められたら保留データとして取っておく
 * 6. 確認役が終わった時点で日付が変わっていたら、過去の変更をもう一度確かめる
 * 7. 一時ファイルに書いてから差し替える。メール・イベントはロックを外してから出し、受け手やログの失敗は結果を変えない
 *
 * 「今日」は日本時間（日本の祝日の更新なので、アプリのタイムゾーンに左右されない）。
 */
class HolidayUpdater
{
    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_UPDATED = 'updated';

    /** 「今日」を決めるタイムゾーン */
    public const TIMEZONE = 'Asia/Tokyo';

    /**
     * @param  Closure(): HolidayChangeReviewer  $reviewer  確認役（変更があるときだけ作る。作れなければ機械判定に戻す）
     */
    public function __construct(
        private readonly JaHoliday $holidays,
        private readonly HolidayCsvParser $parser,
        private readonly HolidayDataValidator $validator,
        private readonly Closure $reviewer,
        private readonly RuleBasedReviewer $fallbackReviewer,
        private readonly Dispatcher $events,
        private readonly SendHolidayUpdateMail $mailer,
        private readonly string $sourceUrl,
        private readonly int $timeout,
    ) {}

    /**
     * 確認役が止めたデータの置き場所（--force で取り込む）
     */
    public function pendingPath(): string
    {
        return $this->holidays->storagePath().'.pending';
    }

    /**
     * 保留データの識別子（中身の SHA-256 の先頭8文字）
     */
    public static function pendingId(string $raw): string
    {
        return substr(hash('sha256', $raw), 0, 8);
    }

    /**
     * @param  string|null  $forcePendingId  確認役が止めた保留データを、確認役を通さずに取り込む（その識別子）
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null}
     *
     * @throws HolidayDownloadException 取得・保存に失敗した（保留データが無い・識別子が違うときも）
     * @throws InvalidHolidayDataException 取得した CSV の中身がおかしい
     * @throws HolidayUpdateRejectedException 確認役が変更を認めなかった
     */
    public function update(?string $forcePendingId = null): array
    {
        try {
            $path = $this->holidays->storagePath();
            $this->ensureDirectory(dirname($path));
            $result = $this->withLock($path.'.lock', fn (): array => $this->run($path, $forcePendingId));
        } catch (HolidayUpdateRejectedException $e) {
            $this->notify(new HolidayUpdateRejected($e->changes, $e->review, $e->pendingId));
            throw $e;
        } catch (HolidayDownloadException|InvalidHolidayDataException $e) {
            $this->notify(new HolidayUpdateFailed($e->getMessage(), $e));
            throw $e;
        } catch (Throwable $e) {
            $wrapped = new HolidayDownloadException('祝日データの更新に失敗しました: '.$e->getMessage(), 0, $e);
            $this->notify(new HolidayUpdateFailed($wrapped->getMessage(), $e));
            throw $wrapped;
        }

        if ($result['status'] === self::STATUS_UPDATED && $result['review'] !== null) {
            $this->notify(new HolidaysUpdated($result['changes'], $result['review'], $forcePendingId !== null));
        }

        return $result;
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null}
     */
    private function run(string $path, ?string $forcePendingId): array
    {
        $force = $forcePendingId !== null;
        $raw = $force ? $this->readPending($forcePendingId) : $this->download();

        // 取得の後に「今日」を決める（取得中に日付が変わっても古い今日で比べない）
        $today = CarbonImmutable::now(self::TIMEZONE);
        $next = $this->parser->parse($raw);
        $this->validator->validate($next, $today);

        $nextLastYear = (int) substr((string) array_key_last($next), 0, 4);
        $bundledLastYear = (int) substr((string) array_key_last($this->holidays->bundled()), 0, 4);
        if ($nextLastYear < $bundledLastYear) {
            throw new InvalidHolidayDataException(
                "取得したデータは {$nextLastYear}年までで、同梱のデータ（{$bundledLastYear}年まで）より古いため保存しません（保存しても使われません）。"
            );
        }

        // ロックの中で、いまのデータを読み直して比べる
        $this->holidays->flush();
        $changes = new HolidayChangeSet($this->baseline(), $next, $today->format('Y-m-d'));

        $this->assertNoPastChanges($changes);

        $review = null;
        if (! $changes->isEmpty()) {
            $review = $force
                ? ReviewResult::approve('--force で保留データを取り込み（人が確認済み）', 'force')
                : $this->review($changes);

            $this->log('info', '[ja-holiday] 祝日データの変更', [
                'changes' => $changes->lines(),
                'approved' => $review->approved,
                'reviewer' => $review->reviewer,
                'fallback' => $review->fallback,
                'reason' => $review->reason,
                'evidence' => $review->evidence,
            ]);

            if (! $review->approved) {
                // 止めたデータを取っておき、人が確かめたら --force=識別子 でこれを取り込む
                $this->write($this->pendingPath(), $raw);
                throw new HolidayUpdateRejectedException($changes, $review, self::pendingId($raw));
            }

            // 確認役の間に日付が変わっていたら、過去になった変更が無いかもう一度確かめる
            $now = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
            if ($now !== $changes->today) {
                $this->assertNoPastChanges(new HolidayChangeSet($changes->current, $next, $now));
            }
        }

        // 変更が無くても、保存済みの中身が違う（未保存・壊れている・同梱より古い）なら書き直す
        if (! $changes->isEmpty() || ! is_file($path) || file_get_contents($path) !== $raw) {
            $this->write($path, $raw);
            $this->holidays->flush();
        }

        // 取り込めた（変更なしも含む）なら古い保留データは要らない。消せなくても保存は済んでいるので失敗にしない
        // （残った保留データは識別子が違えば --force で入らない）
        if (is_file($this->pendingPath()) && ! @unlink($this->pendingPath())) {
            $this->log('warning', '[ja-holiday] 古い保留データを消せませんでした', ['path' => $this->pendingPath()]);
        }

        return [
            'status' => $changes->isEmpty() ? self::STATUS_UNCHANGED : self::STATUS_UPDATED,
            'count' => count($next),
            'first_year' => (int) substr((string) array_key_first($next), 0, 4),
            'last_year' => $nextLastYear,
            'path' => $path,
            'changes' => $changes,
            'review' => $review,
        ];
    }

    private function download(): string
    {
        try {
            $response = Http::timeout($this->timeout)->get($this->sourceUrl);
        } catch (Throwable $e) {
            throw new HolidayDownloadException('祝日 CSV を取得できませんでした: '.$e->getMessage(), 0, $e);
        }

        // 206（部分応答）などは途中までの可能性があるので 200 だけ受け付ける
        if ($response->status() !== 200) {
            throw new HolidayDownloadException("祝日 CSV を取得できませんでした（HTTP {$response->status()}）。");
        }

        return $response->body();
    }

    private function readPending(string $id): string
    {
        $pending = $this->pendingPath();
        if (! is_file($pending)) {
            throw new HolidayDownloadException('取り込みを止めた保留データがありません（--force は確認役が止めたデータを取り込むときだけ使います）。');
        }

        try {
            $raw = file_get_contents($pending);
        } catch (Throwable $e) {
            throw new HolidayDownloadException("保留データを読めませんでした: {$pending}", 0, $e);
        }
        if ($raw === false) {
            throw new HolidayDownloadException("保留データを読めませんでした: {$pending}");
        }

        // 確かめたあとに別の取得で保留データが入れ替わっていたら入れない
        if (! hash_equals(self::pendingId($raw), strtolower(trim($id)))) {
            throw new HolidayDownloadException('保留データが、指定した識別子のものと違います（確かめた後に入れ替わった可能性があります）。最新のお知らせで内容と識別子を確かめてください。');
        }

        return $raw;
    }

    /**
     * いまのデータの年の範囲で、今日より前の日付が変わっていたら止める（--force でも）
     */
    private function assertNoPastChanges(HolidayChangeSet $changes): void
    {
        $past = $changes->pastDates();
        if ($past !== []) {
            throw new InvalidHolidayDataException(
                '今日より前の祝日が変わっています（'.implode('・', array_slice($past, 0, 5)).(count($past) > 5 ? ' ほか' : '').'）。取得したデータが壊れている可能性があるため保存しません。'
            );
        }
    }

    /**
     * 比べる基準＝いま使っているデータ。保存済みが壊れていたら同梱（新しいもので直せるように）。
     * 読めない（権限等）ときは中身が正しいかもしれないので、上書きせず止める
     *
     * @return array<string, string>
     */
    private function baseline(): array
    {
        try {
            return $this->holidays->all();
        } catch (HolidayDataUnreadableException $e) {
            throw $e;
        } catch (InvalidHolidayDataException $e) {
            $this->log('warning', '[ja-holiday] 保存済みの祝日 CSV が壊れているため、同梱の CSV と比べます', ['error' => $e->getMessage()]);

            return $this->holidays->bundled();
        }
    }

    /**
     * 確認役に渡す。確認役を作れない・確認役が例外を投げた（AI が使えない等）ときは機械判定に戻す
     */
    private function review(HolidayChangeSet $changes): ReviewResult
    {
        $name = '確認役';
        try {
            $reviewer = ($this->reviewer)();
            $name = $reviewer::class;

            return $reviewer->review($changes);
        } catch (Throwable $e) {
            $this->log('warning', '[ja-holiday] 確認役が使えないため機械判定に戻します', ['reviewer' => $name, 'error' => $e->getMessage()]);

            return $this->fallbackReviewer->review($changes)->asFallback($name.' が使えなかったため: '.$e->getMessage());
        }
    }

    /**
     * メールを送ってからイベントを出す。メールはイベントのリスナーにしない
     * （利用側のリスナーが先に例外を投げると、後のリスナーが呼ばれずメールが届かないため）。
     * どちらの失敗も更新の結果を変えない
     */
    private function notify(HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed $event): void
    {
        try {
            $this->mailer->handle($event);
        } catch (Throwable $e) {
            self::report($e);
        }

        try {
            $this->events->dispatch($event);
        } catch (Throwable $e) {
            self::report($e);
        }
    }

    /**
     * 例外を報告する。報告そのものが失敗しても更新の結果を変えない（PHP のエラーログに残す）
     */
    public static function report(Throwable $e): void
    {
        try {
            report($e);
        } catch (Throwable $reportFailure) {
            error_log('[ja-holiday] 例外を報告できませんでした: '.$e->getMessage().' / '.$reportFailure->getMessage());
        }
    }

    /**
     * ログに書く。ログが書けなくても更新は止めない（PHP のエラーログに残す）
     *
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        try {
            Log::log($level, $message, $context);
        } catch (Throwable $e) {
            error_log($message.'（ログに書けませんでした: '.$e->getMessage().'）');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLock(string $lockPath, callable $callback): mixed
    {
        $created = ! file_exists($lockPath);
        try {
            $handle = fopen($lockPath, 'c');
        } catch (Throwable $e) {
            throw new HolidayDownloadException("ロックファイルを開けませんでした: {$lockPath}", 0, $e);
        }
        if ($handle === false) {
            throw new HolidayDownloadException("ロックファイルを開けませんでした: {$lockPath}");
        }
        if ($created) {
            // 実行ユーザーが違っても開けるように（umask に左右されない）
            @chmod($lockPath, 0664);
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new HolidayDownloadException('別の祝日データの更新が実行中です。');
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function ensureDirectory(string $dir): void
    {
        try {
            if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new HolidayDownloadException("保存先のディレクトリを作れませんでした: {$dir}");
            }
        } catch (HolidayDownloadException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new HolidayDownloadException("保存先のディレクトリを作れませんでした: {$dir}", 0, $e);
        }
    }

    private function write(string $path, string $raw): void
    {
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));

        try {
            if (file_put_contents($tmp, $raw) !== strlen($raw)) {
                throw new HolidayDownloadException("祝日 CSV を書き込めませんでした: {$tmp}");
            }

            // 既存ファイルの権限を引き継ぐ（umask の違う実行ユーザーで読めなくなるのを防ぐ）
            chmod($tmp, is_file($path) ? (fileperms($path) & 0777) : 0644);

            if (! rename($tmp, $path)) {
                throw new HolidayDownloadException("祝日 CSV を保存できませんでした: {$path}");
            }
        } catch (HolidayDownloadException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new HolidayDownloadException("祝日 CSV を保存できませんでした: {$path}（{$e->getMessage()}）", 0, $e);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
