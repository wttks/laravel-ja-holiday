<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Listeners;

use Illuminate\Support\Facades\Notification;
use Throwable;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Events\HolidayUpdateStaged;
use Wttks\JaHoliday\Events\HolidayUpdateStagedCancelled;
use Wttks\JaHoliday\HolidayUpdater;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;

/**
 * config('ja-holiday.notify.mail') に宛先があるときだけ、更新結果をメールで知らせる。
 * HolidayUpdater がイベントより先に直接呼ぶ（イベントのリスナーにはしない）
 */
final class SendHolidayUpdateMail
{
    public function handle(HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed|HolidayUpdateStaged|HolidayUpdateStagedCancelled $event): void
    {
        // 空白を除いて重複を落とす（同じ宛先に2通送らない）
        $to = array_values(array_unique(array_filter(
            array_map(static fn ($address): string => is_string($address) ? trim($address) : '', (array) config('ja-holiday.notify.mail', [])),
            static fn (string $address): bool => $address !== '',
        )));

        if ($to === []) {
            return;
        }

        // 宛先ごとに送る（1件の宛先の誤りで全員に届かなくなるのを防ぐ・互いのアドレスも見せない）
        foreach ($to as $address) {
            try {
                Notification::route('mail', $address)->notifyNow(new HolidayUpdateNotification($event));
            } catch (Throwable $e) {
                // メールが送れなくても更新の結果（保存済み）は変えない。失敗はログに残す
                HolidayUpdater::report($e);
            }
        }
    }
}
