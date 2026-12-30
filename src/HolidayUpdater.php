<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Exceptions\HolidayDownloadException;
use Wttks\JaHoliday\Exceptions\HolidayUpdateRejectedException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;
use Wttks\JaHoliday\Review\RuleBasedReviewer;

/**
 * 内閣府の祝日 CSV を取得して storage に保存する。
 *
 * 1. 取得（HTTP 200 だけ）→ 読み込み → データ全体の検証（HolidayDataValidator）
 * 2. いまのデータと比べる。今日より前の日付が変わっていたら壊れたデータとして止める（--force でも通さない）
 * 3. 変更が無ければ保存だけ。変更があれば確認役に渡し、認められたら保存する（--force は確認役を飛ばす）
 * 4. 保存は一時ファイルに書いてから差し替える。比べてから保存するまでをロックする
 */
class HolidayUpdater
{
    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_UPDATED = 'updated';

    public function __construct(
        private readonly JaHoliday $holidays,
        private readonly HolidayCsvParser $parser,
        private readonly HolidayDataValidator $validator,
        private readonly HolidayChangeReviewer $reviewer,
        private readonly RuleBasedReviewer $fallbackReviewer,
        private readonly Dispatcher $events,
        private readonly string $sourceUrl,
        private readonly int $timeout,
    ) {}

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null}
     *
     * @throws HolidayDownloadException 取得・保存に失敗した
     * @throws InvalidHolidayDataException 取得した CSV の中身がおかしい
     * @throws HolidayUpdateRejectedException 確認役が変更を認めなかった
     */
    public function update(bool $force = false): array
    {
        try {
            return $this->run($force);
        } catch (HolidayUpdateRejectedException $e) {
            // 止めたことは HolidayUpdateRejected で知らせ済み
            throw $e;
        } catch (HolidayDownloadException|InvalidHolidayDataException $e) {
            $this->events->dispatch(new HolidayUpdateFailed($e->getMessage(), $e));
            throw $e;
        } catch (Throwable $e) {
            $wrapped = new HolidayDownloadException('祝日データの更新に失敗しました: '.$e->getMessage(), 0, $e);
            $this->events->dispatch(new HolidayUpdateFailed($wrapped->getMessage(), $e));
            throw $wrapped;
        }
    }

    /**
     * @return array{status: string, count: int, first_year: int, last_year: int, path: string, changes: HolidayChangeSet, review: ReviewResult|null}
     */
    private function run(bool $force): array
    {
        $today = CarbonImmutable::now();
        $raw = $this->download();
        $next = $this->parser->parse($raw);
        $this->validator->validate($next, $today);

        $path = $this->holidays->storagePath();
        $this->ensureDirectory(dirname($path));

        return $this->withLock($path.'.lock', function () use ($raw, $next, $today, $path, $force): array {
            // ロックを取ってから、いまのデータを読み直して比べる（同時に走った更新で巻き戻さない）
            $this->holidays->flush();
            $changes = new HolidayChangeSet($this->baseline(), $next, $today->format('Y-m-d'));

            $past = $changes->pastDates();
            if ($past !== []) {
                throw new InvalidHolidayDataException(
                    '今日より前の祝日が変わっています（'.implode('・', array_slice($past, 0, 5)).(count($past) > 5 ? ' ほか' : '').'）。取得したデータが壊れている可能性があるため保存しません。'
                );
            }

            $review = null;
            if (! $changes->isEmpty()) {
                $review = $force
                    ? ReviewResult::approve('--force で取り込み', 'force')
                    : $this->review($changes);

                Log::info('[ja-holiday] 祝日データの変更', [
                    'changes' => $changes->lines(),
                    'approved' => $review->approved,
                    'reviewer' => $review->reviewer,
                    'fallback' => $review->fallback,
                    'reason' => $review->reason,
                    'evidence' => $review->evidence,
                ]);

                if (! $review->approved) {
                    $this->events->dispatch(new HolidayUpdateRejected($changes, $review));
                    throw new HolidayUpdateRejectedException($changes, $review);
                }
            }

            // 変更が無くても、保存済みの中身が違う（未保存・壊れている・同梱より古い）なら書き直す
            if (! $changes->isEmpty() || ! is_file($path) || file_get_contents($path) !== $raw) {
                $this->write($path, $raw);
                $this->holidays->flush();
            }

            if (! $changes->isEmpty() && $review !== null) {
                $this->events->dispatch(new HolidaysUpdated($changes, $review, $force));
            }

            return [
                'status' => $changes->isEmpty() ? self::STATUS_UNCHANGED : self::STATUS_UPDATED,
                'count' => count($next),
                'first_year' => (int) substr((string) array_key_first($next), 0, 4),
                'last_year' => (int) substr((string) array_key_last($next), 0, 4),
                'path' => $path,
                'changes' => $changes,
                'review' => $review,
            ];
        });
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
     * 比べる基準＝いま使っているデータ。保存済みが壊れていたら同梱（新しいもので直せるように）
     *
     * @return array<string, string>
     */
    private function baseline(): array
    {
        try {
            return $this->holidays->all();
        } catch (InvalidHolidayDataException $e) {
            Log::warning('[ja-holiday] 保存済みの祝日 CSV が壊れているため、同梱の CSV と比べます', ['error' => $e->getMessage()]);

            return $this->holidays->bundled();
        }
    }

    /**
     * 確認役に渡す。確認役が使えない（例外）ときは機械判定に戻す
     */
    private function review(HolidayChangeSet $changes): ReviewResult
    {
        if ($this->reviewer instanceof RuleBasedReviewer) {
            return $this->reviewer->review($changes);
        }

        try {
            return $this->reviewer->review($changes);
        } catch (Throwable $e) {
            Log::warning('[ja-holiday] 確認役が使えないため機械判定に戻します', ['reviewer' => $this->reviewer::class, 'error' => $e->getMessage()]);

            return $this->fallbackReviewer->review($changes)->asFallback($this->reviewer::class.' が使えなかったため');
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
        try {
            $handle = fopen($lockPath, 'c');
        } catch (Throwable $e) {
            throw new HolidayDownloadException("ロックファイルを開けませんでした: {$lockPath}", 0, $e);
        }
        if ($handle === false) {
            throw new HolidayDownloadException("ロックファイルを開けませんでした: {$lockPath}");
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
