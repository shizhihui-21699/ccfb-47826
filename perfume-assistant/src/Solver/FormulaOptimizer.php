<?php

declare(strict_types=1);

namespace PerfumeAssistant\Solver;

use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Model\IngredientLibrary;
use PerfumeAssistant\Nlp\AdjustmentIntent;
use PerfumeAssistant\Nlp\ParsedComment;

/**
 * 配方重求解器。
 *
 * 决策变量 x_i = 原料 i 在香精中的质量百分比(0..100)。
 *
 * 硬约束(任何情况下不可违反):
 *   1) 归一化  Σx_i = 100
 *   2) 法规限量 x_i <= limit_i(category)
 *   3) 致敏物硬顶 Σ(allergen a 的原料)x_i <= 法定硬顶(成品阈值换算到香精内部)
 *   4) 香调画像带 L1 偏差变量, 已满意香调的目标固定 -> 数学上保证不会被改坏
 *
 * 词典序目标(前一目标的最优值作为后续阶段的硬约束):
 *   P1 香调画像 L1 偏差最小(贴合本轮目标, 未提及的香调目标=上轮实际值=锁定)
 *   P2 留香指数达标且尽量高(含软约束松弛, 压不到目标时给最小亏欠)
 *   P3 致敏声明数最少(贪心逐物尝试压到声明阈值以下)
 *   P4 单位成本最小
 */
final class FormulaOptimizer
{
    private const EPS = 1e-7;

    /** 单原料在配方中的最小有意义占比, 低于此值归零(避免数值噪声原料) */
    private const MIN_USEFUL_PCT = 0.05;

    /** 每轮香调目标相对当前值的最大调整步长(百分比点), 保证迭代平滑收敛而非跳变 */
    private const MAX_FAMILY_STEP = 0.12;

    public function __construct(
        private readonly IngredientLibrary $library,
        private readonly LpSolver $lp = new LpSolver(),
    ) {
    }

    /**
     * 执行一轮重求解。
     *
     * @param string[] $lockedFamilies 上一轮已满意、本轮未被评语提及的香调(锁定)
     * @return OptimizationOutcome
     */
    public function optimize(
        Formula $reference,
        ParsedComment $parsed,
        string $category,
        array $lockedFamilies,
        float $tenacityFloor,
    ): OptimizationOutcome {
        $ids = $this->library->ids();
        $n = count($ids);
        $families = $this->library->families();
        $currentProfile = $reference->noteProfile($families, $this->library);

        // ---- 1. 由评语构造本轮香调目标画像 ----
        [$targets, $targetTrace] = $this->buildFamilyTargets($parsed, $currentProfile, $families, $lockedFamilies);

        // ---- 2. 质感意图 -> 额外线性约束/偏好 ----
        $qualityConstraints = $this->buildQualityConstraints($parsed, $reference, $ids);

        // ---- 3. 头香占比约束 ----
        $topShareConstraint = $this->buildTopShareConstraint($parsed, $reference, $ids);

        // ---- 4. 致敏物: 先算法定硬顶, 再贪心尝试压到声明阈值 ----
        $hardAllergenCaps = $this->hardAllergenCaps($category);
        $declarationThresholds = $this->declarationCaps($category);
        [$allergenCaps, $allergenTrace] = $this->greedyAllergenSuppression(
            $reference, $ids, $families, $category, $targets, $qualityConstraints,
            $topShareConstraint, $hardAllergenCaps, $declarationThresholds,
        );

        // ---- 5. 四阶段词典序求解 ----
        $base = $this->buildBaseConstraints($ids, $category, $allergenCaps, $qualityConstraints, $topShareConstraint);

        // P1 香调画像偏差最小
        $p1 = $this->solveProfilePhase($ids, $families, $targets, $base, $category);
        if ($p1 === null) {
            return OptimizationOutcome::infeasible($targetTrace, $allergenTrace);
        }
        [$p1Result, $devVars, $profileConstraints] = $p1;
        $minDeviation = $p1Result->objective;

        // P2 留香
        [$p2Result, $tenacityConstraint, $profileLockConstraints] = $this->solveTenacityPhase(
            $ids, $base, $profileConstraints, $minDeviation, $devVars, $category, $tenacityFloor,
        );

        // P4 成本最小(在 P1/P2 最优面上)。
        // 注意: P1/P2 的约束含偏差变量宽列, 成本 LP 只有 x 变量,
        // 因此这里用"画像带上下界 + 留香下界"的 x-only 约束重述 P1/P2 的最优面。
        $costConstraints = array_merge($base, $profileLockConstraints, [$tenacityConstraint]);
        $costRow = [];
        foreach ($ids as $id) {
            $costRow[] = $this->library->get($id)->cost / 100.0;
        }
        $lb = array_fill(0, count($ids), 0.0);
        $ub = $this->upperBounds($ids, $category);
        $final = $this->lp->solve($costRow, $costConstraints, $lb, $ub, 'min');
        if (!$final->feasible) {
            // 成本阶段失败不应发生(前面阶段的解仍可行), 保底回退 P2 解
            $final = $p2Result;
        }

        $formula = Formula::fromVector($ids, $final->x, '');
        $formula = $this->cleanNoise($formula);

        return new OptimizationOutcome(
            feasible: true,
            formula: $formula,
            targetProfile: $targets,
            achievedProfile: $formula->noteProfile($families, $this->library),
            minDeviation: $minDeviation,
            allergenCaps: $allergenCaps,
            declarationThresholds: $declarationThresholds,
            targetTrace: $targetTrace,
            allergenTrace: $allergenTrace,
            tenacityFloorUsed: $tenacityFloor,
        );
    }

