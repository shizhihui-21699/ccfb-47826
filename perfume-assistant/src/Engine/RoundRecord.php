<?php

declare(strict_types=1);

namespace PerfumeAssistant\Engine;

use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Nlp\ParsedComment;
use PerfumeAssistant\Solver\OptimizationOutcome;

/**
 * 一轮迭代的留痕记录。
 */
final class RoundRecord
{
    public function __construct(
        public readonly int $round,
        public readonly string $comment,
        public readonly ParsedComment $parsed,
        public readonly OptimizationOutcome $outcome,
        public readonly Formula $formulaBefore,
        public readonly ?Formula $formulaAfter,
        /** @var string[] */
        public readonly array $lockedFamilies,
    ) {
    }
}
