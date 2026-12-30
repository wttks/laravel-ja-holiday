<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\JaHolidayServiceProvider;

class JaHolidayTest extends TestCase
{
    public function test_祝日の前日_当日_翌日(): void
    {
        $this->assertFalse(JaHoliday::isHoliday('2026-12-31'));
        $this->assertTrue(JaHoliday::isHoliday('2027-01-01'));
        $this->assertFalse(JaHoliday::isHoliday('2027-01-02'));
    }

    public function test_振替休日も祝日として扱う(): void
    {
        // 2026-05-03（日）憲法記念日 → 2026-05-06 が休日
        $this->assertSame('休日', JaHoliday::name('2026-05-06'));
    }

    public function test_祝日名を返す_祝日でなければnull(): void
    {
        $this->assertSame('元日', JaHoliday::name('2027-01-01'));
        $this->assertNull(JaHoliday::name('2027-01-02'));
    }

    public function test_DateTimeはタイムゾーンを変えずにその日付で判定する(): void
    {
        // UTC では 2026-12-31 15:30 だが、東京の日付 2027-01-01 で判定する
        $tokyo = new DateTimeImmutable('2027-01-01 00:30:00', new DateTimeZone('Asia/Tokyo'));
        $this->assertTrue(JaHoliday::isHoliday($tokyo));
        $this->assertTrue(JaHoliday::isHoliday(CarbonImmutable::parse('2027-01-01 23:59:59')));
    }

    public function test_月の祝日一覧(): void
    {
        $this->assertSame(
            ['2027-01-01' => '元日', '2027-01-11' => '成人の日'],
            JaHoliday::forMonth(2027, 1),
        );
        $this->assertSame([], JaHoliday::forMonth(2027, 6));
        $this->assertSame([], JaHoliday::forMonth(2027, 12));
    }

    public function test_月は1から12まで(): void
    {
        $this->assertNotSame([], JaHoliday::forMonth(2027, 1));
        $this->assertSame([], JaHoliday::forMonth(2027, 12));

        $this->expectException(InvalidArgumentException::class);
        JaHoliday::forMonth(2027, 13);
    }

    public function test_月が0なら例外(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JaHoliday::forMonth(2027, 0);
    }

    public function test_年の祝日一覧(): void
    {
        $year = JaHoliday::forYear(2027);

        $this->assertCount(17, $year);
        $this->assertSame('元日', $year['2027-01-01']);
        $this->assertSame('2027-01-01', array_key_first($year));
        $this->assertSame([], JaHoliday::forYear(1954));
    }

    public function test_データの範囲の内外(): void
    {
        $this->assertSame(1955, JaHoliday::firstYear());
        $this->assertSame(2027, JaHoliday::lastYear());

        $this->assertFalse(JaHoliday::isCovered('1954-12-31'));
        $this->assertTrue(JaHoliday::isCovered('1955-01-01'));
        $this->assertTrue(JaHoliday::isCovered('2027-12-31'));
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_取得済みが無ければ同梱を使う(): void
    {
        $this->assertSame(realpath(JaHolidayServiceProvider::BUNDLED_CSV), realpath(JaHoliday::sourcePath()));
    }

    public function test_取得済みがあればそちらを使い_更新されたら読み直す(): void
    {
        mkdir(dirname($this->storageCsv), 0775, true);
        file_put_contents($this->storageCsv, $this->sjisCsv([['2030/1/1', '元日']]));

        $this->assertSame($this->storageCsv, JaHoliday::sourcePath());
        $this->assertTrue(JaHoliday::isHoliday('2030-01-01'));
        $this->assertFalse(JaHoliday::isHoliday('2027-01-01'));

        // 別プロセスで書き換えられた想定（flush しない）
        file_put_contents($this->storageCsv, $this->sjisCsv([['2030/1/1', '元日'], ['2030/1/14', '成人の日']]));
        touch($this->storageCsv, time() + 10);

        $this->assertSame('成人の日', JaHoliday::name('2030-01-14'));
    }

    public function test_取得済みが壊れていたら同梱に逃げず失敗する(): void
    {
        mkdir(dirname($this->storageCsv), 0775, true);
        file_put_contents($this->storageCsv, 'broken');

        $this->expectException(InvalidHolidayDataException::class);
        JaHoliday::isHoliday('2027-01-01');
    }
}
