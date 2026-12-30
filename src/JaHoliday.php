<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * 日本の祝日の判定・一覧。
 *
 * データは ja-holiday:update で取得した CSV（storage）を使い、無ければ同梱の CSV を使う。
 * 祝日データの範囲外の年は「祝日ではない」と返すので、その年を扱ってよいかは isCovered() で確かめること
 * （例: 翌年分がまだ公開されていない年末に、翌年の元日を平日扱いしない）。
 */
class JaHoliday
{
    /** @var array<string, string>|null 'Y-m-d' => 祝日名 */
    private ?array $holidays = null;

    /** 読み込んだファイルとその更新時刻（別プロセスで更新されたら読み直す） */
    private ?string $loadedKey = null;

    public function __construct(
        private readonly HolidayCsvParser $parser,
        private readonly string $storagePath,
        private readonly string $bundledPath,
    ) {}

    /**
     * 祝日（振替休日・国民の休日を含む）なら true
     */
    public function isHoliday(DateTimeInterface|string $date): bool
    {
        return isset($this->all()[$this->toDateString($date)]);
    }

    /**
     * 祝日名。祝日でなければ null
     */
    public function name(DateTimeInterface|string $date): ?string
    {
        return $this->all()[$this->toDateString($date)] ?? null;
    }

    /**
     * その月の祝日（日付順）
     *
     * @return array<string, string> 'Y-m-d' => 祝日名
     */
    public function forMonth(int $year, int $month): array
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException("月は 1〜12 で指定してください（{$month}）。");
        }

        return $this->filterByPrefix(sprintf('%04d-%02d-', $year, $month));
    }

    /**
     * その年の祝日（日付順）
     *
     * @return array<string, string> 'Y-m-d' => 祝日名
     */
    public function forYear(int $year): array
    {
        return $this->filterByPrefix(sprintf('%04d-', $year));
    }

    /**
     * その日の年が祝日データの範囲内なら true
     */
    public function isCovered(DateTimeInterface|string $date): bool
    {
        $year = (int) substr($this->toDateString($date), 0, 4);

        return $year >= $this->firstYear() && $year <= $this->lastYear();
    }

    /**
     * 祝日データの最初の年
     */
    public function firstYear(): int
    {
        return (int) substr((string) array_key_first($this->all()), 0, 4);
    }

    /**
     * 祝日データの最後の年
     */
    public function lastYear(): int
    {
        return (int) substr((string) array_key_last($this->all()), 0, 4);
    }

    /**
     * 全祝日（日付順）
     *
     * @return array<string, string> 'Y-m-d' => 祝日名
     */
    public function all(): array
    {
        $path = $this->sourcePath();
        clearstatcache(true, $path);
        $key = $path.'@'.(string) filemtime($path).'@'.(string) filesize($path);

        if ($this->holidays === null || $this->loadedKey !== $key) {
            $raw = file_get_contents($path);
            // 保存済みの CSV が壊れていたら同梱に逃げず失敗させる（古いデータで黙って判定しない）
            $this->holidays = $this->parser->parse($raw === false ? '' : $raw);
            $this->loadedKey = $key;
        }

        return $this->holidays;
    }

    /**
     * いま使っている CSV のパス（取得済みがあればそれ・無ければ同梱）
     */
    public function sourcePath(): string
    {
        return is_file($this->storagePath) ? $this->storagePath : $this->bundledPath;
    }

    /**
     * 取得した CSV の保存先
     */
    public function storagePath(): string
    {
        return $this->storagePath;
    }

    /**
     * 読み込み済みのデータを捨てる（次の呼び出しで読み直す）
     */
    public function flush(): void
    {
        $this->holidays = null;
        $this->loadedKey = null;
    }

    /**
     * @return array<string, string>
     */
    private function filterByPrefix(string $prefix): array
    {
        return array_filter(
            $this->all(),
            static fn (string $date): bool => str_starts_with($date, $prefix),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function toDateString(DateTimeInterface|string $date): string
    {
        // DateTime は持っている日付のまま使う（タイムゾーン変換で日がずれないように）
        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return CarbonImmutable::parse($date)->format('Y-m-d');
    }
}
