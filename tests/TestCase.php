<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

require_once __DIR__.'/Support/UnlinkFailure.php';

use Carbon\CarbonImmutable;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Wttks\JaHoliday\HolidayCsvParser;
use Wttks\JaHoliday\JaHolidayServiceProvider;

class TestCase extends OrchestraTestCase
{
    /** テストの「今日」（同梱 CSV は 2027年まで） */
    protected const TODAY = '2026-12-30';

    /** テストごとの保存先（storage を汚さない） */
    protected string $storageCsv;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(self::TODAY.' 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        $this->removeDir(dirname($this->storageCsv));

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
        $app['config']->set('ja-holiday.notify.mail', []);
    }

    /**
     * 同梱 CSV の祝日
     *
     * @return array<string, string>
     */
    public function bundled(): array
    {
        return (new HolidayCsvParser)->parse((string) file_get_contents(JaHolidayServiceProvider::BUNDLED_CSV));
    }

    /**
     * 祝日の配列から内閣府と同じ SJIS・CRLF の CSV を作る
     *
     * @param  array<string, string>  $holidays  'Y-m-d' => 名前
     */
    public function csvOf(array $holidays): string
    {
        $lines = ['国民の祝日・休日月日,国民の祝日・休日名称'];
        foreach ($holidays as $date => $name) {
            [$y, $m, $d] = explode('-', $date);
            $lines[] = ((int) $y).'/'.((int) $m).'/'.((int) $d).','.$name;
        }

        return mb_convert_encoding(implode("\r\n", $lines)."\r\n", 'SJIS-win', 'UTF-8');
    }

    /**
     * 行の配列から SJIS の CSV を作る（壊れた行を試すとき用）
     *
     * @param  list<string>  $lines
     */
    public function rawCsv(array $lines, string $header = '国民の祝日・休日月日,国民の祝日・休日名称'): string
    {
        return mb_convert_encoding(implode("\r\n", [$header, ...$lines])."\r\n", 'SJIS-win', 'UTF-8');
    }

    /**
     * 同梱の祝日のうち指定の年まで
     *
     * @return array<string, string>
     */
    public function bundledUntil(int $lastYear): array
    {
        return array_filter($this->bundled(), static fn (string $date): bool => (int) substr($date, 0, 4) <= $lastYear, ARRAY_FILTER_USE_KEY);
    }

    /**
     * 同梱に、2027年と同じ月日の 2028年分（17件）を足したもの
     *
     * @return array<string, string>
     */
    public function withYear2028(?int $limit = null): array
    {
        $year = [];
        foreach ($this->bundled() as $date => $name) {
            if (str_starts_with($date, '2027-')) {
                $year['2028'.substr($date, 4)] = $name;
            }
        }

        return $this->bundled() + ($limit === null ? $year : array_slice($year, 0, $limit, true));
    }

    /**
     * 同梱の 2027年の海の日（7/19）を 7/20 に動かしたもの（件数・サイズは同じ）
     *
     * @return array<string, string>
     */
    public function movedUmiNoHi(): array
    {
        $holidays = $this->bundled();
        unset($holidays['2027-07-19']);
        $holidays['2027-07-20'] = '海の日';
        ksort($holidays);

        return $holidays;
    }

    /**
     * 同梱に 2028年分を足したもの。$drop を渡すとその月日を落とす（末尾切れ等の再現用）
     *
     * @param  list<string>  $drop  'MM-DD'
     * @return array<string, string>
     */
    public function withYear2028Except(array $drop): array
    {
        return array_filter($this->withYear2028(), static fn (string $d): bool => ! (str_starts_with($d, '2028-') && in_array(substr($d, 5), $drop, true)), ARRAY_FILTER_USE_KEY);
    }

    protected function putStorage(string $raw): void
    {
        @mkdir(dirname($this->storageCsv), 0775, true);
        file_put_contents($this->storageCsv, $raw);
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
