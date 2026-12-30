<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Console\Commands;

use Illuminate\Console\Command;
use Wttks\JaHoliday\Exceptions\HolidayDownloadException;
use Wttks\JaHoliday\Exceptions\HolidayUpdateRejectedException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\HolidayUpdater;

/**
 * 内閣府の祝日 CSV を取得して保存する。失敗・止めたときは終了コード 1（スケジューラの失敗通知でも拾える）
 */
class UpdateHolidaysCommand extends Command
{
    protected $signature = 'ja-holiday:update
        {--force= : 確認役が止めた保留データを取り込む。値は止めたときに出た識別子（今日より前の変更・データの崩れは取り込まない）}';

    protected $description = '内閣府の祝日 CSV を取得して保存する';

    public function handle(HolidayUpdater $updater): int
    {
        try {
            $id = $this->option('force');
            // 値なしの --force を普通の取得として動かさない（保留データが消えるのを防ぐ）
            if ($this->input->hasParameterOption('--force') && (! is_string($id) || trim($id) === '')) {
                $this->error('--force には、止めたときに出た保留データの識別子を付けてください（例: --force=ab12cd34）。');

                return self::FAILURE;
            }
            $result = $updater->update(is_string($id) ? $id : null);
        } catch (HolidayUpdateRejectedException $e) {
            $this->error($e->getMessage());
            foreach ($e->changes->lines() as $line) {
                $this->line('  '.$line);
            }
            $this->line("  内容を確かめ、正しければ php artisan ja-holiday:update --force={$e->pendingId} で取り込んでください。");
            $this->line($e->autoApplyOn !== null
                ? "  内閣府のデータが同じままなら、{$e->autoApplyOn} 以降の更新で反映します。"
                : '  待つ間に日付が来る変更を含むか、待つ日数が 0 のため、自動では反映しません。');

            return self::FAILURE;
        } catch (HolidayDownloadException|InvalidHolidayDataException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($result['status'] === HolidayUpdater::STATUS_UNCHANGED) {
            $this->info("祝日データに変更はありません: {$result['count']}件（{$result['first_year']}〜{$result['last_year']}年）");
        } elseif ($result['status'] === HolidayUpdater::STATUS_STAGED) {
            $this->info("祝日データの変更を反映待ちにしました: {$result['apply_on']} 以降の更新で反映します");
            foreach ($result['changes']->lines() as $line) {
                $this->line('  '.$line);
            }
            if ($result['review'] !== null) {
                $this->line("  確認役: {$result['review']->reviewer}".($result['review']->fallback ? '（機械判定に戻した）' : '')." — {$result['review']->reason}");
            }
        } else {
            $this->info("祝日データを更新しました: {$result['count']}件（{$result['first_year']}〜{$result['last_year']}年）");
            foreach ($result['changes']->lines() as $line) {
                $this->line('  '.$line);
            }
            if ($result['review'] !== null) {
                $this->line("  確認役: {$result['review']->reviewer}".($result['review']->fallback ? '（機械判定に戻した）' : '')." — {$result['review']->reason}");
            }
            if ($result['note'] !== '') {
                $this->line('  '.$result['note']);
            }
        }
        $this->line("  保存先: {$result['path']}");

        return self::SUCCESS;
    }
}
