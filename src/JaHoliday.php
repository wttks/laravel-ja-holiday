<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use DateTimeInterface;
use InvalidArgumentException;
use Throwable;
use Wttks\JaHoliday\Exceptions\HolidayDataUnreadableException;
use Wttks\JaHoliday\Exceptions\HolidayOutOfRangeException;
use Wttks\JaHoliday\Exceptions\InvalidHolidayDataException;

/**
 * 日本の祝日の判定・一覧。
 *
 * データは ja-holiday:update で取得した CSV（storage）と同梱の CSV のうち、最後の年が新しいほうを使う。
 * どちらも読むたびに HolidayDataValidator で検証する（「今日」は日本時間）。保存済みが壊れている・
 * 権限が無くて見えないときは、同梱に逃げず例外にする（古いデータで黙って判定しない）。
 *
 * 祝日データの範囲外の年は isHoliday() が false を返す。営業日の判定など、範囲外で止めたいときは
 * isHolidayOrFail() を使う（範囲の確認と判定を同じデータで1回に行う）。
 */
class JaHoliday
{
    /** @var array{holidays: array<string, string>, path: string}|null */
    private ?array $snapshot = null;

    /** 読み込んだときのファイルの状態（別プロセスで差し替えられたら読み直す） */
    private ?string $loadedKey = null;

    public function __construct(
        private readonly HolidayCsvParser $parser,
        private readonly HolidayDataValidator $validator,
        private readonly string $storagePath,
        private readonly string $bundledPath,
    ) {}

    /**
     * 祝日（振替休日・国民の休日を含む）なら true。データの範囲外の年は false
     */
    public function isHoliday(DateTimeInterface|string $date): bool
    {
        return isset($this->all()[$this->toDateString($date)]);
    }

    /**
     * 祝日なら true。データの範囲外の年なら例外（営業日の判定などで使う）
     *
     * @throws HolidayOutOfRangeException
     */
    public function isHolidayOrFail(DateTimeInterface|string $date): bool
    {
        $day = $this->toDateString($date);
        $holidays = $this->all();

        $year = (int) substr($day, 0, 4);
        if ($year < self::yearOf(array_key_first($holidays)) || $year > self::yearOf(array_key_last($holidays))) {
            throw new HolidayOutOfRangeException(
                "{$day} は祝日データの範囲外です（".self::yearOf(array_key_first($holidays)).'〜'.self::yearOf(array_key_last($holidays)).'年）。'
            );
        }

        return isset($holidays[$day]);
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
     * その日の年が祝日データの範囲内なら true（範囲内の年はどれも揃っていることを検証済み）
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
        return self::yearOf(array_key_first($this->all()));
    }

    /**
     * 祝日データの最後の年
     */
    public function lastYear(): int
    {
        return self::yearOf(array_key_last($this->all()));
    }

    /**
     * 全祝日（日付順）
     *
     * @return array<string, string> 'Y-m-d' => 祝日名
     *
     * @throws InvalidHolidayDataException 保存済み・同梱の CSV が読めない、または検証に通らない
     */
    public function all(): array
    {
        return $this->snapshot()['holidays'];
    }

    /**
     * いま使っている CSV のパス
     */
    public function sourcePath(): string
    {
        return $this->snapshot()['path'];
    }

    /**
     * 取得した CSV の保存先
     */
    public function storagePath(): string
    {
        return $this->storagePath;
    }

    /**
     * 同梱の CSV の祝日（保存済みが壊れているときの比較の基準に使う）
     *
     * @return array<string, string>
     */
    public function bundled(): array
    {
        return $this->load($this->bundledPath);
    }

    /**
     * 読み込み済みのデータを捨てる（次の呼び出しで読み直す）
     */
    public function flush(): void
    {
        $this->snapshot = null;
        $this->loadedKey = null;
    }

    /**
     * @return array{holidays: array<string, string>, path: string}
     */
    private function snapshot(): array
    {
        $storageKey = $this->fileKey($this->storagePath);
        if ($storageKey === 'none') {
            // 「無い」の読み込み結果を使い回す前に、権限で見えなくなっていないかを毎回確かめる（常駐プロセス向け）
            $this->storageExists();
        }
        $key = $storageKey.'|'.$this->fileKey($this->bundledPath);

        if ($this->snapshot === null || $this->loadedKey !== $key) {
            $bundled = $this->load($this->bundledPath);
            $snapshot = ['holidays' => $bundled, 'path' => $this->bundledPath];

            if ($this->storageExists()) {
                $stored = $this->load($this->storagePath);
                // 保存済みが同梱より古い（取得が止まったままパッケージを更新した）なら同梱を使う
                if (self::yearOf(array_key_last($stored)) >= self::yearOf(array_key_last($bundled))) {
                    $snapshot = ['holidays' => $stored, 'path' => $this->storagePath];
                }
            }

            $this->snapshot = $snapshot;
            $this->loadedKey = $key;
        }

        return $this->snapshot;
    }

