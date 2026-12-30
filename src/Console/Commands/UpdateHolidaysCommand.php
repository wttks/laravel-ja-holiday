<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Console\Commands;

use Illuminate\Console\Command;
use Wttks\JaHoliday\Exceptions\HolidayDownloadException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\HolidayUpdater;

/**
 * 内閣府の祝日 CSV を取得して保存する。失敗したら終了コード 1（スケジューラの失敗通知で拾う）
 */
class UpdateHolidaysCommand extends Command
{
    protected $signature = 'ja-holiday:update';

    protected $description = '内閣府の祝日 CSV を取得して保存する';

    public function handle(HolidayUpdater $updater): int
    {
        try {
            $result = $updater->update();
        } catch (HolidayDownloadException|InvalidHolidayDataException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("祝日を保存しました: {$result['count']}件（{$result['first_year']}〜{$result['last_year']}年）");
        $this->line("  保存先: {$result['path']}");

        return self::SUCCESS;
    }
}
