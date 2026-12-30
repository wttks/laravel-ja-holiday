<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

/**
 * いまの祝日データと、取得した祝日データの差分
 */
final class HolidayChangeSet
{
    /** @var array<string, string> 増えた日 'Y-m-d' => 祝日名 */
    public readonly array $added;

    /** @var array<string, string> 消えた日 'Y-m-d' => いまの祝日名 */
    public readonly array $removed;

    /** @var array<string, array{0: string, 1: string}> 名前が変わった日 'Y-m-d' => [いま, 新しい] */
    public readonly array $renamed;

    /**
     * @param  array<string, string>  $current  いまのデータ
     * @param  array<string, string>  $next  取得したデータ
     * @param  string  $today  'Y-m-d'（これより前を「過去」とする）
     */
    public function __construct(
        public readonly array $current,
        public readonly array $next,
        public readonly string $today,
    ) {
        $this->added = array_diff_key($next, $current);
        $this->removed = array_diff_key($current, $next);

        $renamed = [];
        foreach (array_intersect_key($next, $current) as $date => $name) {
            if ($current[$date] !== $name) {
                $renamed[$date] = [$current[$date], $name];
            }
        }
        $this->renamed = $renamed;
    }

    public function isEmpty(): bool
    {
        return $this->added === [] && $this->removed === [] && $this->renamed === [];
    }

    /**
     * 今日より前の日付の変更（起こり得ない＝壊れたデータ）
     *
     * @return list<string> 日付
     */
    public function pastDates(): array
    {
        $dates = array_keys($this->added + $this->removed + $this->renamed);
        $past = array_values(array_filter($dates, fn (string $date): bool => $date < $this->today));
        sort($past);

        return $past;
    }

    /**
     * 変更のあった年
     *
     * @return list<int>
     */
    public function changedYears(): array
    {
        $years = array_unique(array_map(
            static fn (string $date): int => (int) substr($date, 0, 4),
            array_keys($this->added + $this->removed + $this->renamed),
        ));
        sort($years);

        return $years;
    }

    /**
     * その年の件数（いま／取得した）
     *
     * @return array{0: int, 1: int}
     */
    public function countsInYear(int $year): array
    {
        $prefix = sprintf('%04d-', $year);
        $count = static fn (array $holidays): int => count(array_filter(
            array_keys($holidays),
            static fn (string $date): bool => str_starts_with($date, $prefix),
        ));

        return [$count($this->current), $count($this->next)];
    }

    /**
     * 表示用の行（日付順）
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->added as $date => $name) {
            $lines[$date.'+'] = "追加 {$date} {$name}";
        }
        foreach ($this->removed as $date => $name) {
            $lines[$date.'-'] = "削除 {$date} {$name}";
        }
        foreach ($this->renamed as $date => [$old, $new]) {
            $lines[$date.'~'] = "名前 {$date} {$old} → {$new}";
        }
        ksort($lines);

        return array_values($lines);
    }
}
