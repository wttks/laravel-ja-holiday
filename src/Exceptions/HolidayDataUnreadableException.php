<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Exceptions;

/**
 * 保存済みの祝日 CSV を読めない（権限が無い・ファイルでない等）。
 * 中身が壊れている（InvalidHolidayDataException）のとは違い、更新でも同梱で上書きしない
 * （読めないだけで中身は正しいかもしれず、上書きすると保存済みで取り込んだ変更が消える）
 */
class HolidayDataUnreadableException extends InvalidHolidayDataException {}
