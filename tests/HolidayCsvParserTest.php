<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\HolidayCsvParser;

class HolidayCsvParserTest extends TestCase
{
    public function test_同梱の内閣府CSVを読める(): void
    {
        $holidays = $this->bundled();

        $this->assertSame('元日', $holidays['1955-01-01']);
        $this->assertSame('勤労感謝の日', $holidays['2027-11-23']);
        $this->assertCount(1067, $holidays);
    }

    public function test_日付をゼロ埋めにして日付順に並べる(): void
    {
        $this->assertSame(
            ['2027-01-01' => '元日', '2027-02-11' => '建国記念の日'],
            (new HolidayCsvParser)->parse($this->rawCsv(['2027/2/11,建国記念の日', '2027/1/1,元日'])),
        );
    }

    public function test_UTF8_BOM付き_空行_空の余分な列でも読める(): void
    {
        $raw = "\xEF\xBB\xBF国民の祝日・休日月日,国民の祝日・休日名称\n\n2027/1/1,元日,\n";

        $this->assertSame(['2027-01-01' => '元日'], (new HolidayCsvParser)->parse($raw));
    }

    public function test_祝日名の前後の空白_全角含む_は取り除く(): void
    {
        $this->assertSame(['2027-01-01' => '元日'], (new HolidayCsvParser)->parse($this->rawCsv(['2027/1/1,　元日 '])));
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
        (new HolidayCsvParser)->parse($this->rawCsv(['2027/1/1,元日'], '月日,名称'));
    }

    public function test_見出しの2列目が違っても失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('見出し');
        (new HolidayCsvParser)->parse($this->rawCsv(['2027/1/1,元日'], '国民の祝日・休日月日,名称'));
    }

    public function test_HTMLが返ってきたら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse('<!DOCTYPE html><html><body>メンテナンス中</body></html>');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function 壊れた行(): array
    {
        return [
            '存在しない日' => ['2027/2/30,祝日'],
            '月が13' => ['2027/13/1,祝日'],
            'ハイフン区切り' => ['2027-01-01,元日'],
            '年が2桁' => ['27/1/1,元日'],
            '時刻付き' => ['2027/1/1 0:00,元日'],
            '先頭に文字' => ['x2027/1/1,元日'],
            '祝日名が空' => ['2027/1/1,'],
            '祝日名が全角空白だけ' => ['2027/1/1,　'],
            '祝日名に制御文字' => ["2027/1/1,元\x01日"],
            '余分な列に値' => ['2027/1/1,元日,xx'],
            '改行が消えて2行がつながった' => ['2027/11/3,文化の日2027/11/23,勤労感謝の日'],
            '列が足りない' => ['2027/1/1'],
        ];
    }

    #[DataProvider('壊れた行')]
    public function test_おかしな行が1つでもあれば全体を失敗にする(string $line): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse($this->rawCsv(['2026/1/1,元日', $line]));
    }

    public function test_引用符の閉じ忘れで後ろの行が祝日名に吸い込まれたら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('祝日名');
        (new HolidayCsvParser)->parse($this->rawCsv(['2027/1/1,"元日', '2027/1/11,成人の日', '2027/2/11,建国記念の日']));
    }

    public function test_壊れたUTF8の祝日名は失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        (new HolidayCsvParser)->parse("国民の祝日・休日月日,国民の祝日・休日名称\n2027/1/1,元日\xFF\n");
    }

    public function test_エラーは空行を数えずに何件目かを示す(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('2 件目');
        (new HolidayCsvParser)->parse("国民の祝日・休日月日,国民の祝日・休日名称\n\n2027/1/1,元日\ninvalid\n");
    }

    public function test_日付が重複したら失敗(): void
    {
        $this->expectException(InvalidHolidayDataException::class);
        $this->expectExceptionMessage('重複');
        (new HolidayCsvParser)->parse($this->rawCsv(['2027/1/1,元日', '2027/01/01,元日']));
    }
}
