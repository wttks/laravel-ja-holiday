<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

use Throwable;

/**
 * 祝日データの更新に失敗した（取得できない・データが壊れている・保存できない）
 */
final class HolidayUpdateFailed
{
    public function __construct(
        public readonly string $message,
        public readonly ?Throwable $exception = null,
    ) {}
}
