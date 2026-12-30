<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * 祝日データの変更を確認役が認めず、取り込まなかった
 */
final class HolidayUpdateRejected
{
    /**
     * @param  string  $pendingId  保留データの識別子（--force=識別子 で取り込む）
     */
    public function __construct(
        public readonly HolidayChangeSet $changes,
        public readonly ReviewResult $review,
        public readonly string $pendingId,
    ) {}
}
