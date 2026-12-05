<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * 一条评语的完整解析结果。
 */
final class ParsedComment
{
    /**
     * @param AdjustmentIntent[] $intents
     */
    public function __construct(
        public readonly string $rawComment,
        public readonly array $intents,
    ) {
    }

    /**
     * @return AdjustmentIntent[]
     */
    public function byType(string $type): array
    {
        return array_values(array_filter($this->intents, static fn(AdjustmentIntent $i) => $i->type === $type));
    }

    public function hasTarget(string $target): bool
    {
        foreach ($this->intents as $intent) {
            if ($intent->target === $target) {
                return true;
            }
        }
        return false;
    }
}
