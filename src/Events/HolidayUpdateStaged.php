<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * 確認役が認めた変更を「反映待ち」にした（settle_days を設定したとき・新しく見つけたときだけ出る）
 */
final class HolidayUpdateStaged
{
    /**
     * @param  string  $applyOn  反映する日（'Y-m-d'・この日以降の最初の更新で反映する）
     */
    public function __construct(
        public readonly HolidayChangeSet $changes,
        public readonly ReviewResult $review,
        public readonly string $applyOn,
    ) {}
}
