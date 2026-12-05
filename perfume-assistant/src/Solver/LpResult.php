<?php

declare(strict_types=1);

namespace PerfumeAssistant\Solver;

/**
 * LP 求解结果。
 */
final class LpResult
{
    /**
     * @param float[] $x
     */
    public function __construct(
        public readonly bool $feasible,
        public readonly string $status,
        public readonly array $x,
        public readonly float $objective,
    ) {
    }
}