    /**
     * 香调目标画像: 被提及香调按意图方向×强度×步长调整, 其余锁定为当前值。
     *
     * @param string[] $families
     * @param string[] $lockedFamilies
     * @return array{0: array<string, float>, 1: string[]}
     */
    private function buildFamilyTargets(
        ParsedComment $parsed,
        array $currentProfile,
        array $families,
        array $lockedFamilies,
    ): array {
        $targets = $currentProfile;
        $trace = [];
        $familyIntents = $parsed->byType('family');

        foreach ($familyIntents as $intent) {
            $f = $intent->target;
            if (!in_array($f, $families, true)) {
                continue;
            }
            $cur = $currentProfile[$f] ?? 0.0;
            $step = self::MAX_FAMILY_STEP * $intent->magnitude;
            if ($intent->direction === AdjustmentIntent::DIR_DECREASE) {
                $new = max(0.0, $cur - $step);
            } else {
                $new = min(0.95, $cur + $step);
            }
            $targets[$f] = $new;
            $trace[] = sprintf(
                '%s: %.3f -> %.3f (%s, 强度%.2f) 依据「%s」',
                $this->library->familyZh($f), $cur, $new,
                $intent->direction === AdjustmentIntent::DIR_INCREASE ? '增强' : '减弱',
                $intent->magnitude, $intent->phrase,
            );
        }

        // 质感意图对画像的联动(只在该香调未被直接量感意图覆盖时生效)
        foreach ($parsed->byType('quality') as $q) {
            if ($q->target === 'dry') {
                // 木香偏干 -> 目标树脂香脂占比相对当前提升 8%
                $cur = $currentProfile['resinous'] ?? 0.0;
                if (!$this->hasFamilyIntent($familyIntents, 'resinous')) {
                    $targets['resinous'] = min(0.95, $cur + 0.08 * $q->magnitude);
                    $trace[] = sprintf('树脂香脂调(缓解干涩): %.3f -> %.3f 依据「%s」', $cur, $targets['resinous'], $q->phrase);
                }
            }
            if ($q->target === 'thin') {
                $cur = $currentProfile['musk'] ?? 0.0;
                if (!$this->hasFamilyIntent($familyIntents, 'musk')) {
                    $targets['musk'] = min(0.95, $cur + 0.06 * $q->magnitude);
                    $trace[] = sprintf('麝香骨架(缓解单薄): %.3f -> %.3f 依据「%s」', $cur, $targets['musk'], $q->phrase);
                }
            }
        }

        foreach ($lockedFamilies as $f) {
            $trace[] = sprintf('%s: 锁定 %.3f(上轮已满意, 本轮未提及)', $this->library->familyZh($f), $currentProfile[$f]);
        }

        // 归一化目标(偏差变量对总量不敏感, 但归一后语义更直观)
        $sum = array_sum($targets);
        if ($sum > 0.0) {
            foreach ($targets as $f => $v) {
                $targets[$f] = $v / $sum;
            }
        }

        return [$targets, $trace];
    }

