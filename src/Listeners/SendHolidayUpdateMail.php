<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Listeners;

use Illuminate\Support\Facades\Notification;
use Throwable;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;

/**
 * config('ja-holiday.notify.mail') に宛先があるときだけ、更新結果をメールで知らせる
 */
final class SendHolidayUpdateMail
{
    public function handle(HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed $event): void
    {
        $to = array_values(array_filter(
            (array) config('ja-holiday.notify.mail', []),
            static fn ($address): bool => is_string($address) && trim($address) !== '',
        ));

        if ($to === []) {
            return;
        }

        try {
            Notification::route('mail', array_map('trim', $to))->notifyNow(new HolidayUpdateNotification($event));
        } catch (Throwable $e) {
            // メールが送れなくても更新の結果（保存済み）は変えない。失敗はログに残す
            report($e);
        }
    }
}
