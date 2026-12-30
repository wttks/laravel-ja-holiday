<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;
use Wttks\JaHoliday\HolidayDataValidator;

class HolidayDataValidatorTest extends TestCase
{
    private function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::TODAY);
    }

    private function assertInvalid(array $holidays, string $message, ?HolidayDataValidator $validator = null): void
    {
        try {
            ($validator ?? new HolidayDataValidator)->validate($holidays, $this->today());
            $this->fail('例外になるはず');
        } catch (InvalidHolidayDataException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_同梱のデータは通る(): void
    {
        (new HolidayDataValidator)->validate($this->bundled(), $this->today());
        $this->addToAssertionCount(1);
    }

    public function test_全体の最低件数ちょうどは通り_1件足りなければ失敗(): void
    {
        (new HolidayDataValidator(1067))->validate($this->bundled(), $this->today());
        $this->addToAssertionCount(1);

        $this->assertInvalid($this->bundled(), '少なすぎ', new HolidayDataValidator(1068));
    }

    public function test_途中の年が丸ごと抜けたら失敗(): void
    {
        $holidays = array_filter($this->bundled(), static fn (string $d): bool => ! str_starts_with($d, '2026-'), ARRAY_FILTER_USE_KEY);

        $this->assertInvalid($holidays, '2026年が 0件');
    }

    public function test_最後の年が途中で切れたら失敗(): void
    {
        // 2027年は元日だけ（末尾が切れた）
        $holidays = array_filter($this->bundled(), static fn (string $d): bool => $d < '2027-01-02', ARRAY_FILTER_USE_KEY);

        $this->assertInvalid($holidays, '2027年が 1件');
    }

    public function test_年ごとの最低件数ちょうどは通り_1件足りなければ失敗(): void
    {
        // 1955年は 9件
        (new HolidayDataValidator(500, 9))->validate($this->bundled(), $this->today());
        $this->addToAssertionCount(1);

        $this->assertInvalid($this->bundled(), '1955年が 9件', new HolidayDataValidator(500, 10));
    }

    public function test_年の誤記で範囲が先へ飛んだら失敗(): void
    {
        $holidays = $this->bundled();
        unset($holidays['2027-11-23']);
        $holidays['2097-11-23'] = '勤労感謝の日';

        $this->assertInvalid($holidays, '先すぎ');
    }

    public function test_最後の年は今年プラス2年まで(): void
    {
        // 今日 2026年 → 2028年までは通る
        (new HolidayDataValidator)->validate($this->withYear2028(), $this->today());
        $this->addToAssertionCount(1);

        $holidays = $this->withYear2028();
        foreach ($this->withYear2028() as $date => $name) {
            if (str_starts_with($date, '2028-')) {
                $holidays['2029'.substr($date, 4)] = $name;
            }
        }
        $this->assertInvalid($holidays, '2029年');
    }

    public function test_今日を渡さなければ最後の年の先すぎは見ない(): void
    {
        $holidays = $this->bundled();
        (new HolidayDataValidator(500, 9, 0))->validate($holidays);
        $this->addToAssertionCount(1);

        $this->assertInvalid($holidays, '先すぎ', new HolidayDataValidator(500, 9, 0));
    }

    public function test_毎年ある日が欠けたら失敗(): void
    {
        $holidays = $this->bundled();
        unset($holidays['2027-11-23']);
        $this->assertInvalid($holidays, '2027年に 11-23 がありません');

        $holidays = $this->bundled();
        unset($holidays['1990-01-01']);
        $this->assertInvalid($holidays, '1990年に 01-01 がありません');
    }

    public function test_毎年ある日の確認は設定で外せる(): void
    {
        $holidays = $this->bundled();
        unset($holidays['2027-11-23']);

        (new HolidayDataValidator(500, 9, 2, []))->validate($holidays, $this->today());
        $this->addToAssertionCount(1);
    }

    public function test_祝日法の施行年ちょうどは通り_その前の年は失敗(): void
    {
        // 1948年に 9件と毎年ある日を入れ、1949〜1954年も埋めて連続にする
        $holidays = [];
        for ($y = 1948; $y <= 1954; $y++) {
            foreach (array_keys(array_filter($this->bundled(), static fn (string $d): bool => str_starts_with($d, '1955-'), ARRAY_FILTER_USE_KEY)) as $d) {
                $holidays[$y.substr($d, 4)] = '祝日';
            }
        }
        $holidays += $this->bundled();
        ksort($holidays);

        (new HolidayDataValidator)->validate($holidays, $this->today());
        $this->addToAssertionCount(1);

        $this->assertInvalid(['1947-01-01' => '元日'] + $holidays, '最初の年');
    }

    public function test_祝日法より前の年は失敗(): void
    {
        $holidays = ['1947-01-01' => '元日'] + $this->bundled();

        $this->assertInvalid($holidays, '最初の年');
    }

    public function test_年ごとの件数(): void
    {
        $perYear = HolidayDataValidator::countPerYear($this->bundled());

        $this->assertSame(9, $perYear[1955]);
        $this->assertSame(17, $perYear[2027]);
        $this->assertSame(range(1955, 2027), array_keys($perYear));
    }
}