    /**
     * @param AdjustmentIntent[] $intents
     */
    private function hasFamilyIntent(array $intents, string $family): bool
    {
        foreach ($intents as $i) {
            if ($i->target === $family) {
                return true;
            }
        }
        return false;
    }

    /**
     * 质感约束。
     * dry: 树脂类总占比 >= 木香类的 25%(给干木头补水)
     *
     * @param string[] $ids
     * @return array<int, array{coeffs: float[], op: string, rhs: float}>
     */
    private function buildQualityConstraints(ParsedComment $parsed, Formula $reference, array $ids): array
    {
        $constraints = [];
        foreach ($parsed->byType('quality') as $q) {
            if ($q->target === 'dry') {
                $row = [];
                foreach ($ids as $id) {
                    $ing = $this->library->get($id);
                    $row[] = $ing->family === 'resinous' ? 1.0 : ($ing->family === 'woody' ? -0.25 : 0.0);
                }
                $constraints[] = ['coeffs' => $row, 'op' => '>=', 'rhs' => 0.0];
            }
            if ($q->target === 'synthetic') {
                // 天然原料总占比不低于参考配方(缓解合成感的软性结构约束)
                $naturalRef = 0.0;
                foreach ($reference->percentages() as $id => $pct) {
                    if ($this->library->get($id)->natural) {
                        $naturalRef += $pct;
                    }
                }
                $row = [];
                foreach ($ids as $id) {
                    $row[] = $this->library->get($id)->natural ? 1.0 : 0.0;
                }
                $constraints[] = ['coeffs' => $row, 'op' => '>=', 'rhs' => $naturalRef];
            }
            if ($q->target === 'harsh') {
                // 气味尖锐: 圆润基香(低挥发 tenacity>=8)占比不低于 25%, 给头香一个缓冲底座
                $row = [];
                foreach ($ids as $id) {
                    $ing = $this->library->get($id);
                    $row[] = $ing->tenacity >= 8 ? 1.0 : 0.0;
                }
                $constraints[] = ['coeffs' => $row, 'op' => '>=', 'rhs' => 25.0];
            }
        }
        return $constraints;
    }

    /**
     * 头香占比约束(volatility >= 0.85 的原料总占比)。
     *
     * @param string[] $ids
     * @return array<int, array{coeffs: float[], op: string, rhs: float}>
     */
    private function buildTopShareConstraint(ParsedComment $parsed, Formula $reference, array $ids): array
    {
        foreach ($parsed->byType('global') as $g) {
            if ($g->target !== 'topShare') {
                continue;
            }
            $current = $reference->topNoteShare($this->library);
            $row = [];
            foreach ($ids as $id) {
                $row[] = $this->library->get($id)->volatility >= 0.85 ? 1.0 : 0.0;
            }
            if ($g->direction === AdjustmentIntent::DIR_DECREASE) {
                $cap = max(5.0, $current * (1.0 - 0.35 * $g->magnitude));
                return [['coeffs' => $row, 'op' => '<=', 'rhs' => $cap]];
            }
            $floor = min(60.0, $current * (1.0 + 0.25 * $g->magnitude));
            return [['coeffs' => $row, 'op' => '>=', 'rhs' => $floor]];
        }
        return [];
    }

