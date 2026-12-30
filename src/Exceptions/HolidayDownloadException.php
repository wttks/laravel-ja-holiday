<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Exceptions;

use RuntimeException;

/**
 * 祝日 CSV の取得・保存に失敗したときに投げる
 */
class HolidayDownloadException extends RuntimeException
{
}
