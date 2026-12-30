<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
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
 *    （識別子＝比べた元のデータと保留データから作るハッシュ。止めたときの出力・メールに載せる。記録と照らして、人が確かめた差分と同じときだけ入れる）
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

    /** 待つ日数に数えない月日の既定（年末年始・官公庁の休み） */
    public const YEAR_END = ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03'];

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
        private readonly array $excludedDays = self::YEAR_END,
    ) {}

    /** 取り下げが決まった（このあと保存に失敗しても取り下げは知らせる） */
    private bool $cancelDecided = false;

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
     * 保留データの識別子（中身と、比べた元のデータのハッシュから作る先頭8文字）。
     * 比べる元が変われば人に見せる差分も変わるので、識別子も変わる（古い知らせの識別子で、見ていない差分を入れない）
     *
     * @param  array<string, string>  $current  比べた元のデータ（いまの祝日データ）
     */
    public static function pendingId(string $raw, array $current): string
    {
        return substr(hash('sha256', self::dataHash($current)."\n".$raw), 0, 8);
    }

    /**
     * 見つけた日から、待つ日数（年末年始など数えない日を除く）を数えた日
     *
     * @throws InvalidArgumentException 数えない日の書式が違う・数えない日が多すぎて日数を数えきれない
     */
    public function applyOn(string $since): string
    {
        if ($this->settleDays > 0) {
            $this->validateExcludedDays();
        }

        $date = CarbonImmutable::parse($since, self::TIMEZONE);
        $counted = 0;
        // 数えない日の設定が一年中でも止まらないように上限を設ける
        for ($i = 0; $counted < $this->settleDays && $i < $this->settleDays + 400; $i++) {
            $date = $date->addDay();
            if (! in_array($date->format('m-d'), $this->excludedDays, true)) {
                $counted++;
            }
        }
        if ($counted < $this->settleDays) {
            throw new InvalidArgumentException('settle_excluded_days が多すぎて、待つ日数を数えられません。');
        }

        return $date->format('Y-m-d');
    }

    /**
     * 数えない日の書式を確かめる（'MM-DD'・ゼロ埋め・実在する月日）
     *
     * @throws InvalidArgumentException
     */
    private function validateExcludedDays(): void
    {
        foreach ($this->excludedDays as $day) {
            if (preg_match('/\A(\d{2})-(\d{2})\z/', $day, $m) !== 1 || ! checkdate((int) $m[1], (int) $m[2], 2028)) {
                throw new InvalidArgumentException("settle_excluded_days の書式が違います（'MM-DD' で書く）: {$day}");
            }
        }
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
        $this->cancelDecided = false;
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
            $this->notifyDecidedCancel();
            throw $e;
        } catch (Throwable $e) {
            $wrapped = new HolidayDownloadException('祝日データの更新に失敗しました: '.$e->getMessage(), 0, $e);
            $this->notify(new HolidayUpdateFailed($wrapped->getMessage(), $e));
            $this->notifyDecidedCancel();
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
     * 取り下げが決まったあとで保存に失敗したときも、取り下げを知らせる（記録はもう消してあり、次の更新では気付けないため）
     */
    private function notifyDecidedCancel(): void
    {
        if ($this->cancelDecided) {
            $this->cancelDecided = false;
            $this->notify(new HolidayUpdateStagedCancelled);
        }
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool, staged_cancelled: bool}
     */
    private function run(string $path, ?string $forcePendingId): array
    {
        $force = $forcePendingId !== null;
        $raw = $force ? $this->readPending() : $this->download();

        try {
            return $this->decide($path, $raw, $forcePendingId);
        } catch (HolidayDataUnreadableException $e) {
            throw $e;
        } catch (InvalidHolidayDataException $e) {
            // 記録と違う中身が届いた（内閣府が変えた）・確認役の間に過去の変更になった等なので、前の記録は使わない（数え直す）
            if (! $force) {
                $this->invalidateRecord();
            }
            throw $e;
        }
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null, apply_on: string|null, note: string, newly_staged: bool, staged_cancelled: bool}
     */
    private function decide(string $path, string $raw, ?string $forcePendingId): array
    {
        $force = $forcePendingId !== null;
        if (! $force && $this->settleDays > 0) {
            // 設定の誤りに、変更が届く日ではなく最初の更新で気付けるように
            $this->validateExcludedDays();
        }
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

        // 記録と違う中身を取得できたら、いまのデータを読む前に記録を捨てる
        // （いまのデータが一時的に読めなくても、古い記録で数え続けない）
        $recordedHash = $force ? null : $this->recordHash();
        $recordDiffers = $recordedHash !== null && ! hash_equals($recordedHash, self::dataHash($next));
        if ($recordDiffers) {
            $this->invalidateRecord();
        }

        // ロックの中で、いまのデータを読み直して比べる
        $this->holidays->flush();
        $storedBefore = $this->fingerprint($path);
        [$current, $storedBroken] = $this->baseline();
        $changes = new HolidayChangeSet($current, $next, $today->format('Y-m-d'));
        $record = $changes->isEmpty() ? null : $this->readRecord($next, $current, $changes->today, $force);
        // 見つけた日で過去の変更を確かめてよいのは、日付を過ぎる前に認めていた変更だけ
        // （止めていた変更は今日で確かめる。確認役が後から認めても、機械判定に戻っても、過去の祝日は変えない）
        $sinceBasis = ! $force && $record !== null && $this->settleDays > 0 && $record['review']->approved;
        $pendingId = self::pendingId($raw, $current);

        if ($force) {
            $this->assertNoPastChanges($changes);
            // 人が確かめた差分（止めたときの知らせの識別子・記録）と同じときだけ入れる。止めたあとに、いまのデータ（手で置いた等）や
            // 保留データが変わっていたら、識別子が変わり、確かめていない変更が混ざるので入れない
            if (! hash_equals($pendingId, strtolower(trim((string) $forcePendingId)))) {
                throw new HolidayDownloadException('保留データか、いまの祝日データが、指定した識別子のときから変わっています（確かめた後に変わった可能性があります）。--force では取り込みません。通常の更新で表示される差分と識別子で確かめ直してください。');
            }
            if (! $changes->isEmpty() && ($record === null || $record['pending_id'] !== $pendingId)) {
                throw new HolidayDownloadException('止めたときの記録と保留データが合いません。--force では取り込みません。通常の更新で表示される差分と識別子で確かめ直してください。');
            }
        } elseif ($sinceBasis) {
            // 認めて待っていた変更なら、見つけた日（その日はまだ未来だった）で過去の変更を確かめる
            // （待つ間に日付を過ぎても、認めた変更が「過去の変更」で入らなくなるのを防ぐ。待たない設定では使わない）
            $this->assertNoPastChanges(new HolidayChangeSet($current, $next, $record['since']));
        } else {
            $this->assertNoPastChanges($changes);
        }

        $review = null;
        $applyOn = null;
        $note = '';
        $newlyStaged = false;
        $waited = $this->settleDays.'日'.match (true) {
            $this->excludedDays === [] => '',
            $this->excludedDays === self::YEAR_END => '（年末年始を除く）',
            default => '（数えない日を除く）',
        };
        if (! $changes->isEmpty() && $force) {
            $review = ReviewResult::approve('--force で保留データを取り込み（人が確認済み）', 'force');
        } elseif (! $changes->isEmpty()) {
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
                if (! $sinceBasis && $now !== $changes->today) {
                    $this->assertNoPastChanges(new HolidayChangeSet($current, $next, $now));
                }
            }

            // 見つけた日。止めた変更は、止めたと知らせた日から数える（認めて待っていた変更を初めて止めたときは数え直す。
            // 止めた知らせを出す前に日数が過ぎて反映されないように）
            $since = $record === null || (! $review->approved && $record['review']->approved)
                ? $changes->today
                : $record['since'];
            $applyOn = $this->settleDays > 0 ? $this->applyOn($since) : null;
            // 待つ間（反映する日の当日も含む）に日付が来る変更を含むか
            $urgent = $applyOn !== null && (string) $changes->firstDate() <= $applyOn;
            $now = CarbonImmutable::now(self::TIMEZONE)->format('Y-m-d');
            // 初めて見つけた回は、確認役の間に日付が変わっても反映日にしない（必ず1回は記録して知らせる）
            $due = $applyOn !== null && $record !== null && $since === $record['since'] && $now >= $applyOn;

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
                // 確認役は止めたが、内閣府が日数のあいだ直さなかった＝正しいとみなして反映する。
                // 反映が遅れてその日付を過ぎた変更は、今日での過去の確認で先に止まる（--force と同じく人が判断する）
                $note = "確認役は止めましたが、内閣府のデータが {$since} から{$waited}変わらなかったため反映しました。";
            } else {
                throw $this->reject($changes, $review, $next, $current, $raw, $pendingId, $record, $since, $applyOn !== null && ! $urgent ? $applyOn : null);
            }
        }

        // 変更が無くなった：記録していた変更は取り下げる（同じ中身を手で置いた場合は知らせない）
        $stagedCancelled = $changes->isEmpty() && ! $force && $recordDiffers;
        $this->cancelDecided = $stagedCancelled;
        if ($changes->isEmpty() && ! $force) {
            // 残すと、同じ中身がまた届いたときに古い見つけた日で数えてしまうので、消せなければ止める
            $this->invalidateRecord();
        }

        // 変更が無くても、保存済みの中身が違う（未保存・壊れている・同梱より古い）なら書き直す
        if (! $changes->isEmpty() || ! is_file($path) || file_get_contents($path) !== $raw) {
            // 確認役の間に保存済みが変わっていたら（手で置いた・壊れていたものを直した等）、確認役が見ていない差分を上書きしない
            if ($this->fingerprint($path) !== $storedBefore) {
                throw new HolidayDownloadException('更新の途中で、保存済みの祝日データが変わりました（手で置いた等）。上書きせずに止めました。もう一度更新してください。');
            }
            $this->write($path, $raw);
            $this->holidays->flush();
        }

        // 取り込めたなら古い保留データ・記録は要らない。消せなくても保存は済んでいるので失敗にしない
        // （比べる元が変わったので、残った記録・保留データは使われない）
        $this->discard($this->pendingPath());
        $this->discard($this->stagedPath());

        $result = $this->result($changes->isEmpty() ? self::STATUS_UNCHANGED : self::STATUS_UPDATED, $next, $path, $changes, $review, $applyOn, $note);
        $result['staged_cancelled'] = $stagedCancelled;
        $this->cancelDecided = false;

        return $result;
    }

    /**
     * 止めたデータを保留データとして取っておく（人が確かめたら --force=識別子 で取り込む）。
     * 先に前の記録を消し、保留データ、記録の順に書く（保留データを書けなかったら記録が残らず、日数も数えない）。
     * 同じ中身の保留データがあれば書き直さない（識別子を変えない）
     *
     * @param  array<string, string>  $next
     * @param  array<string, string>  $current
     * @param  array{since: string, review: ReviewResult, pending_id: string|null}|null  $record
     */
    private function reject(HolidayChangeSet $changes, ReviewResult $review, array $next, array $current, string $raw, string $pendingId, ?array $record, string $since, ?string $autoApplyOn): HolidayUpdateRejectedException
    {
        // 記録どおりの保留データがあれば使い続ける（改行だけ違う取得でも識別子を変えない）
        $fileId = $this->pendingFileId($current);
        $kept = $record !== null && $record['pending_id'] !== null && $fileId === $record['pending_id'];
        if ($kept) {
            $pendingId = (string) $record['pending_id'];
        }

        $this->invalidateRecord();
        if (! $kept && $fileId !== $pendingId) {
            $this->write($this->pendingPath(), $raw);
        }
        $this->writeRecord($next, $current, $since, $review, $pendingId);

        return new HolidayUpdateRejectedException($changes, $review, $pendingId, $autoApplyOn);
    }

    /**
     * いまある保留データの識別子（無い・読めないなら null）
     *
     * @param  array<string, string>  $current
     */
    private function pendingFileId(array $current): ?string
    {
        if (! is_file($this->pendingPath())) {
            return null;
        }
        $raw = @file_get_contents($this->pendingPath());

        return $raw === false ? null : self::pendingId($raw, $current);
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
     * 記録を使えなくする。消せなければ空の記録で上書きし、それもできなければ止める
     * （残ると、同じ中身がまた届いたときに古い見つけた日で数えてしまう）
     */
    private function invalidateRecord(): void
    {
        $path = $this->stagedPath();
        if (! is_file($path) || @unlink($path)) {
            return;
        }
        try {
            $this->write($path, '{}');
        } catch (HolidayDownloadException $e) {
            throw new HolidayDownloadException("古い記録を消せませんでした: {$path}", 0, $e);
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
     * 記録にある中身のハッシュ（記録が無い・空なら null。あるのに読めない・壊れているなら ''＝どの中身とも違う）
     */
    private function recordHash(): ?string
    {
        if (! is_file($this->stagedPath())) {
            return null;
        }
        $raw = @file_get_contents($this->stagedPath());
        if ($raw === false) {
            return '';
        }
        $data = json_decode($raw, true);
        if ($data === []) {
            return null;
        }

        return is_array($data) && is_string($data['sha256'] ?? null) ? $data['sha256'] : '';
    }

    /**
     * 保存済みファイルの状態（無い・読めない・中身のハッシュ）
     */
    private function fingerprint(string $path): string
    {
        clearstatcache(true, $path);
        if (! file_exists($path) && ! is_link($path)) {
            return 'none';
        }
        $hash = is_file($path) ? @hash_file('sha256', $path) : false;

        return $hash === false ? 'unreadable' : $hash;
    }

    /**
     * 見つけた変更の記録を読む。中身が今回の取得と違う・比べた元のデータが変わった・待つ日数や数えない日の設定が変わった・
     * 記録が壊れている（見つけた日が実在しない・今日より後・反映日から60日より前 等）ときは null（確認役に渡し直し、数え直す）。
     * --force の照合では、日付と設定の条件は見ない（止めたときの差分と保留データが合うかだけを見る）
     *
     * @param  array<string, string>  $next
     * @param  array<string, string>  $current
     * @return array{since: string, review: ReviewResult, pending_id: string|null}|null
     */
    private function readRecord(array $next, array $current, string $today, bool $forForce = false): ?array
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
            && ($forForce || (
                ($data['settle_days'] ?? null) === $this->settleDays
                && ($data['excluded_days'] ?? null) === $this->normalizedExcludedDays()
                // 反映日から60日より前の見つけた日は、壊れた記録とみなす（数え直すだけなので安全側）
                && $this->applyOn($since) >= CarbonImmutable::parse($today, self::TIMEZONE)->subDays(60)->format('Y-m-d')
            ))
            && is_bool($review['approved'] ?? null)
            && is_string($review['reason'] ?? null) && is_string($review['reviewer'] ?? null)
            && is_array($review['evidence'] ?? null) && is_bool($review['fallback'] ?? null)
            && ($pendingId === null || (is_string($pendingId) && preg_match('/\A[0-9a-f]{8}\z/', $pendingId) === 1))
            // 認めた判断に保留データは無い・止めた判断には必ずある
            && ($review['approved'] === ($pendingId === null));
        if (! $valid) {
            if ($data !== []) {
                $this->log('warning', '[ja-holiday] 変更の記録が読めないため、確認役に渡し直します', ['path' => $path]);
            }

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
            'settle_days' => $this->settleDays,
            'excluded_days' => $this->normalizedExcludedDays(),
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

    /**
     * @return list<string>
     */
    private function normalizedExcludedDays(): array
    {
        $days = array_values(array_unique($this->excludedDays));
        sort($days);

        return $days;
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

    /**
     * 保留データを読む（識別子の照合は、いまのデータを読んでから decide() で行う）
     */
    private function readPending(): string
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
