<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\JaHolidayServiceProvider;

class UpdateHolidaysCommandTest extends TestCase
{
    private const URL = 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv';

    public function test_取得して保存し_以降はそれで判定する(): void
    {
        $raw = (string) file_get_contents(JaHolidayServiceProvider::BUNDLED_CSV);
        Http::fake([self::URL => Http::response($raw)]);

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('1955〜2027年')
            ->assertExitCode(0);

        $this->assertSame($raw, file_get_contents($this->storageCsv));
        $this->assertSame($this->storageCsv, JaHoliday::sourcePath());
        $this->assertTrue(JaHoliday::isHoliday('2027-01-01'));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL);
        $this->assertNoTempFiles();
    }

    public function test_設定の取得元を使う(): void
    {
        config(['ja-holiday.source_url' => 'https://example.test/holidays.csv']);
        Http::fake(['https://example.test/holidays.csv' => Http::response($this->bundledCsvUntil(2027))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    public function test_HTTPエラーなら失敗し何も書かない(): void
    {
        Http::fake([self::URL => Http::response('error', 500)]);

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('HTTP 500')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_接続できなければ失敗(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_中身がおかしければ既存のファイルを残す(): void
    {
        $this->putStorage($this->bundledCsvUntil(2027));
        $before = file_get_contents($this->storageCsv);
        Http::fake([self::URL => Http::response('<html>メンテナンス中</html>')]);

        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->assertSame($before, file_get_contents($this->storageCsv));
        $this->assertNoTempFiles();
    }

    public function test_件数が最低件数に足りなければ失敗(): void
    {
        Http::fake([self::URL => Http::response($this->sjisCsv([['2027/1/1', '元日']]))]);

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('少なすぎ')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_最後の年が今より短ければ保存しない(): void
    {
        $this->putStorage($this->bundledCsvUntil(2027));
        $before = file_get_contents($this->storageCsv);
        Http::fake([self::URL => Http::response($this->bundledCsvUntil(2026))]);

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('より短い')
            ->assertExitCode(1);

        $this->assertSame($before, file_get_contents($this->storageCsv));
    }

    public function test_最後の年が今と同じなら保存する(): void
    {
        $this->putStorage($this->bundledCsvUntil(2026));
        Http::fake([self::URL => Http::response($this->bundledCsvUntil(2026))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    public function test_最後の年が延びれば保存し_範囲も延びる(): void
    {
        $this->putStorage($this->bundledCsvUntil(2026));
        $this->assertFalse(JaHoliday::isCovered('2027-01-01'));
        Http::fake([self::URL => Http::response($this->bundledCsvUntil(2027))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isCovered('2027-01-01'));
    }

    public function test_今のファイルが壊れていても新しいもので直す(): void
    {
        $this->putStorage('broken');
        Http::fake([self::URL => Http::response($this->bundledCsvUntil(2027))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-01-01'));
    }

    private function putStorage(string $raw): void
    {
        @mkdir(dirname($this->storageCsv), 0775, true);
        file_put_contents($this->storageCsv, $raw);
    }

    private function assertNoTempFiles(): void
    {
        $this->assertSame([], glob(dirname($this->storageCsv).'/*.tmp.*') ?: []);
    }
}
