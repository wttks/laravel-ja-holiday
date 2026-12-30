<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Exceptions;

use RuntimeException;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * 祝日データの変更を確認役が認めなかった（人が確かめて --force=識別子 で入れる。
 * settle_days を設定していれば、内閣府のデータが同じまま日数が過ぎると反映する）
 */
class HolidayUpdateRejectedException extends RuntimeException
{
    public function __construct(
        public readonly HolidayChangeSet $changes,
        public readonly ReviewResult $review,
        public readonly string $pendingId,
        /** 内閣府のデータが同じままなら自動で反映する日（null＝自動では反映しない） */
        public readonly ?string $autoApplyOn = null,
    ) {
        parent::__construct('祝日データの変更を取り込みませんでした（'.$review->reviewer.'）: '.$review->reason);
    }
}
