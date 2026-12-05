<?php

declare(strict_types=1);

namespace PerfumeAssistant\Model;

/**
 * 原料。所有数值均为质量百分比口径(占香精 100%)。
 */
final class Ingredient
{
    /**
     * @param array<string, float> $profile 香调画像, 各香调权重(未归一化), 如 ['woody' => 0.9]
     * @param array<string, ?float> $limits 按产品类别的最大用量百分比, null=无限制
     */
    public function __construct(
        public readonly string $id,
        public readonly string $nameZh,
        public readonly string $nameEn,
        public readonly string $family,
        public readonly float $volatility,
        public readonly int $tenacity,
        public readonly float $cost,
        public readonly ?string $allergen,
        public readonly bool $natural,
        public readonly array $limits,
        public readonly array $profile,
    ) {
    }

    public function limitFor(string $category): ?float
    {
        return $this->limits[$category] ?? null;
    }

    /**
     * @return array<string, float>
     */
    public function normalizedProfile(): array
    {
        $sum = array_sum($this->profile);
        if ($sum <= 0.0) {
            return $this->profile;
        }
        $out = [];
        foreach ($this->profile as $k => $v) {
            $out[$k] = $v / $sum;
        }
        return $out;
    }
}
