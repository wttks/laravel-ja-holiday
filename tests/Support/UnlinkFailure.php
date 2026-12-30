<?php

declare(strict_types=1);

/*
 * テスト専用: HolidayUpdater の名前空間の unlink()・rename() を差し替え、保留データ・記録の削除と祝日 CSV の保存だけ失敗させる
 * （root で動くテストでは権限で失敗させられないため）。
 * 名前空間の関数は最初の呼び出しで解決が固定されるので、テストより先に読み込む（TestCase.php で require）。
 */

namespace Wttks\JaHoliday\Tests\Support {
    final class UnlinkFailure
    {
        public static bool $pending = false;

        public static bool $staged = false;

        /** 祝日 CSV（.csv）への差し替えを失敗させる */
        public static bool $storage = false;
    }
}

namespace Wttks\JaHoliday {
    use Wttks\JaHoliday\Tests\Support\UnlinkFailure;

    function unlink(string $filename): bool
    {
        if ((UnlinkFailure::$pending && str_ends_with($filename, '.pending'))
            || (UnlinkFailure::$staged && str_ends_with($filename, '.staged.json'))) {
            trigger_error("unlink({$filename}): Operation not permitted", E_USER_WARNING);

            return false;
        }

        return \unlink($filename);
    }

    function rename(string $from, string $to): bool
    {
        if (UnlinkFailure::$storage && str_ends_with($to, '.csv')) {
            trigger_error("rename({$from}, {$to}): No space left on device", E_USER_WARNING);

            return false;
        }

        return \rename($from, $to);
    }
}
