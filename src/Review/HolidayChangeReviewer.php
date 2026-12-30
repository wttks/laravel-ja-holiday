<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Review;

use Wttks\JaHoliday\HolidayChangeSet;

/**
 * 祝日データに変更があったとき、取り込んでよいかを決める確認役。
 *
 * config('ja-holiday.reviewer') にクラス名を書くと差し替わる（例: Web 検索で裏を取る AI の確認役）。
 * 例外を投げたとき（AI が使えない・時間切れなど）は RuleBasedReviewer に戻す。
 * 今日より前の日付の変更・データの崩れは確認役より前に止まるので、ここには来ない。
 */
interface HolidayChangeReviewer
{
    public function review(HolidayChangeSet $changes): ReviewResult;
}
