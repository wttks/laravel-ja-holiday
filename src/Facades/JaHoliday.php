<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static bool isHoliday(\DateTimeInterface|string $date)
 * @method static bool isHolidayOrFail(\DateTimeInterface|string $date)
 * @method static string|null name(\DateTimeInterface|string $date)
 * @method static array<string, string> forMonth(int $year, int $month)
 * @method static array<string, string> forYear(int $year)
 * @method static bool isCovered(\DateTimeInterface|string $date)
 * @method static int firstYear()
 * @method static int lastYear()
 * @method static array<string, string> all()
 * @method static string sourcePath()
 * @method static string storagePath()
 * @method static array<string, string> bundled()
 * @method static void flush()
 *
 * @see \Wttks\JaHoliday\JaHoliday
 */
class JaHoliday extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Wttks\JaHoliday\JaHoliday::class;
    }
}
