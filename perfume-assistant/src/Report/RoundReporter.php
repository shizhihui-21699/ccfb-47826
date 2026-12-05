<?php

declare(strict_types=1);

namespace PerfumeAssistant\Report;

use PerfumeAssistant\Engine\IterationSession;
use PerfumeAssistant\Engine\RoundRecord;
use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Model\IngredientLibrary;

/**
 * 终端可读的迭代报告(同时提供结构化数组, 方便后续接 Web/导出)。
 */
final class RoundReporter
{
    public function __construct(
        private readonly IngredientLibrary $library,
        private readonly string $category,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function roundSummary(RoundRecord $record): array
    {
        $outcome = $record->outcome;
        if (!$outcome->feasible || $record->formulaAfter === null) {
            return [
                'round' => $record->round,
                'feasible' => false,
                'reason' => $outcome->failureReason,
                'intents' => array_map(static fn($i) => $i->toArray(), $record->parsed->intents),
            ];
        }

        $before = $record->formulaBefore;
        $after = $record->formulaAfter;

        return [
            'round' => $record->round,
            'feasible' => true,
            'comment' => $record->comment,
            'intents' => array_map(static fn($i) => $i->toArray(), $record->parsed->intents),
            'locked_families' => $record->lockedFamilies,
            'target_trace' => $outcome->targetTrace,
            'allergen_trace' => $outcome->allergenTrace,
            'profile' => [
                'target' => $outcome->targetProfile,
                'achieved' => $outcome->achievedProfile,
                'l1_deviation' => $outcome->minDeviation,
            ],
            'metrics' => [
                'tenacity_before' => round($before->tenacityIndex($this->library), 2),
                'tenacity_after' => round($after->tenacityIndex($this->library), 2),
                'top_share_before_pct' => round($before->topNoteShare($this->library), 2),
                'top_share_after_pct' => round($after->topNoteShare($this->library), 2),
                'cost_before' => round($before->costPerKg($this->library), 1),
                'cost_after' => round($after->costPerKg($this->library), 1),
            ],
            'labels' => $this->labelDeclarations($after),
            'changes' => $this->formulaChanges($before, $after),
            'formula' => $this->formulaTable($after),
        ];
    }

    /**
     * 标签声明: 致敏物负载超过成品阈值(换算到香精内部口径)即必须声明。
     *
     * @return array<int, array{allergen: string, load_pct: float, threshold_pct: float, must_declare: bool}>
     */
    public function labelDeclarations(Formula $formula): array
    {
        $loads = $formula->allergenLoads($this->library);
        $rows = [];
        foreach ($this->library->allergenCatalog() as $allergenId => $meta) {
            $threshold = $this->library->allergenCapInFragrance($this->category, $allergenId);
            $load = $loads[$allergenId] ?? 0.0;
            // 安全口径: 贴线(99.5%以上)即按需声明处理, 避免数值噪声导致漏标
            $rows[] = [
                'allergen' => $meta['name_zh'],
                'load_pct' => round($load, 4),
                'threshold_pct' => round($threshold, 4),
                'must_declare' => $load > $threshold * 0.995,
            ];
        }
        usort($rows, static fn($a, $b) => $b['load_pct'] <=> $a['load_pct']);
        return $rows;
    }

    /**
     * 原料级变化: 新增/移除/增减, 并对同香调的"替代对"给出成本差异解释。
     *
     * @return array<string, mixed>
     */
    public function formulaChanges(Formula $before, Formula $after): array
    {
        $added = [];
        $removed = [];
        $adjusted = [];

        $beforePct = $before->percentages();
        $afterPct = $after->percentages();

        foreach ($afterPct as $id => $v) {
            $old = $beforePct[$id] ?? 0.0;
            if ($old <= 1e-9) {
                $added[] = $this->ingredientRow($id, $v);
            } elseif (abs($v - $old) > 0.05) {
                $adjusted[] = $this->ingredientRow($id, $v, $v - $old);
            }
        }
        foreach ($beforePct as $id => $v) {
            if (!isset($afterPct[$id])) {
                $removed[] = $this->ingredientRow($id, $v);
            }
        }

        usort($adjusted, static fn($a, $b) => abs($b['delta_pct']) <=> abs($a['delta_pct']));

        // 替代解释: 同香调内一减一增配对
        $substitutions = $this->explainSubstitutions($removed, $added, $adjusted);

        return [
            'added' => $added,
            'removed' => $removed,
            'adjusted' => array_slice($adjusted, 0, 12),
            'substitutions' => $substitutions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ingredientRow(string $id, float $pct, ?float $delta = null): array
    {
        $ing = $this->library->get($id);
        $row = [
            'id' => $id,
            'name' => $ing->nameZh,
            'family' => $this->library->familyZh($ing->family),
            'pct' => round($pct, 3),
            'cost_per_kg' => $ing->cost,
            'natural' => $ing->natural,
            'allergen' => $ing->allergen ? $this->library->allergenName($ing->allergen) : null,
        ];
        if ($delta !== null) {
            $row['delta_pct'] = round($delta, 3);
        }
        return $row;
    }

    /**
     * @param array<int, mixed> $removed
     * @param array<int, mixed> $added
     * @param array<int, mixed> $adjusted
     * @return string[]
     */
    private function explainSubstitutions(array $removed, array $added, array $adjusted): array
    {
        $notes = [];
        $down = array_filter($adjusted, static fn($r) => $r['delta_pct'] < 0);
        $up = array_filter($adjusted, static fn($r) => $r['delta_pct'] > 0);

        foreach ($down as $d) {
            foreach ($up as $u) {
                if ($d['family'] === $u['family']) {
                    $diff = $u['cost_per_kg'] - $d['cost_per_kg'];
                    $direction = $diff >= 0 ? '贵' : '便宜';
                    $notes[] = sprintf(
                        '%s(%s, %d元/kg) ↓ %.2fpt -> %s(%s, %d元/kg) ↑ %.2fpt, 同香调替代, 单价%s %d元/kg',
                        $d['name'], $d['family'], $d['cost_per_kg'], abs($d['delta_pct']),
                        $u['name'], $u['family'], $u['cost_per_kg'], $u['delta_pct'],
                        $direction, abs($diff),
                    );
                }
            }
        }
        foreach ($removed as $r) {
            foreach ($added as $a) {
                if ($r['family'] === $a['family']) {
                    $diff = $a['cost_per_kg'] - $r['cost_per_kg'];
                    $notes[] = sprintf(
                        '移除 %s(%d元/kg) -> 引入 %s(%d元/kg), 同 %s 替代, 单价差 %+d元/kg',
                        $r['name'], $r['cost_per_kg'], $a['name'], $a['cost_per_kg'], $r['family'], $diff,
                    );
                }
            }
        }
        return array_slice($notes, 0, 8);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function formulaTable(Formula $formula): array
    {
        $rows = [];
        foreach ($formula->percentages() as $id => $pct) {
            $rows[] = $this->ingredientRow($id, $pct);
        }
        usort($rows, static fn($a, $b) => $b['pct'] <=> $a['pct']);
        return $rows;
    }

    /**
     * 全会话收敛报告: 每轮关键指标轨迹 + 锁定香调演进。
     *
     * @return array<string, mixed>
     */
    public function sessionTrace(IterationSession $session): array
    {
        $rounds = [];
        foreach ($session->history() as $record) {
            if ($record->formulaAfter === null) {
                $rounds[] = ['round' => $record->round, 'feasible' => false];
                continue;
            }
            $f = $record->formulaAfter;
            $rounds[] = [
                'round' => $record->round,
                'feasible' => true,
                'tenacity' => round($f->tenacityIndex($this->library), 2),
                'top_share_pct' => round($f->topNoteShare($this->library), 2),
                'cost' => round($f->costPerKg($this->library), 1),
                'declared_allergens' => count(array_filter(
                    $this->labelDeclarations($f),
                    static fn($r) => $r['must_declare'],
                )),
                'ingredient_count' => count($f->percentages()),
            ];
        }
        return [
            'category' => $this->library->categoryName($this->category),
            'final_version' => $session->currentFormula()->version,
            'satisfied_families' => array_map(
                fn($f) => $this->library->familyZh($f),
                $session->satisfiedFamilies(),
            ),
            'tenacity_floor' => round($session->tenacityFloor(), 2),
            'rounds' => $rounds,
        ];
    }
}
