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
use Wttks\JaHoliday\Events\HolidayUpdateStaged;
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
 *    settle_days を設定していれば、認めた変更をすぐ保存せず「反映待ち」にし、同じ中身のまま日数が過ぎたら保存する
 *    （中身が変われば数え直し・変更が無くなれば捨てる・反映する日より前の日付の変更を含むなら待たない・--force は待たない）
 * 7. 一時ファイルに書いてから差し替える。メール・イベントはロックを外してから出し、受け手やログの失敗は結果を変えない
 *
 * 「今日」は日本時間（日本の祝日の更新なので、アプリのタイムゾーンに左右されない）。
 */
class HolidayUpdater
{
    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_UPDATED = 'updated';

    /** 変更を反映待ちにした（settle_days） */
    public const STATUS_STAGED = 'staged';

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
        private readonly int $settleDays = 0,
    ) {}

    /**
     * 反映待ちの記録の置き場所（中身のハッシュ・見つけた日・確認役の判断）
     */
    public function stagedPath(): string
    {
        return $this->holidays->storagePath().'.staged.json';
    }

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
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string}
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
            $this->notify(new HolidaysUpdated($result['changes'], $result['review'], $forcePendingId !== null, $result['note']));
        }
        if ($result['status'] === self::STATUS_STAGED && $result['newly_staged'] && $result['review'] !== null && $result['apply_on'] !== null) {
            $this->notify(new HolidayUpdateStaged($result['changes'], $result['review'], $result['apply_on']));
        }
        unset($result['newly_staged']);

        return $result;
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string}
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
        $applyOn = null;
        $note = '';
        if (! $changes->isEmpty()) {
            // 同じ中身を反映待ちにしてあれば、そのときの判断と見つけた日を使う（確認役を毎日呼ばない）
            $staged = $force || $this->settleDays === 0 ? null : $this->readStaged($raw, $changes->current);
            $since = $staged['since'] ?? $changes->today;

            if ($staged !== null) {
                $review = $staged['review'];
            } else {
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
                    // 止めたデータを取っておき、人が確かめたら --force=識別子 でこれを取り込む。
                    // 前の反映待ちは、より新しい取得に置き換わったので捨てる
                    $this->write($this->pendingPath(), $raw);
                    $this->discard($this->stagedPath());
                    throw new HolidayUpdateRejectedException($changes, $review, self::pendingId($raw));
                }
            }

            // 確認役の間に日付が変わっていたら、過去になった変更が無いかもう一度確かめる
            $now = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
            if ($now !== $changes->today) {
                $this->assertNoPastChanges(new HolidayChangeSet($changes->current, $next, $now));
            }

            if (! $force && $this->settleDays > 0) {
                $applyOn = CarbonImmutable::parse($since, self::TIMEZONE)->addDays($this->settleDays)->format('Y-m-d');
                // 反映する日より前の日付の変更を含むなら待たない（待つと、その日の判定が古いまま過ぎてしまう）
                $urgent = (string) $changes->firstDate() < $applyOn;

                if ($now < $applyOn && ! $urgent) {
                    if ($staged === null) {
                        $this->writeStaged($raw, $changes->current, $since, $review);
                    }

                    return $this->result(self::STATUS_STAGED, $next, $path, $changes, $review, $applyOn, '', $staged === null);
                }

                $note = $now < $applyOn
                    ? "反映する日（{$applyOn}）より前の日付の変更を含むため、待たずに反映しました。"
                    : "{$since} に見つけた変更を、{$this->settleDays}日待って反映しました。";
            }
        }

        // 変更が無くても、保存済みの中身が違う（未保存・壊れている・同梱より古い）なら書き直す
        if (! $changes->isEmpty() || ! is_file($path) || file_get_contents($path) !== $raw) {
            $this->write($path, $raw);
            $this->holidays->flush();
        }

        // 取り込めた（変更なしも含む）なら古い保留データ・反映待ちは要らない。消せなくても保存は済んでいるので失敗にしない
        // （残った保留データは識別子が違えば --force で入らない。反映待ちは中身が違えば使わない）
        $this->discard($this->pendingPath());
        $this->discard($this->stagedPath());

        return $this->result($changes->isEmpty() ? self::STATUS_UNCHANGED : self::STATUS_UPDATED, $next, $path, $changes, $review, $applyOn, $note);
    }

    /**
     * @param  array<string, string>  $next
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool}
     */
    private function result(string $status, array $next, string $path, HolidayChangeSet $changes, ?ReviewResult $review, ?string $applyOn, string $note, bool $newlyStaged = false): array
    {
        return [
            'status' => $status,
            'count' => count($next),
            'first_year' => (int) substr((string) array_key_first($next), 0, 4),
            'last_year' => (int) substr((string) array_key_last($next), 0, 4),
            'path' => $path,
            'changes' => $changes,
            'review' => $review,
            'apply_on' => $applyOn,
            'note' => $note,
            'newly_staged' => $newlyStaged,
        ];
    }

    private function discard(string $path): void
    {
        if (is_file($path) && ! @unlink($path)) {
            $this->log('warning', '[ja-holiday] 古いファイルを消せませんでした', ['path' => $path]);
        }
    }

    /**
     * 反映待ちの記録を読む。中身（ハッシュ）が今回の取得と違う・比べた元のデータが変わった・
     * 記録が壊れているときは null（数え直す。確認役が見ていない差分を、待った後に反映しないため）
     *
     * @param  array<string, string>  $current
     * @return array{since: string, review: ReviewResult}|null
     */
    private function readStaged(string $raw, array $current): ?array
    {
        $path = $this->stagedPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $review = is_array($data) ? ($data['review'] ?? null) : null;
        if (! is_array($data) || ! is_array($review)
            || ! is_string($data['sha256'] ?? null) || ! is_string($data['base'] ?? null) || ! is_string($data['since'] ?? null)
            || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $data['since']) !== 1
            || ($review['approved'] ?? null) !== true) {
            $this->log('warning', '[ja-holiday] 反映待ちの記録が読めないため数え直します', ['path' => $path]);

            return null;
        }

        if (! hash_equals($data['sha256'], hash('sha256', $raw)) || ! hash_equals($data['base'], self::baseHash($current))) {
            return null;
        }

        return [
            'since' => $data['since'],
            'review' => new ReviewResult(
                true,
                (string) ($review['reason'] ?? ''),
                (string) ($review['reviewer'] ?? ''),
                is_array($review['evidence'] ?? null) ? $review['evidence'] : [],
                (bool) ($review['fallback'] ?? false),
            ),
        ];
    }

    /**
     * @param  array<string, string>  $current
     */
    private static function baseHash(array $current): string
    {
        return hash('sha256', (string) json_encode($current, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, string>  $current
     */
    private function writeStaged(string $raw, array $current, string $since, ReviewResult $review): void
    {
        $this->write($this->stagedPath(), (string) json_encode([
            'sha256' => hash('sha256', $raw),
            'base' => self::baseHash($current),
            'since' => $since,
            'review' => [
                'approved' => $review->approved,
                'reason' => $review->reason,
                'reviewer' => $review->reviewer,
                'evidence' => $review->evidence,
                'fallback' => $review->fallback,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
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
    private function notify(HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed|HolidayUpdateStaged $event): void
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
