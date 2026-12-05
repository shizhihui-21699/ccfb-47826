<?php

declare(strict_types=1);

namespace PerfumeAssistant\Engine;

use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Model\IngredientLibrary;
use PerfumeAssistant\Nlp\CommentParserInterface;
use PerfumeAssistant\Nlp\ParsedComment;
use PerfumeAssistant\Solver\FormulaOptimizer;
use PerfumeAssistant\Solver\OptimizationOutcome;

/**
 * 多轮调香迭代会话。
 *
 * 核心不变量 —— "上一轮已经满意的方面不能被改坏":
 *   每轮评语只提及少数香调; 未被提及且上轮已在目标容差内的香调进入锁定集,
 *   锁定香调的目标画像 = 上轮实际画像, 优化器 P1 对锁定维度零偏差求解,
 *   数学上保证新版本在这些维度上不漂移。
 *
 * 留香底线同样单调不降: 一旦某轮接受了更高的留香指数, 后续轮次只许保持或更高。
 */
final class IterationSession
{
    /** 香调实际值与目标值的占比偏差小于该值即视为"满意" */
    private const SATISFY_TOLERANCE = 0.02;

    private Formula $current;
    private int $round = 0;

    /** @var RoundRecord[] */
    private array $history = [];

    /** @var string[] 累计满意(锁定)的香调 */
    private array $satisfiedFamilies = [];

    private float $tenacityFloor;

    public function __construct(
        private readonly IngredientLibrary $library,
        private readonly CommentParserInterface $parser,
        private readonly FormulaOptimizer $optimizer,
        private readonly string $category,
        Formula $initialFormula,
    ) {
        $this->current = $initialFormula;
        $this->tenacityFloor = $initialFormula->tenacityIndex($this->library);
    }

    public function currentFormula(): Formula
    {
        return $this->current;
    }

    public function roundNumber(): int
    {
        return $this->round;
    }

    public function tenacityFloor(): float
    {
        return $this->tenacityFloor;
    }

    /**
     * @return string[]
     */
    public function satisfiedFamilies(): array
    {
        return $this->satisfiedFamilies;
    }

    /**
     * 处理一轮评香师评语。
     */
    public function submitComment(string $comment): RoundRecord
    {
        $this->round++;
        $parsed = $this->parser->parse($comment);

        // 本轮被点名的香调 -> 从锁定集临时释放; 其余满意香调继续锁定
        $mentioned = array_map(
            static fn($i) => $i->target,
            $parsed->byType('family'),
        );
        $lockedThisRound = array_values(array_diff($this->satisfiedFamilies, $mentioned));

        $reference = $this->current;
        $outcome = $this->optimizer->optimize(
            reference: $reference,
            parsed: $parsed,
            category: $this->category,
            lockedFamilies: $lockedThisRound,
            tenacityFloor: $this->tenacityFloor,
        );

        if (!$outcome->feasible || $outcome->formula === null) {
            $record = new RoundRecord(
                round: $this->round,
                comment: $comment,
                parsed: $parsed,
                outcome: $outcome,
                formulaBefore: $reference,
                formulaAfter: null,
                lockedFamilies: $lockedThisRound,
            );
            $this->history[] = $record;
            return $record;
        }

        $newFormula = $outcome->formula;
        $newFormula->version = 'V' . $this->round;

        // 更新锁定集: 实际画像与本轮目标的偏差在容差内 -> 该香调满意, 进入锁定集
        $this->refreshSatisfiedFamilies($newFormula, $outcome->targetProfile);

        // 留香底线单调不降
        $achievedTenacity = $newFormula->tenacityIndex($this->library);
        if ($achievedTenacity > $this->tenacityFloor) {
            $this->tenacityFloor = $achievedTenacity;
        }

        $this->current = $newFormula;

        $record = new RoundRecord(
            round: $this->round,
            comment: $comment,
            parsed: $parsed,
            outcome: $outcome,
            formulaBefore: $reference,
            formulaAfter: $newFormula,
            lockedFamilies: $lockedThisRound,
        );
        $this->history[] = $record;
        return $record;
    }

    /**
     * 满意集规则:
     *   - 本轮有目标的香调(被评语提及或质感联动), 实际值达标即加入满意集
     *   - 已在满意集但本轮被点名的香调, 若未达标则移出(下一轮继续修)
     *   - 其余满意香调原样保留(它们的目标=上轮实际值, P1 零偏差保证不漂移)
     *
     * @param array<string, float> $targetProfile
     */
    private function refreshSatisfiedFamilies(Formula $formula, array $targetProfile): void
    {
        $achieved = $formula->noteProfile($this->library->families(), $this->library);
        $next = [];
        foreach ($this->satisfiedFamilies as $family) {
            $next[$family] = true;
        }
        foreach ($targetProfile as $family => $target) {
            if (abs(($achieved[$family] ?? 0.0) - $target) <= self::SATISFY_TOLERANCE) {
                $next[$family] = true;
            } else {
                unset($next[$family]);
            }
        }
        $this->satisfiedFamilies = array_keys($next);
    }

    /**
     * @return RoundRecord[]
     */
    public function history(): array
    {
        return $this->history;
    }
}
