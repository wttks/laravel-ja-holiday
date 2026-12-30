<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * 変更のある祝日データを取り込んだ（変更が無いときは出ない）
 */
final class HolidaysUpdated
{
    public function __construct(
        public readonly HolidayChangeSet $changes,
        public readonly ReviewResult $review,
        public readonly bool $forced = false,
        public readonly string $note = '',
    ) {}
}
