<?php
declare(strict_types=1);

namespace Perfume\Comment;

/**
 * 一次评语解析的结构化结果。
 *
 * directives 形状：
 *   ['metric' => FeatureModel 指标键, 'delta' => float, 'weight' => float,
 *    'evidence' => 命中的原文片段, 'note' => 人类可读调整方向]
 * praise 形状：
 *   ['aspect' => string, 'label' => string, 'metrics' => string[], 'evidence' => string]
 */
final class Interpretation
{
    /**
     * @param array<int,array> $directives
     * @param array<int,string> $evidence
     * @param array<int,array> $praise
     * @param array<int,string> $warnings
     */
    public function __construct(
        public readonly string $engine,
        public readonly string $raw,
        public readonly array $directives,
        public readonly array $evidence,
        public readonly array $praise = [],
        public readonly array $warnings = [],
    ) {}

    public function toArray(): array
    {
        return [
            'engine' => $this->engine,
            'raw' => $this->raw,
            'directives' => $this->directives,
            'evidence' => $this->evidence,
            'praise' => $this->praise,
            'warnings' => $this->warnings,
        ];
    }
}
