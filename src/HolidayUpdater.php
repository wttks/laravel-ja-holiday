<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Illuminate\Support\Facades\Http;
use Throwable;
use Wttks\JaHoliday\Exceptions\HolidayDownloadException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;

/**
 * 内閣府の祝日 CSV を取得して storage に保存する。
 *
 * 検証に通ったときだけ、一時ファイルに書いてから差し替える（途中で切れたファイルを残さない）。
 */
class HolidayUpdater
{
    public function __construct(
        private readonly JaHoliday $holidays,
        private readonly HolidayCsvParser $parser,
        private readonly string $sourceUrl,
        private readonly int $timeout,
        private readonly int $minRows,
    ) {}

    /**
     * @return array{count: int, first_year: int, last_year: int, path: string}
     *
     * @throws HolidayDownloadException 取得・保存に失敗した
     * @throws InvalidHolidayDataException 取得した CSV の中身がおかしい
     */
    public function update(): array
    {
        $raw = $this->download();
        $parsed = $this->parser->parse($raw, $this->minRows);

        $newLastYear = (int) substr((string) array_key_last($parsed), 0, 4);
        $currentLastYear = $this->currentLastYear();
        if ($currentLastYear !== null && $newLastYear < $currentLastYear) {
            // 公開済みの年が消えることは通常ない＝取得元の異常とみなして書かない
            throw new InvalidHolidayDataException(
                "取得した祝日 CSV は {$newLastYear}年までで、いまのデータ（{$currentLastYear}年まで）より短いため保存しません。"
            );
        }

        $path = $this->holidays->storagePath();
        $this->write($path, $raw);
        $this->holidays->flush();

        return [
            'count' => count($parsed),
            'first_year' => (int) substr((string) array_key_first($parsed), 0, 4),
            'last_year' => $newLastYear,
            'path' => $path,
        ];
    }

    private function download(): string
    {
        try {
            $response = Http::timeout($this->timeout)->get($this->sourceUrl);
        } catch (Throwable $e) {
            throw new HolidayDownloadException('祝日 CSV を取得できませんでした: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new HolidayDownloadException("祝日 CSV を取得できませんでした（HTTP {$response->status()}）。");
        }

        return $response->body();
    }

    private function currentLastYear(): ?int
    {
        try {
            return $this->holidays->lastYear();
        } catch (InvalidHolidayDataException) {
            // いまのデータが壊れているなら比べずに新しいもので直す
            return null;
        }
    }

    private function write(string $path, string $raw): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new HolidayDownloadException("保存先のディレクトリを作れませんでした: {$dir}");
        }

        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $raw) !== strlen($raw)) {
            @unlink($tmp);
            throw new HolidayDownloadException("祝日 CSV を書き込めませんでした: {$tmp}");
        }

        if (! rename($tmp, $path)) {
            @unlink($tmp);
            throw new HolidayDownloadException("祝日 CSV を保存できませんでした: {$path}");
        }
    }
}
