<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Review;

use Wttks\JaHoliday\HolidayChangeSet;

/**
 * 祝日データに変更があったとき、取り込んでよいかを決める確認役。
 *
 * config('ja-holiday.reviewer') にクラス名を書くと差し替わる（例: Web 検索で裏を取る AI の確認役）。
 * 例外を投げたとき（AI が使えない・時間切れなど）は RuleBasedReviewer に戻す。
 * 根拠が見つからない・判断できないときは例外ではなく ReviewResult::reject() を返すこと
 * （例外だと機械判定に戻って通ってしまう）。
 *
 * データの崩れと、いまのデータの年の範囲で今日より前の日付の変更は、確認役より前に止まる。
 * ただし、まだ入っていない年の追加は今日より前の日付を含むことがある（年明けに来年分を補う場合）。
 * settle_days を設定していると、止めている間は更新のたびに呼ばれる。見つけた日には未来だった変更が、
 * 今日より前の日付になって渡ることがある。
 * review() は更新のロックを持ったまま呼ばれる。時間の上限を設けること。
 * reason・evidence はそのままログ・メールに載る（API キーなどを入れない）。
 */
interface HolidayChangeReviewer
{
    public function review(HolidayChangeSet $changes): ReviewResult;
}
