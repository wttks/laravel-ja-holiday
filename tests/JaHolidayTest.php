<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Wttks\JaHoliday\Exceptions\HolidayOutOfRangeException;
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

    public function test_スラッシュ区切りとゼロ埋めなしも受け付ける(): void
    {
        $this->assertTrue(JaHoliday::isHoliday('2027/1/1'));
        $this->assertTrue(JaHoliday::isHoliday('2027-1-11'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function 受け付けない日付(): array
    {
        return [
            '存在しない日（Carbon だと 3/2 に繰り上がる）' => ['2027-02-30'],
            '0日（Carbon だと前月末になる）' => ['2028-01-00'],
            '13月' => ['2027-13-01'],
            '空文字（Carbon だと今日）' => [''],
            '年だけ' => ['2027'],
            '相対表現' => ['tomorrow'],
            '時刻付き' => ['2027-01-01 10:00'],
            '区切りが混在' => ['2027-01/01'],
            '和暦' => ['R9.1.1'],
        ];
    }

    #[DataProvider('受け付けない日付')]
    public function test_不正な日付の文字列は例外(string $date): void
    {
        $this->expectException(InvalidArgumentException::class);
        JaHoliday::isHoliday($date);
    }

    public function test_DateTimeはタイムゾーンを変えずにその日付で判定する(): void
    {
        // UTC では 2026-12-31 15:30 だが、東京の日付 2027-01-01 で判定する
        $tokyo = new DateTimeImmutable('2027-01-01 00:30:00', new DateTimeZone('Asia/Tokyo'));
        $this->assertTrue(JaHoliday::isHoliday($tokyo));
        $this->assertTrue(JaHoliday::isHoliday(CarbonImmutable::parse('2027-01-01 23:59:59')));
    }

    public function test_範囲内なら判定し_範囲外なら例外(): void
    {
        $this->assertTrue(JaHoliday::isHolidayOrFail('1955-01-01'));
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-12-31'));
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-11-23'));

        $this->expectException(HolidayOutOfRangeException::class);
        $this->expectExceptionMessage('2028-01-01');
        JaHoliday::isHolidayOrFail('2028-01-01');
    }

    public function test_最初の年より前も例外(): void
    {
        $this->expectException(HolidayOutOfRangeException::class);
        JaHoliday::isHolidayOrFail('1954-12-31');
    }

    public function test_月の祝日一覧(): void
    {
        $this->assertSame(['2027-01-01' => '元日', '2027-01-11' => '成人の日'], JaHoliday::forMonth(2027, 1));
        $this->assertSame([], JaHoliday::forMonth(2027, 6));
        $this->assertSame([], JaHoliday::forMonth(2027, 12));
    }

    public function test_月が13なら例外(): void
    {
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

    public function test_取得済みが同梱と同じ年までならそちらを使う(): void
    {
        $holidays = $this->bundled();
        unset($holidays['2027-11-23']);
        $holidays['2027-11-24'] = '勤労感謝の日';
        $this->putStorage($this->csvOf($holidays));

        $this->assertSame($this->storageCsv, JaHoliday::sourcePath());
        $this->assertTrue(JaHoliday::isHoliday('2027-11-24'));
    }

    public function test_取得済みが同梱より新しい年まであればそちらを使う(): void
    {
        $this->putStorage($this->csvOf($this->withYear2028()));

        $this->assertSame(2028, JaHoliday::lastYear());
        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_取得済みが同梱より古ければ同梱を使う(): void
    {
        $this->putStorage($this->csvOf($this->bundledUntil(2026)));

        $this->assertSame(2027, JaHoliday::lastYear());
        $this->assertSame(realpath(JaHolidayServiceProvider::BUNDLED_CSV), realpath(JaHoliday::sourcePath()));
    }

    public function test_同じ秒_同じサイズで差し替えられても読み直す(): void
    {
        $moved = $this->bundled();
        unset($moved['2027-11-23']);
        $moved['2027-11-24'] = '勤労感謝の日';
        $this->putStorage($this->csvOf($moved));
        touch($this->storageCsv, 1_700_000_000);
        $this->assertTrue(JaHoliday::isHoliday('2027-11-24'));

        // 同じサイズの正しいデータを別名で書き、mtime を揃えて rename（別プロセスの更新を想定・flush しない）
        $next = $this->storageCsv.'.next';
        file_put_contents($next, $this->csvOf($this->bundled()));
        $this->assertSame(filesize($this->storageCsv), filesize($next));
        touch($next, 1_700_000_000);
        rename($next, $this->storageCsv);

        $this->assertTrue(JaHoliday::isHoliday('2027-11-23'));
        $this->assertFalse(JaHoliday::isHoliday('2027-11-24'));
    }

    public function test_取得済みが壊れていたら同梱に逃げず失敗する(): void
    {
        $this->putStorage('broken');

        $this->expectException(InvalidHolidayDataException::class);
        JaHoliday::isHoliday('2027-01-01');
    }

    public function test_取得済みが1件だけなら読み込み時にも失敗する(): void
    {
        $this->putStorage($this->csvOf(['2027-01-01' => '元日']));

        $this->expectException(InvalidHolidayDataException::class);
        JaHoliday::isHoliday('2027-11-23');
    }

    public function test_取得済みの途中の年が抜けていたら読み込み時にも失敗する(): void
    {
        $holidays = array_filter($this->bundled(), static fn (string $d): bool => ! str_starts_with($d, '2026-'), ARRAY_FILTER_USE_KEY);
        $this->putStorage($this->csvOf($holidays));

        $this->expectException(InvalidHolidayDataException::class);
        JaHoliday::isCovered('2026-01-01');
    }
}
