<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

/**
 * 反映待ちにしていた変更を取り下げた（待つ間に内閣府のデータが元に戻り、変更が無くなった）
 */
final class HolidayUpdateStagedCancelled {}