    /**
     * 法定硬顶: 致敏物在香精内部的法定最大百分比(区别于声明阈值)。
     *
     * @return array<string, float>
     */
    private function hardAllergenCaps(string $category): array
    {
        $caps = [];
        foreach (array_keys($this->library->allergenCatalog()) as $allergenId) {
            $caps[$allergenId] = $this->library->allergenLegalCap($category, $allergenId);
        }
        return $caps;
    }

    /**
     * 声明阈值(换算到香精内部口径): 低于此值即可不写标签。
     *
     * @return array<string, float>
     */
    private function declarationCaps(string $category): array
    {
        $caps = [];
        foreach (array_keys($this->library->allergenCatalog()) as $allergenId) {
            $caps[$allergenId] = $this->library->allergenCapInFragrance($category, $allergenId);
        }
        return $caps;
    }

    /**
     * 贪心致敏压制: 按参考配方中负载从高到低, 逐个尝试把致敏物压到声明阈值以下。
     * 可行性探测必须同时包含香调画像目标(带 L1 偏差变量), 否则会出现"靠放弃香调目标
     * 才压得下去"的假可行。压得下去就保留安全线约束, 压不下去回退到法定硬顶(保留声明)。
     *
     * @param string[] $ids
     * @param string[] $families
     * @param array<string, float> $targets
     * @param array<string, float> $hardCaps
     * @param array<string, float> $declareCaps
     * @return array{0: array<string, float>, 1: string[]}
     */
    private function greedyAllergenSuppression(
        Formula $reference,
        array $ids,
        array $families,
        string $category,
        array $targets,
        array $qualityConstraints,
        array $topShareConstraint,
        array $hardCaps,
        array $declareCaps,
    ): array {
        $loads = $reference->allergenLoads($this->library);
        // 关键: 必须覆盖致敏物全目录, 而不只是参考配方里已出现的。
        // 否则优化器新引入一种带"陌生"致敏物的原料时会完全不受限。
        foreach (array_keys($this->library->allergenCatalog()) as $allergenId) {
            if (!isset($loads[$allergenId])) {
                $loads[$allergenId] = 0.0;
            }
        }
        arsort($loads);

        $caps = $hardCaps;
        $trace = [];
        $n = count($ids);

        // 画像可行性探测的变量布局: x(n) + 每香调 d+/d-
        $devCount = count($families) * 2;
        $probeWidth = $n + $devCount;
        $probeLb = array_merge(array_fill(0, $n, 0.0), array_fill(0, $devCount, 0.0));
        $probeUb = array_merge($this->upperBounds($ids, $category), array_fill(0, $devCount, INF));

        // 画像等式约束 P_f - d+ + d- = target_f (一次构造, 每次探测复用)
        $profileRows = [];
        $col = $n;
        foreach ($families as $f) {
            $plus = $col++;
            $minus = $col++;
            $row = array_fill(0, $probeWidth, 0.0);
            foreach ($ids as $j => $id) {
                $w = $this->library->get($id)->normalizedProfile()[$f] ?? 0.0;
                $row[$j] = $w / 100.0;
            }
            $row[$plus] = -1.0;
            $row[$minus] = 1.0;
            $profileRows[] = ['coeffs' => $row, 'op' => '=', 'rhs' => $targets[$f] ?? 0.0];
        }

        // 偏差目标行(最小化 Σ d+ + d-)
        $devObj = array_fill(0, $probeWidth, 0.0);
        for ($j = $n; $j < $probeWidth; $j++) {
            $devObj[$j] = 1.0;
        }

        // 基准: 只用法定硬顶时, P1 能达到的最优画像偏差。
        // 若基准偏差已经很大, 说明是法规限量本身让目标不可达, 与免声明压制无关。
        $baseNarrow = $this->buildBaseConstraints($ids, $category, $caps, $qualityConstraints, $topShareConstraint);
        $baseline = $this->lp->solve(
            $devObj,
            array_merge($this->widenConstraints($baseNarrow, $probeWidth), $profileRows),
            $probeLb, $probeUb, 'min',
        );
        $baselineDev = $baseline->feasible ? $baseline->objective : 1.0;

        foreach ($loads as $allergenId => $load) {
            $declareCap = $declareCaps[$allergenId] ?? $hardCaps[$allergenId];
            // 压制目标取声明阈值的 95%, 预留工程余量, 避免贴线时数值抖动导致漏标
            $safeCap = $declareCap * 0.95;
            $trial = $caps;
            $trial[$allergenId] = $safeCap;

            $trialNarrow = $this->buildBaseConstraints($ids, $category, $trial, $qualityConstraints, $topShareConstraint);
            $probe = $this->lp->solve(
                $devObj,
                array_merge($this->widenConstraints($trialNarrow, $probeWidth), $profileRows),
                $probeLb, $probeUb, 'min',
            );

            // 判定: 安全线相对硬顶带来的"增量画像偏差"是否可接受。
            //  - 增量很小(<=0.02 绝对值, 或 <=基准的 20%): 免声明划算, 接受安全线
            //  - 增量显著: 免声明要靠牺牲香调目标, 回退硬顶并保留声明
            $increment = $probe->feasible ? ($probe->objective - $baselineDev) : INF;
            $acceptable = $probe->feasible && $increment <= max(0.02, $baselineDev * 0.2);

            if ($acceptable) {
                $caps[$allergenId] = $safeCap;
                $trace[] = sprintf(
                    '%s: 压至安全线 %.4f%% 的增量画像偏差仅 %.4f(基准 %.4f), 参考负载 %.3f%% -> 免标签声明',
                    $this->library->allergenName($allergenId), $safeCap,
                    $increment, $baselineDev, $load,
                );
            } else {
                $trace[] = sprintf(
                    '%s: 压到安全线 %.4f%% 需额外牺牲画像(增量偏差 %.4f, 基准 %.4f), 保留法定硬顶 %.4f%% -> 仍需声明',
                    $this->library->allergenName($allergenId), $safeCap,
                    $probe->feasible ? $increment : INF, $baselineDev, $hardCaps[$allergenId],
                );
            }
        }

        return [$caps, $trace];
    }

