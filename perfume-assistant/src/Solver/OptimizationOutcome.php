<?php

declare(strict_types=1);

namespace PerfumeAssistant\Solver;

use PerfumeAssistant\Model\Formula;

/**
 * 一轮优化的完整结果(含审计留痕)。
 */
final class OptimizationOutcome
{
    /**
     * @param array<string, float> $targetProfile
     * @param array<string, float> $achievedProfile
     * @param array<string, float> $allergenCaps
     * @param array<string, float> $declarationThresholds
     * @param string[] $targetTrace
     * @param string[] $allergenTrace
     */
    public function __construct(
        public readonly bool $feasible,
        public readonly ?Formula $formula,
        public readonly array $targetProfile,
        public readonly array $achievedProfile,
        public readonly float $minDeviation,
        public readonly array $allergenCaps,
        public readonly array $declarationThresholds,
        public readonly array $targetTrace,
        public readonly array $allergenTrace,
        public readonly float $tenacityFloorUsed,
        public readonly string $failureReason = '',
    ) {
    }

    /**
     * @param string[] $targetTrace
     * @param string[] $allergenTrace
     */
    public static function infeasible(array $targetTrace, array $allergenTrace): self
    {
        return new self(
            feasible: false,
            formula: null,
            targetProfile: [],
            achievedProfile: [],
            minDeviation: 0.0,
            allergenCaps: [],
            declarationThresholds: [],
            targetTrace: $targetTrace,
            allergenTrace: $allergenTrace,
            tenacityFloorUsed: 0.0,
            failureReason: '在当前法规限量与致敏硬顶下无可行配方, 需放宽香调目标或留香要求',
        );
    }
}
