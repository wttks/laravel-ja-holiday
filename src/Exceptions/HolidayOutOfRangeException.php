<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Exceptions;

use OutOfRangeException;

/**
 * 祝日データにまだ無い年（翌々年など）の日付を判定しようとした
 */
class HolidayOutOfRangeException extends OutOfRangeException
{
}
