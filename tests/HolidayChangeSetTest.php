<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\RuleBasedReviewer;

class HolidayChangeSetTest extends TestCase
{
    public function test_追加_削除_名前の変更を分ける(): void
    {
        $changes = new HolidayChangeSet(
            ['2027-01-01' => '元日', '2027-11-23' => '勤労感謝の日', '2027-02-23' => '天皇誕生日'],
            ['2027-01-01' => '元日', '2027-11-24' => '勤労感謝の日', '2027-02-23' => '新しい名前'],
            self::TODAY,
        );

        $this->assertSame(['2027-11-24' => '勤労感謝の日'], $changes->added);
        $this->assertSame(['2027-11-23' => '勤労感謝の日'], $changes->removed);
        $this->assertSame(['2027-02-23' => ['天皇誕生日', '新しい名前']], $changes->renamed);
        $this->assertFalse($changes->isEmpty());
        $this->assertSame([
            '名前 2027-02-23 天皇誕生日 → 新しい名前',
            '削除 2027-11-23 勤労感謝の日',
            '追加 2027-11-24 勤労感謝の日',
        ], $changes->lines());
    }

    public function test_同じなら空(): void
    {
        $this->assertTrue((new HolidayChangeSet($this->bundled(), $this->bundled(), self::TODAY))->isEmpty());
    }

    public function test_今日より前の変更だけを過去とする(): void
    {
        $changes = new HolidayChangeSet(
            ['2026-12-29' => 'A', '2026-12-30' => 'B'],
            ['2026-12-31' => 'C'],
            '2026-12-30',
        );

        // 昨日は過去・今日と明日は過去でない
        $this->assertSame(['2026-12-29'], $changes->pastDates());
    }

    public function test_いまのデータに無い年の追加は過去扱いしない(): void
    {
        // 年明け（2028-01-10）に 2028年分を補う：2028-01-01 は今日より前だが、いまのデータ（2027年まで）の範囲外
        $changes = new HolidayChangeSet($this->bundled(), $this->withYear2028(), '2028-01-10');

        $this->assertSame([], $changes->pastDates());
    }

    public function test_いまのデータの範囲内の過去の名前の変更は過去扱い(): void
    {
        $next = $this->bundled();
        $next['2026-01-01'] = '元旦';

        $this->assertSame(['2026-01-01'], (new HolidayChangeSet($this->bundled(), $next, self::TODAY))->pastDates());
    }

    public function test_年ごとの件数(): void
    {
        $changes = new HolidayChangeSet($this->bundled(), $this->withYear2028(), self::TODAY);

        $this->assertSame([2028], $changes->changedYears());
        $this->assertSame([0, 17], $changes->countsInYear(2028));
        $this->assertSame([17, 17], $changes->countsInYear(2027));
    }

    public function test_機械判定_件数が減ったら止める(): void
    {
        $next = $this->bundled();
        unset($next['2027-11-23']);

        $review = (new RuleBasedReviewer)->review(new HolidayChangeSet($this->bundled(), $next, self::TODAY));

        $this->assertFalse($review->approved);
        $this->assertStringContainsString('17件 → 16件に減って', $review->reason);
        $this->assertSame(RuleBasedReviewer::NAME, $review->reviewer);
    }

    public function test_機械判定_件数が同じ移動は取り込む(): void
    {
        $this->assertTrue((new RuleBasedReviewer)->review(new HolidayChangeSet($this->bundled(), $this->movedUmiNoHi(), self::TODAY))->approved);
    }

    public function test_機械判定_名前の変更は止める(): void
    {
        $next = $this->bundled();
        $next['2027-11-23'] = '勤労感';

        $review = (new RuleBasedReviewer)->review(new HolidayChangeSet($this->bundled(), $next, self::TODAY));

        $this->assertFalse($review->approved);
        $this->assertStringContainsString('「勤労感謝の日」→「勤労感」', $review->reason);
    }

    public function test_機械判定_新しい年は15件ちょうどなら取り込み_14件なら止める(): void
    {
        $this->assertTrue((new RuleBasedReviewer)->review(new HolidayChangeSet($this->bundled(), $this->withYear2028(15), self::TODAY))->approved);

        $review = (new RuleBasedReviewer)->review(new HolidayChangeSet($this->bundled(), $this->withYear2028(14), self::TODAY));
        $this->assertFalse($review->approved);
        $this->assertStringContainsString('2028年の祝日が 14件しか', $review->reason);
    }

    public function test_機械判定_基準の年より前は件数を見ない(): void
    {
        $current = ['1999-01-01' => '元日'];
        $next = ['1999-01-01' => '元日', '1999-01-15' => '成人の日'];

        $this->assertTrue((new RuleBasedReviewer(15, 2000))->review(new HolidayChangeSet($current, $next, '1998-12-01'))->approved);
        $this->assertFalse((new RuleBasedReviewer(15, 1999))->review(new HolidayChangeSet($current, $next, '1998-12-01'))->approved);
    }
}
