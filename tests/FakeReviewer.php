<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use RuntimeException;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * テスト用の確認役（null なら使えない＝例外）
 */
final class FakeReviewer implements HolidayChangeReviewer
{
    public int $calls = 0;

    /**
     * @param  string|null  $advanceTo  判断の間に進める時刻（日付の変わり目の再現用）
     */
    public function __construct(
        private readonly ?ReviewResult $result,
        private readonly ?string $advanceTo = null,
        private readonly string $error = 'AI が使えない',
    ) {}

    public function review(HolidayChangeSet $changes): ReviewResult
    {
        $this->calls++;
        if ($this->advanceTo !== null) {
            CarbonImmutable::setTestNow($this->advanceTo);
        }

        return $this->result ?? throw new RuntimeException($this->error);
    }
}
