<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\HolidayCsvParser;
use Wttks\JaHoliday\JaHolidayServiceProvider;

class HolidayCsvParserTest extends TestCase
{
    public function test_同梱の内閣府CSVを読める(): void
    {
        $holidays = (new HolidayCsvParser)->parse((string) file_get_contents(JaHolidayServiceProvider::BUNDLED_CSV), 500);

        $this->assertSame('元日', $holidays['1955-01-01']);
        $this->assertSame('勤労感謝の日', $holidays['2027-11-23']);
        $this->assertGreaterThan(1000, count($holidays));
    }

    public function test_日付をゼロ埋めにして日付順に並べる(): void
    {
        $raw = $this->sjisCsv([['2027/2/11', '建国記念の日'], ['2027/1/1', '元日']]);

        $this->assertSame(
            ['2027-01-01' => '元日', '2027-02-11' => '建国記念の日'],
            (new HolidayCsvParser)->parse($raw),
        );
    }

    public function test_UTF8でも読める(): void
    {
        $raw = "国民の祝日・休日月日,国民の祝日・休日名称\n2027/1/1,元日\n";

        $this->assertSame(['2027-01-01' => '元日'], (new HolidayCsvParser)->parse($raw));
    }

    public function test_空なら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse("  \r\n");
    }

    public function test_見出しが違えば失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('見出し');
        (new HolidayCsvParser)->parse($this->sjisCsv([['2027/1/1', '元日']], '月日,名称'));
    }

    public function test_HTMLが返ってきたら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse("<!DOCTYPE html><html><body>メンテナンス中</body></html>");
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function 壊れた行(): array
    {
        return [
            '存在しない日' => ['2027/2/30', '祝日'],
            '月が13' => ['2027/13/1', '祝日'],
            'ハイフン区切り' => ['2027-01-01', '元日'],
            '年が2桁' => ['27/1/1', '元日'],
            '祝日名が空' => ['2027/1/1', ''],
        ];
    }

    #[DataProvider('壊れた行')]
    public function test_おかしな行が1つでもあれば全体を失敗にする(string $date, string $name): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse($this->sjisCsv([['2026/1/1', '元日'], [$date, $name]]));
    }

    public function test_列が足りなければ失敗(): void
    {
        $raw = mb_convert_encoding("国民の祝日・休日月日,国民の祝日・休日名称\r\n2027/1/1\r\n", 'SJIS-win', 'UTF-8');

        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('2 行目');
        (new HolidayCsvParser)->parse($raw);
    }

    public function test_日付が重複したら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('重複');
        (new HolidayCsvParser)->parse($this->sjisCsv([['2027/1/1', '元日'], ['2027/01/01', '元日']]));
    }

    public function test_最低件数ちょうどなら通る(): void
    {
        $raw = $this->sjisCsv([['2027/1/1', '元日'], ['2027/1/11', '成人の日']]);

        $this->assertCount(2, (new HolidayCsvParser)->parse($raw, 2));
    }

    public function test_最低件数に1件足りなければ失敗(): void
    {
        $raw = $this->sjisCsv([['2027/1/1', '元日'], ['2027/1/11', '成人の日']]);

        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('少なすぎ');
        (new HolidayCsvParser)->parse($raw, 3);
    }
}
