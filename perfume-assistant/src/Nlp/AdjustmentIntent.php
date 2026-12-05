<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * 单条调整意图(从评香师自由评语中抽取的结构化指令)。
 */
final class AdjustmentIntent
{
    public const DIR_INCREASE = 'increase';
    public const DIR_DECREASE = 'decrease';
    public const DIR_MAINTAIN = 'maintain';

    public const MAG_SMALL = 0.35;
    public const MAG_MEDIUM = 0.6;
    public const MAG_STRONG = 0.9;

    /**
     * @param string $type family(香调量感) / quality(质感, 如"干") / global(全局, 如留香/成本)
     * @param string|null $target family 标识或全局指标键(tenacity/cost/label/topShare)
     * @param string $direction increase/decrease/maintain
     * @param float $magnitude 0-1 的强度
     * @param string $phrase 评语中触发该意图的原文片段(可解释性留痕)
     * @param string $rationale 引擎给出的人话解释
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $target,
        public readonly string $direction,
        public readonly float $magnitude,
        public readonly string $phrase,
        public readonly string $rationale,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'target' => $this->target,
            'direction' => $this->direction,
            'magnitude' => $this->magnitude,
            'phrase' => $this->phrase,
            'rationale' => $this->rationale,
        ];
    }
}