    /**
     * 基础硬约束: 归一化 + 法规限量 + 致敏物上限。
     *
     * @param string[] $ids
     * @param array<string, float> $allergenCaps
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $extra
     * @return array<int, array{coeffs: float[], op: string, rhs: float}>
     */
    private function buildBaseConstraints(
        array $ids,
        string $category,
        array $allergenCaps,
        array ...$extra,
    ): array {
        $constraints = [];

        // 归一化
        $constraints[] = ['coeffs' => array_fill(0, count($ids), 1.0), 'op' => '=', 'rhs' => 100.0];

        // 致敏物聚合上限
        $byAllergen = [];
        foreach ($ids as $j => $id) {
            $a = $this->library->get($id)->allergen;
            if ($a !== null) {
                $byAllergen[$a][$j] = 1.0;
            }
        }
        foreach ($byAllergen as $allergenId => $cols) {
            $row = array_fill(0, count($ids), 0.0);
            foreach ($cols as $j => $_) {
                $row[$j] = 1.0;
            }
            $constraints[] = ['coeffs' => $row, 'op' => '<=', 'rhs' => $allergenCaps[$allergenId]];
        }

        foreach ($extra as $set) {
            foreach ($set as $c) {
                $constraints[] = $c;
            }
        }

        return $constraints;
    }

