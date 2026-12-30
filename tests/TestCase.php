<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Wttks\JaHoliday\JaHolidayServiceProvider;

class TestCase extends OrchestraTestCase
{
    /** テストごとの保存先（storage を汚さない） */
    protected string $storageCsv;

    protected function tearDown(): void
    {
        $dir = dirname($this->storageCsv);
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [JaHolidayServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $this->storageCsv = sys_get_temp_dir().'/ja-holiday-test-'.bin2hex(random_bytes(4)).'/syukujitsu.csv';
        $app['config']->set('ja-holiday.storage_path', $this->storageCsv);
    }

    /**
     * 内閣府と同じ SJIS・CRLF の CSV を作る
     *
     * @param  array<int, array{0: string, 1: string}>  $rows
     */
    protected function sjisCsv(array $rows, string $header = '国民の祝日・休日月日,国民の祝日・休日名称'): string
    {
        $lines = [$header];
        foreach ($rows as [$date, $name]) {
            $lines[] = $date.','.$name;
        }

        return mb_convert_encoding(implode("\r\n", $lines)."\r\n", 'SJIS-win', 'UTF-8');
    }

    /**
     * 同梱 CSV から指定の年まで（含む）だけを残した CSV（SJIS）
     */
    protected function bundledCsvUntil(int $lastYear): string
    {
        $raw = (string) file_get_contents(JaHolidayServiceProvider::BUNDLED_CSV);
        $lines = preg_split('/\r?\n/', mb_convert_encoding($raw, 'UTF-8', 'SJIS-win')) ?: [];
        $kept = array_filter(
            $lines,
            static fn (string $line, int $i): bool => $i === 0 || ($line !== '' && (int) substr($line, 0, 4) <= $lastYear),
            ARRAY_FILTER_USE_BOTH,
        );

        return mb_convert_encoding(implode("\r\n", $kept)."\r\n", 'SJIS-win', 'UTF-8');
    }
}