    /**
     * @return array<string, string>
     *
     * @throws InvalidHolidayDataException
     */
    private function load(string $path): array
    {
        try {
            $raw = file_get_contents($path);
        } catch (Throwable $e) {
            throw new HolidayDataUnreadableException("祝日 CSV を読めませんでした: {$path}", 0, $e);
        }

        if ($raw === false) {
            throw new HolidayDataUnreadableException("祝日 CSV を読めませんでした: {$path}");
        }

        // 「最後の年が先すぎないか」は取得時だけ見る（ここで見ると、時間を戻したテストで全部例外になる）
        $holidays = $this->parser->parse($raw);
        $this->validator->validate($holidays);

        return $holidays;
    }

    /**
     * 保存済みがあるか。「無い」と「あるが使えない（権限・フォルダ・リンク先が見えない）」を区別し、
     * 使えないときは例外にする（黙って同梱に戻ると、保存済みで取り込んだ変更が判定に効かなくなる）
     *
     * @throws HolidayDataUnreadableException
     */
    private function storageExists(): bool
    {
        clearstatcache(true, $this->storagePath);
        if (is_file($this->storagePath)) {
            return true;
        }

        // 何かがある（フォルダ・リンク先が見えないリンク）のにファイルとして使えない
        if (file_exists($this->storagePath) || is_link($this->storagePath)) {
            throw new HolidayDataUnreadableException("祝日 CSV の保存先がファイルとして読めません: {$this->storagePath}");
        }

        // 一番近い「ある」ディレクトリまでさかのぼり、中を見られるか確かめる。
        // 途中にリンク切れ・ファイルがあれば、保存先が一時的に見えないだけかもしれないので同梱に逃げない
        $dir = dirname($this->storagePath);
        while (! is_dir($dir) && dirname($dir) !== $dir) {
            if (is_link($dir) || file_exists($dir)) {
                throw new HolidayDataUnreadableException("祝日 CSV の保存先のフォルダが見えません（リンク切れ等）: {$dir}");
            }
            $dir = dirname($dir);
        }
        if (! is_executable($dir)) {
            throw new HolidayDataUnreadableException("祝日 CSV の保存先を確かめられません（権限がありません）: {$dir}");
        }

        return false;
    }

    /**
     * ファイルの状態。rename で差し替えると inode が変わる。
     * 直近数秒に変わったファイルは中身のハッシュも足す（同じ秒の上書きや inode の使い回しでも気付ける）
     */
    private function fileKey(string $path): string
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false) {
            return 'none';
        }

        $key = implode(':', [$stat['ino'], $stat['mtime'], $stat['ctime'], $stat['size']]);
        if (max($stat['mtime'], $stat['ctime']) >= time() - 2) {
            $key .= ':'.(string) @md5_file($path);
        }

        return $key;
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

    private static function yearOf(int|string|null $date): int
    {
        return (int) substr((string) $date, 0, 4);
    }

    /**
     * 'Y-m-d' または 'Y/m/d'（月日は1〜2桁）だけ受け付ける。存在しない日・空文字・それ以外の形は例外
     * （Carbon に任せると 2027-02-30 が 3/2、空文字が今日になり、別の日を黙って判定してしまう）
     */
    private function toDateString(DateTimeInterface|string $date): string
    {
        // DateTime は持っている日付のまま使う（タイムゾーン変換で日がずれないように）
        if ($date instanceof DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        if (! preg_match('#\A(\d{4})([-/])(\d{1,2})\2(\d{1,2})\z#', $date, $m)
            || ! checkdate((int) $m[3], (int) $m[4], (int) $m[1])) {
            throw new InvalidArgumentException("日付は Y-m-d 形式の存在する日で指定してください（{$date}）。");
        }

        return sprintf('%04d-%02d-%02d', (int) $m[1], (int) $m[3], (int) $m[4]);
    }
}