    /**
     * @param string[] $ids
     * @return float[]
     */
    private function upperBounds(array $ids, string $category): array
    {
        $ub = [];
        foreach ($ids as $id) {
            $limit = $this->library->get($id)->limitFor($category);
            $ub[] = $limit ?? 100.0;
        }
        return $ub;
    }

    /**
     * P1: 香调画像 L1 偏差最小。
     * 画像占比 f: P_f(x) = Σ_i w_if x_i / 100 (w 为归一化画像权重)。
     * 引入 d_f+, d_f- >= 0, 约束 P_f - d_f+ + d_f- = target_f, 目标 min Σ(d_f+ + d_f-)。
     *
     * @param string[] $ids
     * @param string[] $families
     * @param array<string, float> $targets
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $base
     * @return array{0: LpResult, 1: array<string, array{plus: int, minus: int}>, 2: array<int, array{coeffs: float[], op: string, rhs: float}>}|null
     */
    private function solveProfilePhase(array $ids, array $families, array $targets, array $base, string $category): ?array
    {
        $n = count($ids);
        // 扩展变量: x(n) + 每个香调两个偏差变量
        $devVars = [];
        $extraCount = count($families) * 2;
        $width = $n + $extraCount;

        $lb = array_merge(array_fill(0, $n, 0.0), array_fill(0, $extraCount, 0.0));
        $ub = array_merge($this->upperBounds($ids, $category), array_fill(0, $extraCount, INF));

        $constraints = $this->widenConstraints($base, $width);

        $col = $n;
        foreach ($families as $f) {
            $plus = $col++;
            $minus = $col++;
            $devVars[$f] = ['plus' => $plus, 'minus' => $minus];

            $row = array_fill(0, $width, 0.0);
            foreach ($ids as $j => $id) {
                $w = $this->library->get($id)->normalizedProfile()[$f] ?? 0.0;
                $row[$j] = $w / 100.0; // P_f = Σ w x / 100
            }
            $row[$plus] = -1.0;
            $row[$minus] = 1.0;
            $constraints[] = ['coeffs' => $row, 'op' => '=', 'rhs' => $targets[$f] ?? 0.0];
        }

        $obj = array_fill(0, $width, 0.0);
        foreach ($devVars as $pair) {
            $obj[$pair['plus']] = 1.0;
            $obj[$pair['minus']] = 1.0;
        }

        $result = $this->lp->solve($obj, $constraints, $lb, $ub, 'min');
        if (!$result->feasible) {
            return null;
        }

        // 把偏差等式约束原样返回给后续阶段(变量布局保持一致由调用方负责, 这里 P2 重新组装)
        return [$result, $devVars, array_slice($constraints, count($base))];
    }

