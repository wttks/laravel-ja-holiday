<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Throwable;
use Wttks\Csv\CsvReader;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;

/**
 * 内閣府の祝日 CSV（「国民の祝日・休日月日,国民の祝日・休日名称」）を読む。
 *
 * 1か所でもおかしければ全体を失敗にする（一部だけ読めたデータで祝日が消えるのを防ぐ）。
 */
final class HolidayCsvParser
{
    /** 内閣府 CSV の見出し */
    public const HEADER = ['国民の祝日・休日月日', '国民の祝日・休日名称'];

    /**
     * @param  string  $raw  CSV の中身（SJIS のまま渡してよい。文字コードは laravel-csv が判定する）
     * @param  int  $minRows  これより少なければ壊れているとみなす
     * @return array<string, string> 'Y-m-d' => 祝日名（日付順）
     *
     * @throws InvalidHolidayDataException
     */
    public function parse(string $raw, int $minRows = 1): array
    {
        if (trim($raw) === '') {
            throw new InvalidHolidayDataException('祝日 CSV が空です。');
        }

        try {
            $rows = CsvReader::string($raw)->hasHeader(false)->rows()->all();
        } catch (Throwable $e) {
            throw new InvalidHolidayDataException('祝日 CSV を読めませんでした: '.$e->getMessage(), 0, $e);
        }

        $header = array_shift($rows);
        if (! is_array($header) || array_map('trim', array_slice($header, 0, 2)) !== self::HEADER) {
            throw new InvalidHolidayDataException('祝日 CSV の見出しが想定と違います（取得元の形式が変わった可能性があります）。');
        }

        $holidays = [];
        foreach ($rows as $index => $row) {
            // 見出しが1行目なので、データの行番号は +2
            $line = $index + 2;

            if (count($row) < 2) {
                throw new InvalidHolidayDataException("祝日 CSV の {$line} 行目の列が足りません。");
            }

            $date = $this->normalizeDate((string) $row[0]);
            if ($date === null) {
                throw new InvalidHolidayDataException("祝日 CSV の {$line} 行目の日付が読めません。");
            }

            $name = trim((string) $row[1]);
            if ($name === '') {
                throw new InvalidHolidayDataException("祝日 CSV の {$line} 行目の祝日名が空です。");
            }

            if (isset($holidays[$date])) {
                throw new InvalidHolidayDataException("祝日 CSV の {$line} 行目の日付 {$date} が重複しています。");
            }

            $holidays[$date] = $name;
        }

        if (count($holidays) < $minRows) {
            throw new InvalidHolidayDataException(
                '祝日 CSV の件数が少なすぎます（'.count($holidays)."件・最低 {$minRows}件）。途中で切れた可能性があります。"
            );
        }

        ksort($holidays);

        return $holidays;
    }

    /**
     * 「1955/1/1」→「1955-01-01」。正しい日付でなければ null
     */
    private function normalizeDate(string $value): ?string
    {
        if (! preg_match('#\A(\d{4})/(\d{1,2})/(\d{1,2})\z#', trim($value), $m)) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
