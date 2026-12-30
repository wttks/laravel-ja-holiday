<?php

declare(strict_types=1);

/*
 * テスト専用: HolidayUpdater の名前空間の unlink() を差し替え、保留データの削除だけ失敗させる
 * （root で動くテストでは権限で失敗させられないため）。
 * 名前空間の関数は最初の呼び出しで解決が固定されるので、テストより先に読み込む（TestCase.php で require）。
 */

namespace Wttks\JaHoliday\Tests\Support {
    final class UnlinkFailure
    {
        public static bool $pending = false;
    }
}

namespace Wttks\JaHoliday {
    use Wttks\JaHoliday\Tests\Support\UnlinkFailure;

    function unlink(string $filename): bool
    {
        if (UnlinkFailure::$pending && str_ends_with($filename, '.pending')) {
            trigger_error("unlink({$filename}): Operation not permitted", E_USER_WARNING);

            return false;
        }

        return \unlink($filename);
    }
}
