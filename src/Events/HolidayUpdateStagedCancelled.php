<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Events;

/**
 * 見つけていた変更（反映待ち・止めたもの）を取り下げた（待つ間に内閣府のデータが元に戻る等で、いまのデータとの差が無くなった）
 */
final class HolidayUpdateStagedCancelled {}
