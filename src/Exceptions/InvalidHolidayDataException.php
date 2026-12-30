<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Exceptions;

use RuntimeException;

/**
 * 祝日 CSV の中身が想定と違う（見出し・日付・件数・重複）ときに投げる
 */
class InvalidHolidayDataException extends RuntimeException
{
}