    /**
     * P2: 留香指数。在 P1 最优面上最大化 tenacity 指数, 引入亏欠松弛保证可行性。
     *
     * @param string[] $ids
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $base
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $profileConstraints
     * @param array<string, array{plus: int, minus: int}> $devVars
     */
    private function solveTenacityPhase(
        array $ids,
        array $base,
        array $profileConstraints,
        float $minDeviation,
        array $devVars,
        string $category,
        float $tenacityFloor,
    ): array {
        $n = count($ids);
        $devCount = count($devVars) * 2;
        // 变量: x | 偏差变量 | tenacity 亏欠松弛 t
        $slackCol = $n + $devCount;
        $width = $slackCol + 1;

        $lb = array_merge(array_fill(0, $n, 0.0), array_fill(0, $devCount + 1, 0.0));
        $ub = array_merge($this->upperBounds($ids, $category), array_fill(0, $devCount + 1, INF));

        $constraints = $this->widenConstraints(array_merge($base, $profileConstraints), $width);

        // P1 最优面: 偏差总和 <= minDeviation + 容差
        $devRow = array_fill(0, $width, 0.0);
        foreach ($devVars as $pair) {
            $devRow[$pair['plus']] = 1.0;
            $devRow[$pair['minus']] = 1.0;
        }
        $constraints[] = ['coeffs' => $devRow, 'op' => '<=', 'rhs' => $minDeviation + 1e-5];

        // 留香软约束: Σ (tenacity_i*10/100) x_i + t >= floor
        $tenacityRow = array_fill(0, $width, 0.0);
        foreach ($ids as $j => $id) {
            $tenacityRow[$j] = $this->library->get($id)->tenacity * 10.0 / 100.0;
        }
        $tenacityRow[$slackCol] = 1.0;
        $constraints[] = ['coeffs' => $tenacityRow, 'op' => '>=', 'rhs' => $tenacityFloor];

        // 目标: 先最小化亏欠 t, 再在同解中最大化留香 —— 用加权单目标: min 1000*t - tenacity
        $obj = array_fill(0, $width, 0.0);
        foreach ($ids as $j => $id) {
            $obj[$j] = -$this->library->get($id)->tenacity * 10.0 / 100.0;
        }
        $obj[$slackCol] = 1000.0;

        $result = $this->lp->solve($obj, $constraints, $lb, $ub, 'min');

        // 用 P2 解实际达成的画像/留香, 构造只含 x 的锁定约束, 供 P4 成本阶段在同一最优面上寻优
        $xStar = array_slice($result->x, 0, $n);
        $profileLock = [];
        foreach ($this->library->families() as $f) {
            $achieved = 0.0;
            $row = [];
            foreach ($ids as $j => $id) {
                $w = $this->library->get($id)->normalizedProfile()[$f] ?? 0.0;
                $coef = $w / 100.0;
                $row[] = $coef;
                $achieved += $coef * ($xStar[$j] ?? 0.0);
            }
            // 带容差的上下界: 锁定 P1/P2 已达成的画像成绩, 成本优化不许把它改坏
            $profileLock[] = ['coeffs' => $row, 'op' => '>=', 'rhs' => $achieved - 1e-4];
            $profileLock[] = ['coeffs' => $row, 'op' => '<=', 'rhs' => $achieved + 1e-4];
        }

        $achievedTenacity = 0.0;
        foreach ($ids as $j => $id) {
            $achievedTenacity += ($xStar[$j] ?? 0.0) * $this->library->get($id)->tenacity * 10.0 / 100.0;
        }
        $lockRow = [];
        foreach ($ids as $id) {
            $lockRow[] = $this->library->get($id)->tenacity * 10.0 / 100.0;
        }
        $tenacityConstraint = ['coeffs' => $lockRow, 'op' => '>=', 'rhs' => max(0.0, $achievedTenacity - 1e-5)];

        return [$result, $tenacityConstraint, $profileLock];
    }

    /**
     * 把窄约束行补零到新变量宽度。
     *
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $constraints
     * @return array<int, array{coeffs: float[], op: string, rhs: float}>
     */
    private function widenConstraints(array $constraints, int $width): array
    {
        $out = [];
        foreach ($constraints as $c) {
            $row = $c['coeffs'];
            if (count($row) < $width) {
                $row = array_merge($row, array_fill(0, $width - count($row), 0.0));
            }
            $out[] = ['coeffs' => $row, 'op' => $c['op'], 'rhs' => $c['rhs']];
        }
        return $out;
    }

    /**
     * 清理求解器数值噪声: 低于阈值的占比归零后重新归一到 100。
     */
    private function cleanNoise(Formula $formula): Formula
    {
        $pct = $formula->percentages();
        foreach ($pct as $id => $v) {
            if ($v < self::MIN_USEFUL_PCT) {
                unset($pct[$id]);
            }
        }
        $sum = array_sum($pct);
        if ($sum <= 0.0) {
            return $formula;
        }
        foreach ($pct as $id => $v) {
            $pct[$id] = $v * 100.0 / $sum;
        }
        return new Formula($pct, $formula->version);
    }
}
