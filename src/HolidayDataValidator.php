<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use DateTimeInterface;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;

/**
 * 祝日データ全体の検証。取得時と読み込み時の両方で同じものを使う。
 *
 * - 件数が min_rows 以上
 * - 最初の年〜最後の年のどの年にも min_per_year 件以上ある（年が丸ごと抜けた・誤記で範囲が飛んだを止める）
 * - 最後の年が「今年＋max_years_ahead」以内（2097年などの誤記を止める）。取得時だけ（$today を渡したとき）。
 *   読み込み時に見ると、利用側のテストで過去へ時間を戻したときに判定が全部例外になるため
 * - どの年にも required_dates（既定 元日 01-01・勤労感謝の日 11-23）がある
 *   （どちらも祝日法で日付が決まっている。2019年以降は振替休日の年を除き 11/23 がその年の最後の祝日なので、
 *   末尾が切れるとまずここで止まる。11/24 の振替休日だけが欠けた場合は見分けられない）
 */
final class HolidayDataValidator
{
    /** 祝日法の施行年。これより前の年は誤記とみなす */
    private const FIRST_POSSIBLE_YEAR = 1948;

    /**
     * @param  list<string>  $requiredDates  毎年必ずある月日（'MM-DD'）
     */
    public function __construct(
        private readonly int $minRows = 500,
        private readonly int $minPerYear = 9,
        private readonly int $maxYearsAhead = 2,
        private readonly array $requiredDates = ['01-01', '11-23'],
    ) {}

    /**
     * @param  array<string, string>  $holidays  'Y-m-d' => 祝日名（日付順）
     * @param  DateTimeInterface|null  $today  渡したときだけ「最後の年が先すぎないか」を確かめる（取得時）
     *
     * @throws InvalidHolidayDataException
     */
    public function validate(array $holidays, ?DateTimeInterface $today = null): void
    {
        if (count($holidays) < $this->minRows) {
            throw new InvalidHolidayDataException(
                '祝日データの件数が少なすぎます（'.count($holidays)."件・最低 {$this->minRows}件）。途中で切れた可能性があります。"
            );
        }

        if ($holidays === []) {
            throw new InvalidHolidayDataException('祝日データが空です。');
        }

        $perYear = self::countPerYear($holidays);
        $first = (int) array_key_first($perYear);
        $last = (int) array_key_last($perYear);

        if ($first < self::FIRST_POSSIBLE_YEAR) {
            throw new InvalidHolidayDataException("祝日データの最初の年（{$first}年）がおかしいです。");
        }

        $limit = $today === null ? null : (int) $today->format('Y') + $this->maxYearsAhead;
        if ($limit !== null && $last > $limit) {
            throw new InvalidHolidayDataException("祝日データの最後の年（{$last}年）が先すぎます（{$limit}年まで）。誤記の可能性があります。");
        }

        for ($year = $first; $year <= $last; $year++) {
            $count = $perYear[$year] ?? 0;
            if ($count < $this->minPerYear) {
                throw new InvalidHolidayDataException(
                    "祝日データの {$year}年が {$count}件しかありません（最低 {$this->minPerYear}件）。年が抜けたか途中で切れた可能性があります。"
                );
            }

            foreach ($this->requiredDates as $monthDay) {
                if (! isset($holidays[sprintf('%04d-%s', $year, $monthDay)])) {
                    throw new InvalidHolidayDataException(
                        "祝日データの {$year}年に {$monthDay} がありません（毎年ある祝日）。途中で切れた可能性があります。"
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $holidays
     * @return array<int, int> 年 => 件数（年順）
     */
    public static function countPerYear(array $holidays): array
    {
        $perYear = [];
        foreach (array_keys($holidays) as $date) {
            $year = (int) substr((string) $date, 0, 4);
            $perYear[$year] = ($perYear[$year] ?? 0) + 1;
        }
        ksort($perYear);

        return $perYear;
    }
}
