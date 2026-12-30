<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Review;

use Wttks\JaHoliday\HolidayChangeSet;

/**
 * AI を使わない既定の確認役。
 *
 * - 変更のあった年で件数が減っていたら止める（祝日が減る改正はまれ。天皇の代替わりなどは人が確かめて --force）
 * - 変更のあった年が since_year 以降なら min_per_year 件以上あること（新しい年が途中で切れていないか）
 * - 名前の変更は止める（まれ。末尾が切れて「勤労感謝の日 → 勤労感」になった場合もここで止まる）
 * - それ以外（日付の移動・追加）は取り込む
 */
final class RuleBasedReviewer implements HolidayChangeReviewer
{
    public const NAME = '機械判定';

    public function __construct(
        private readonly int $minPerYear = 15,
        private readonly int $sinceYear = 2000,
    ) {}

    public function review(HolidayChangeSet $changes): ReviewResult
    {
        $problems = [];
        foreach ($changes->renamed as $date => [$old, $new]) {
            $problems[] = "{$date} の名前が「{$old}」→「{$new}」に変わっています";
        }

        foreach ($changes->changedYears() as $year) {
            [$current, $next] = $changes->countsInYear($year);

            if ($next < $current) {
                $problems[] = "{$year}年の祝日が {$current}件 → {$next}件に減っています";
            }

            if ($year >= $this->sinceYear && $next < $this->minPerYear) {
                $problems[] = "{$year}年の祝日が {$next}件しかありません（{$this->minPerYear}件以上を想定）";
            }
        }

        if ($problems !== []) {
            return ReviewResult::reject(implode('。', $problems).'。', self::NAME);
        }

        return ReviewResult::approve('件数の減少なし・各年の件数も想定どおり。', self::NAME);
    }
}
