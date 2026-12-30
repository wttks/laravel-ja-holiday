<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Review;

/**
 * 確認役の判断
 */
final class ReviewResult
{
    /**
     * 根拠（URL など）。文字列以外が渡されても文字列にそろえる（メールが送れなくなるのを防ぐ）
     *
     * @var list<string>
     */
    public readonly array $evidence;

    /**
     * @param  array<mixed>  $evidence  根拠（URL など）
     */
    public function __construct(
        public readonly bool $approved,
        public readonly string $reason,
        public readonly string $reviewer,
        array $evidence = [],
        public readonly bool $fallback = false,
    ) {
        $this->evidence = array_values(array_map(
            static fn (mixed $item): string => is_scalar($item) || $item instanceof \Stringable ? (string) $item : (string) json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $evidence,
        ));
    }

    /**
     * @param  array<mixed>  $evidence
     */
    public static function approve(string $reason, string $reviewer, array $evidence = []): self
    {
        return new self(true, $reason, $reviewer, $evidence);
    }

    /**
     * @param  array<mixed>  $evidence
     */
    public static function reject(string $reason, string $reviewer, array $evidence = []): self
    {
        return new self(false, $reason, $reviewer, $evidence);
    }

    /**
     * 本来の確認役が使えず、機械の判定に戻したことを印として付ける
     */
    public function asFallback(string $why): self
    {
        return new self($this->approved, $this->reason.'（'.$why.'）', $this->reviewer, $this->evidence, true);
    }
}
