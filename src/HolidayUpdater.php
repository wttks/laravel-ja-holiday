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
use Wttks\JaHoliday\Events\HolidayUpdateStagedCancelled;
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
 *    （識別子＝保留データの中身のハッシュ。止めたときの出力・メールに載せる。記録と照らして、人が確かめた差分と同じときだけ入れる）
 * 3. 読み込み → データ全体の検証（HolidayDataValidator）→ 同梱より古いなら保存しない（使われないため）
 * 4. いまのデータと比べる。いまのデータの年の範囲で今日より前の日付が変わっていたら壊れたデータとして止める
 * 5. 変更が無ければ保存だけ。変更があれば確認役に渡す（止めている間は毎回聞き直す）
 * 6. settle_days を設定していれば、同じ中身が続いた日数（年末年始を除く）で決める
 *    - 確認役が認めた変更: 日数が過ぎるまで「反映待ち」。過ぎたら反映
 *    - 確認役が止めた変更: 毎回知らせる。内閣府のデータが同じまま日数が過ぎたら反映する（内閣府が直さなかった＝正しいとみなす）
 *    - 待つ間に日付が来る変更を含むなら、認めた変更はすぐ反映し、止めた変更は自動では反映しない（人が判断する）
 *    - 中身が変われば数え直し・変更が無くなれば捨てる・保存済みが壊れていれば認めた変更は待たない・--force は待たない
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
     * @param  list<string>  $excludedDays  待つ日数に数えない月日（'MM-DD'・既定は年末年始 12/29〜1/3）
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
        private readonly array $excludedDays = ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03'],
    ) {}

    /**
     * 見つけた変更の記録の置き場所（中身と比べた元のハッシュ・見つけた日・確認役の判断・保留データの識別子）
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
     * 見つけた日から、待つ日数（年末年始など数えない日を除く）を数えた日
     */
    public function applyOn(string $since): string
    {
        $date = CarbonImmutable::parse($since, self::TIMEZONE);
        $counted = 0;
        // 数えない日の設定が一年中でも止まらないように上限を設ける
        for ($i = 0; $counted < $this->settleDays && $i < $this->settleDays + 400; $i++) {
            $date = $date->addDay();
            if (! in_array($date->format('m-d'), $this->excludedDays, true)) {
                $counted++;
            }
        }

        return $date->format('Y-m-d');
    }

    /**
     * @param  string|null  $forcePendingId  確認役が止めた保留データを、確認役を通さずに取り込む（その識別子）
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string}
     *
     * @throws HolidayDownloadException 取得・保存に失敗した（保留データが無い・識別子や記録が合わないときも）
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
            // 止めている間は毎回知らせる（メールが一度届かなくても翌日また届く）
            $this->notify(new HolidayUpdateRejected($e->changes, $e->review, $e->pendingId, $e->autoApplyOn));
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
        if ($result['staged_cancelled']) {
            $this->notify(new HolidayUpdateStagedCancelled);
        }
        unset($result['newly_staged'], $result['staged_cancelled']);

        return $result;
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool, staged_cancelled: bool}
     */
    private function run(string $path, ?string $forcePendingId): array
    {
        $force = $forcePendingId !== null;
        $raw = $force ? $this->readPending($forcePendingId) : $this->download();

        try {
            return $this->decide($path, $raw, $force);
        } catch (HolidayDataUnreadableException $e) {
            throw $e;
        } catch (InvalidHolidayDataException $e) {
            // 記録と違う中身が届いた（内閣府が変えた）ので、前の記録は使わない（数え直す）
            if (! $force) {
                $this->discard($this->stagedPath());
            }
            throw $e;
        }
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool, staged_cancelled: bool}
     */
    private function decide(string $path, string $raw, bool $force): array
    {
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
        [$current, $storedBroken] = $this->baseline();
        $changes = new HolidayChangeSet($current, $next, $today->format('Y-m-d'));
        $record = $changes->isEmpty() ? null : $this->readRecord($next, $current, $changes->today);

        if ($force) {
            $this->assertNoPastChanges($changes);
            // 人が確かめた差分（止めたときの記録）と同じときだけ入れる。保留のあとに、いまのデータ（手で置いた等）や
            // 保留データが変わっていたら、確かめていない変更が混ざるので入れない
            if (! $changes->isEmpty() && ($record === null || $record['pending_id'] !== self::pendingId($raw))) {
                throw new HolidayDownloadException('保留したあとに、いまの祝日データか保留データが変わっています。--force では取り込みません。通常の更新で表示される差分と識別子で確かめ直してください。');
            }
        } else {
            // 記録と同じ中身なら、見つけた日（その日はまだ未来だった）で過去の変更を確かめる
            // （待つ間に日付を過ぎても、認めた変更が「過去の変更」で入らなくなるのを防ぐ）
            $this->assertNoPastChanges($record === null ? $changes : new HolidayChangeSet($current, $next, $record['since']));
        }

        $review = null;
        $applyOn = null;
        $note = '';
        $newlyStaged = false;
        $waited = $this->settleDays.'日'.($this->excludedDays !== [] ? '（年末年始を除く）' : '');
        if (! $changes->isEmpty() && $force) {
            $review = ReviewResult::approve('--force で保留データを取り込み（人が確認済み）', 'force');
        } elseif (! $changes->isEmpty()) {
            $since = $record['since'] ?? $changes->today;
            $applyOn = $this->settleDays > 0 ? $this->applyOn($since) : null;
            // 待つ間（反映する日の当日も含む）に日付が来る変更を含むか
            $urgent = $applyOn !== null && (string) $changes->firstDate() <= $applyOn;

            if ($record !== null && $record['review']->approved && ! $record['review']->fallback) {
                // 認めた判断を記録してあれば使う（確認役を毎日呼ばない）
                $review = $record['review'];
            } else {
                // 止めている・機械判定に戻した判断なら、毎回確認役に聞き直す
                $review = $this->review($changes);
                $this->log('info', '[ja-holiday] 祝日データの変更', [
                    'changes' => $changes->lines(),
                    'approved' => $review->approved,
                    'reviewer' => $review->reviewer,
                    'fallback' => $review->fallback,
                    'reason' => $review->reason,
                    'evidence' => $review->evidence,
                ]);

                // 確認役の間に日付が変わっていたら、過去になった変更が無いかもう一度確かめる
                $now = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
                if ($record === null && $now !== $changes->today) {
                    $this->assertNoPastChanges(new HolidayChangeSet($current, $next, $now));
                }
            }

            $now = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
            $due = $applyOn !== null && $now >= $applyOn;

            if ($review->approved) {
                if ($applyOn === null) {
                    // 待たない設定
                } elseif ($storedBroken) {
                    // 保存済みが壊れている（判定が例外になっている）ので、待たずに直す
                    $note = '保存済みの祝日データが壊れていたため、待たずに反映しました。';
                } elseif ($urgent && ! $due) {
                    $note = "反映する日（{$applyOn}）までの日付の変更を含むため、待たずに反映しました。";
                } elseif ($due) {
                    $note = "{$since} に見つけた変更を、{$waited}待って反映しました。";
                } else {
                    $newlyStaged = $record === null || ! $record['review']->approved;
                    $this->writeRecord($next, $current, $since, $review, null);
                    // 認めた新しい取得があるので、前に止めた保留データは要らない（古い識別子の --force を通さない）
                    $this->discard($this->pendingPath());

                    return $this->result(self::STATUS_STAGED, $next, $path, $changes, $review, $applyOn, '', $newlyStaged);
                }
            } elseif ($due && ! $urgent) {
                // 確認役は止めたが、内閣府が日数のあいだ直さなかった＝正しいとみなして反映する
                $note = "確認役は止めましたが、内閣府のデータが {$since} から{$waited}変わらなかったため反映しました。";
            } else {
                throw $this->reject($changes, $review, $next, $current, $raw, $record, $since, $urgent ? null : $applyOn);
            }
        }

        // 変更が無くても、保存済みの中身が違う（未保存・壊れている・同梱より古い）なら書き直す
        if (! $changes->isEmpty() || ! is_file($path) || file_get_contents($path) !== $raw) {
            $this->write($path, $raw);
            $this->holidays->flush();
        }

        // 変更が無くなった：記録していた変更は内閣府が元に戻した（すでに同じデータを手で置いた場合は知らせない）
        $stagedCancelled = $changes->isEmpty() && ! $force && $this->recordHash() !== null && $this->recordHash() !== self::dataHash($next);

        // 取り込めた（変更なしも含む）なら古い保留データ・記録は要らない。消せなくても保存は済んでいるので失敗にしない
        // （残った保留データは記録と合わなければ --force で入らない。記録は中身が違えば使わない）
        $this->discard($this->pendingPath());
        $this->discard($this->stagedPath());

        $result = $this->result($changes->isEmpty() ? self::STATUS_UNCHANGED : self::STATUS_UPDATED, $next, $path, $changes, $review, $applyOn, $note);
        $result['staged_cancelled'] = $stagedCancelled;

        return $result;
    }

    /**
     * 止めたデータを保留データとして取っておく（人が確かめたら --force=識別子 で取り込む）。
     * 先に記録を書き換える（保留データの保存に失敗しても、前の「反映待ち」が残らないように）。
     * 同じ中身の保留データが記録どおりにあれば書き直さない（識別子を変えない）
     *
     * @param  array<string, string>  $next
     * @param  array<string, string>  $current
     * @param  array{since: string, review: ReviewResult, pending_id: string|null}|null  $record
     */
    private function reject(HolidayChangeSet $changes, ReviewResult $review, array $next, array $current, string $raw, ?array $record, string $since, ?string $autoApplyOn): HolidayUpdateRejectedException
    {
        $kept = $record['pending_id'] ?? null;
        if ($kept !== null && $this->pendingFileId() !== $kept) {
            $kept = null;
        }
        $pendingId = $kept ?? self::pendingId($raw);

        $this->writeRecord($next, $current, $since, $review, $pendingId);
        if ($kept === null) {
            $this->write($this->pendingPath(), $raw);
        }

        return new HolidayUpdateRejectedException($changes, $review, $pendingId, $autoApplyOn);
    }

    /**
     * いまある保留データの識別子（無い・読めないなら null）
     */
    private function pendingFileId(): ?string
    {
        if (! is_file($this->pendingPath())) {
            return null;
        }
        $raw = @file_get_contents($this->pendingPath());

        return $raw === false ? null : self::pendingId($raw);
    }

    /**
     * @param  array<string, string>  $next
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool, staged_cancelled: bool}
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
            'staged_cancelled' => false,
        ];
    }

    private function discard(string $path): void
    {
        if (is_file($path) && ! @unlink($path)) {
            $this->log('warning', '[ja-holiday] 古いファイルを消せませんでした', ['path' => $path]);
        }
    }

    /**
     * 中身の比較に使うハッシュ（読み込んだ祝日の一覧から作る。改行や空行だけの違いでは変わらない）
     *
     * @param  array<string, string>  $holidays
     */
    private static function dataHash(array $holidays): string
    {
        return hash('sha256', (string) json_encode($holidays, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 記録にある中身のハッシュ（記録が無い・読めないなら null）
     */
    private function recordHash(): ?string
    {
        if (! is_file($this->stagedPath())) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($this->stagedPath()), true);

        return is_array($data) && is_string($data['sha256'] ?? null) ? $data['sha256'] : null;
    }

    /**
     * 見つけた変更の記録を読む。中身が今回の取得と違う・比べた元のデータが変わった・
     * 記録が壊れている（見つけた日が実在しない・今日より後 等）ときは null（確認役に渡し直し、数え直す）
     *
     * @param  array<string, string>  $next
     * @param  array<string, string>  $current
     * @return array{since: string, review: ReviewResult, pending_id: string|null}|null
     */
    private function readRecord(array $next, array $current, string $today): ?array
    {
        $path = $this->stagedPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $review = is_array($data) ? ($data['review'] ?? null) : null;
        $since = is_array($data) ? ($data['since'] ?? null) : null;
        $pendingId = is_array($data) ? ($data['pending_id'] ?? null) : null;
        $valid = is_array($data) && is_array($review)
            && is_string($data['sha256'] ?? null) && is_string($data['base'] ?? null)
            && is_string($since) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $since, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $since <= $today
            && is_bool($review['approved'] ?? null)
            && is_string($review['reason'] ?? null) && is_string($review['reviewer'] ?? null)
            && is_array($review['evidence'] ?? null) && is_bool($review['fallback'] ?? null)
            && ($pendingId === null || (is_string($pendingId) && preg_match('/\A[0-9a-f]{8}\z/', $pendingId) === 1))
            // 認めた判断に保留データは無い・止めた判断には必ずある
            && ($review['approved'] === ($pendingId === null));
        if (! $valid) {
            $this->log('warning', '[ja-holiday] 変更の記録が読めないため、確認役に渡し直します', ['path' => $path]);

            return null;
        }

        if (! hash_equals($data['sha256'], self::dataHash($next)) || ! hash_equals($data['base'], self::dataHash($current))) {
            return null;
        }

        return [
            'since' => $since,
            'review' => new ReviewResult($review['approved'], $review['reason'], $review['reviewer'], $review['evidence'], $review['fallback']),
            'pending_id' => $pendingId,
        ];
    }

    /**
     * @param  array<string, string>  $next
     * @param  array<string, string>  $current
     */
    private function writeRecord(array $next, array $current, string $since, ReviewResult $review, ?string $pendingId): void
    {
        $this->write($this->stagedPath(), (string) json_encode([
            'sha256' => self::dataHash($next),
            'base' => self::dataHash($current),
            'since' => $since,
            'pending_id' => $pendingId,
            'review' => [
                'approved' => $review->approved,
                'reason' => $review->reason,
                'reviewer' => $review->reviewer,
                'evidence' => $review->evidence,
                'fallback' => $review->fallback,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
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
     * @return array{0: array<string, string>, 1: bool} [比べる元, 保存済みが壊れていたか]
     */
    private function baseline(): array
    {
        try {
            return [$this->holidays->all(), false];
        } catch (HolidayDataUnreadableException $e) {
            throw $e;
        } catch (InvalidHolidayDataException $e) {
            $this->log('warning', '[ja-holiday] 保存済みの祝日 CSV が壊れているため、同梱の CSV と比べます', ['error' => $e->getMessage()]);

            return [$this->holidays->bundled(), true];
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
    private function notify(HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed|HolidayUpdateStaged|HolidayUpdateStagedCancelled $event): void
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
