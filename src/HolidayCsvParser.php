<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Throwable;
use Wttks\Csv\CsvReader;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;

/**
 * 内閣府の祝日 CSV（「国民の祝日・休日月日,国民の祝日・休日名称」）を読む。
 *
 * 1行でもおかしければ全体を失敗にする（一部だけ読めたデータで祝日が消えるのを防ぐ）。
 * 件数・年の連続などデータ全体の検証は HolidayDataValidator が行う。
 */
final class HolidayCsvParser
{
    /** 内閣府 CSV の見出し */
    public const HEADER = ['国民の祝日・休日月日', '国民の祝日・休日名称'];

    /**
     * @param  string  $raw  CSV の中身（SJIS のまま渡してよい。文字コードは laravel-csv が判定する）
     * @return array<string, string> 'Y-m-d' => 祝日名（日付順）
     *
     * @throws InvalidHolidayDataException
     */
    public function parse(string $raw): array
    {
        if (trim($raw) === '') {
            throw new InvalidHolidayDataException('祝日 CSV が空です。');
        }

        // 内閣府の CSV は改行で終わる。終わっていなければ最後の行が途中で切れている（祝日名が欠けても読めてしまう）
        if (! str_ends_with($raw, "\n")) {
            throw new InvalidHolidayDataException('祝日 CSV が改行で終わっていません。途中で切れた可能性があります。');
        }

        try {
            $rows = CsvReader::string($raw)->hasHeader(false)->rows()->all();
        } catch (Throwable $e) {
            throw new InvalidHolidayDataException('祝日 CSV を読めませんでした: '.$e->getMessage(), 0, $e);
        }

        $header = array_shift($rows);
        if (! is_array($header)
            || array_map('trim', array_slice($header, 0, 2)) !== self::HEADER
            || array_filter(array_slice($header, 2), static fn ($v): bool => trim((string) $v) !== '') !== []) {
            throw new InvalidHolidayDataException('祝日 CSV の見出しが想定と違います（取得元の形式が変わった可能性があります）。');
        }

        $holidays = [];
        // 行番号は「データの何件目か」（空行は数えない）。見出しの次を1件目とする
        foreach (array_values($rows) as $index => $row) {
            $no = $index + 1;

            if (count($row) < 2) {
                throw new InvalidHolidayDataException("祝日 CSV の {$no} 件目の列が足りません。");
            }

            foreach (array_slice($row, 2) as $extra) {
                if (trim((string) $extra) !== '') {
                    throw new InvalidHolidayDataException("祝日 CSV の {$no} 件目に余分な列があります。");
                }
            }

            $date = $this->normalizeDate((string) $row[0]);
            if ($date === null) {
                throw new InvalidHolidayDataException("祝日 CSV の {$no} 件目の日付が読めません。");
            }

            $name = $this->normalizeName((string) $row[1]);
            if ($name === null) {
                throw new InvalidHolidayDataException("祝日 CSV の {$no} 件目（{$date}）の祝日名がおかしい（空・改行・制御文字・文字化け）です。");
            }

            if (isset($holidays[$date])) {
                throw new InvalidHolidayDataException("祝日 CSV の {$no} 件目の日付 {$date} が重複しています。");
            }

            $holidays[$date] = $name;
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

    /**
     * 前後の空白（全角含む）を除いた祝日名。空・改行や制御文字入り・壊れた UTF-8 なら null
     * （引用符の閉じ忘れで後ろの行が名前に吸い込まれた場合は改行が入るのでここで止まる）
     */
    private function normalizeName(string $value): ?string
    {
        if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/u', $value)) {
            return null;
        }

        $name = (string) preg_replace('/\A[\s\x{3000}]+|[\s\x{3000}]+\z/u', '', $value);

        return $name === '' ? null : $name;
    }
}
