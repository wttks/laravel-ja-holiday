<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Review;

/**
 * 確認役の判断
 */
final class ReviewResult
{
    /**
     * @param  list<string>  $evidence  根拠（URL など）
     */
    public function __construct(
        public readonly bool $approved,
        public readonly string $reason,
        public readonly string $reviewer,
        public readonly array $evidence = [],
        public readonly bool $fallback = false,
    ) {}

    /**
     * @param  list<string>  $evidence
     */
    public static function approve(string $reason, string $reviewer, array $evidence = []): self
    {
        return new self(true, $reason, $reviewer, $evidence);
    }

    /**
     * @param  list<string>  $evidence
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
