<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Events\HolidayUpdateStaged;
use Wttks\JaHoliday\Events\HolidayUpdateStagedCancelled;
use Wttks\JaHoliday\Review\ReviewResult;

/**
 * 祝日データの更新結果のメール（取り込んだ・反映待ちにした・反映待ちを取り下げた・止めた・失敗した）
 */
final class HolidayUpdateNotification extends Notification
{
    public function __construct(
        private readonly HolidaysUpdated|HolidayUpdateRejected|HolidayUpdateFailed|HolidayUpdateStaged|HolidayUpdateStagedCancelled $event,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = (string) config('app.name');
        $mail = (new MailMessage)
            ->greeting('祝日データのお知らせ')
            ->salutation($app);

        if ($this->event instanceof HolidayUpdateFailed) {
            return $mail->error()
                ->subject("[{$app}] 祝日データの更新に失敗しました")
                ->line('祝日データの更新（内閣府の CSV の取得・検証・保存、または --force の取り込み）に失敗しました。保存済みの祝日データは書き換えていません。')
                ->line('いまの祝日データで判定できているか（祝日の判定でエラーになっていないか）を確かめてください。')
                ->line('理由: '.self::plain($this->event->message))
                ->line('翌年分が取り込めないままだと、その年の営業日を判定できません。');
        }

        if ($this->event instanceof HolidayUpdateStagedCancelled) {
            return $mail->subject("[{$app}] 見つけていた祝日データの変更を取り下げました")
                ->line('見つけていた祝日データの変更は、内閣府のデータといまの祝日データの差が無くなったため取り下げました（内閣府のデータが元に戻った等）。')
                ->line('止めていた変更の --force の識別子も使えなくなりました。');
        }

        if ($this->event instanceof HolidayUpdateRejected) {
            $mail->error()
                ->subject("[{$app}] 祝日データの変更を取り込みませんでした（確認が必要です）")
                ->line('内閣府の祝日 CSV に変更がありましたが、確認役が取り込みを止めました。')
                ->line("内容を確かめ、正しければ `php artisan ja-holiday:update --force={$this->event->pendingId}` で取り込んでください。")
                ->line($this->event->autoApplyOn !== null
                    ? "内閣府のデータが同じままなら、{$this->event->autoApplyOn} 以降の更新で反映します（内閣府が直さなかった変更は正しいとみなします）。止めたい場合はそれまでに対応してください。"
                    : '待つ間に日付が来る変更を含むか、待つ日数が 0 のため、自動では反映しません。')
                ->line('止めている間は、更新のたびに確認役に聞き直し、このお知らせを送ります。')
                ->line('いまの祝日データに入っている年の変更は、その日付を過ぎると --force でも取り込めません（過去の祝日は変わらないため）。その場合は README の「手で置く」を参照してください。新しい年の追加はこの制限の対象外です。');
        } elseif ($this->event instanceof HolidayUpdateStaged) {
            $mail->subject("[{$app}] 祝日データの変更を見つけました（{$this->event->applyOn} に反映予定）")
                ->line("内閣府の祝日 CSV に変更がありました。すぐには反映せず、{$this->event->applyOn} 以降の最初の更新で反映します。")
                ->line('それまでに内閣府が直した場合は、直した内容で数え直します（変更が無くなれば反映しません）。');
        } else {
            $mail->subject("[{$app}] 祝日データを更新しました")
                ->line($this->event->forced
                    ? '内閣府の祝日 CSV の変更を、--force で取り込みました。'
                    : '内閣府の祝日 CSV の変更を取り込みました。');
            if ($this->event->note !== '') {
                $mail->line($this->event->note);
            }
        }

        $mail->line('変更:');
        foreach ($this->event->changes->lines() as $line) {
            $mail->line('・'.self::plain($line));
        }

        return $this->withReview($mail, $this->event->review);
    }

    private function withReview(MailMessage $mail, ReviewResult $review): MailMessage
    {
        $mail->line('確認役: '.self::plain($review->reviewer).($review->fallback ? '（本来の確認役が使えず機械判定）' : ''))
            ->line('判断: '.($review->approved ? '取り込む' : '止める').' — '.self::plain($review->reason));

        foreach ($review->evidence as $evidence) {
            $mail->line('根拠: '.self::plain($evidence));
        }

        return $mail;
    }

    /**
     * 取得元・確認役から来た文字をマークダウンとして解釈させない（リンクや強調にしない）
     */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_\[\]()#!<>|~])/', '\\\\$1', $text);
    }
}
