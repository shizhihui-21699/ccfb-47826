<?php
declare(strict_types=1);

namespace Perfume\Project;

use Perfume\Data\Catalog;
use Perfume\FeatureModel;

/**
 * 配方评估与报告：指标、成本、类别限量符合度、致敏声明测算、
 * 轮次前后差异、原料替代链推断，以及 CLI 文本报告。
 */
final class Report
{
    /**
     * 单个配方的完整快照（用于 UI/CLI/断言）。
     *
     * @param array<string,float> $xById 原料 id => 份额分数
     */
    public static function snapshot(FeatureModel $fm, array $xById, array $category, string $policy): array
    {
        $materials = $fm->materials();
        $byId = Catalog::materialsById();
        $dose = (float) $category['dose'];
        $threshold = (float) $category['decl_threshold_pct'];

        $metrics = $fm->evaluate($xById);
        $cost = $metrics['formula_cost'];

        // 致敏原在成品中的浓度（百分数）：Σ x_frac · c · dose
        $allergenFinished = [];
        foreach (Catalog::ALLERGENS as $code => $name) {
            $pct = 0.0;
            foreach ($materials as $m) {
                $c = (float) ($m['allergens'][$code] ?? 0.0);
                if ($c > 0.0) {
                    $pct += (float) ($xById[$m['id']] ?? 0.0) * $c * $dose;
                }
            }
            if ($pct > 1e-12) {
                $allergenFinished[$code] = $pct;
            }
        }

        $declarations = [];
        foreach ($allergenFinished as $code => $pct) {
            $declarations[] = [
                'code' => $code,
                'name' => Catalog::ALLERGENS[$code] ?? $code,
                'finished_pct' => round($pct, 6),
                'threshold_pct' => $threshold,
                'declared' => $pct > $threshold + 1e-12,
                'margin_ratio' => $threshold / max($pct, 1e-12), // >1 表示在线下
            ];
        }
        usort($declarations, static fn(array $a, array $b): int => $b['finished_pct'] <=> $a['finished_pct']);

        $rows = [];
        $capViolations = [];
        foreach ($materials as $m) {
            $id = $m['id'];
            $shareFrac = (float) ($xById[$id] ?? 0.0);
            $sharePct = $shareFrac * 100.0;
            $capPct = (float) ($m['limits'][$category['id']] ?? 100.0);
            $capOk = $sharePct <= $capPct + 1e-6;
            if (!$capOk) {
                $capViolations[] = ['id' => $id, 'name' => $m['name'], 'share_pct' => round($sharePct, 3), 'cap_pct' => $capPct];
            }

            $rowAllergens = [];
            foreach ($m['allergens'] ?? [] as $code => $c) {
                $rowAllergens[$code] = [
                    'name' => Catalog::ALLERGENS[$code] ?? $code,
                    'fraction' => $c,
                    'finished_pct' => round($shareFrac * (float) $c * $dose, 6),
                ];
            }

            $rows[] = [
                'id' => $id,
                'name' => $m['name'],
                'en' => $m['en'] ?? '',
                'kind' => $m['kind'],
                'role' => $m['role'],
                'share_pct' => round($sharePct, 3),
                'cost_per_kg' => (float) $m['cost'],
                'cost_contrib' => round($shareFrac * (float) $m['cost'], 2),
                'cap_pct' => $capPct,
                'cap_usage_pct' => $capPct > 0 ? round($sharePct / $capPct * 100, 1) : 0.0,
                'cap_ok' => $capOk,
                'volatility' => (float) $m['volatility'],
                'intensity' => (float) $m['intensity'],
                'allergens' => $rowAllergens,
            ];
        }

        // 只在表格里展示非零原料 + 关键合规行（UI 可展开全部）
        $usedRows = array_values(array_filter($rows, static fn(array $r): bool => $r['share_pct'] > 0.001));
        usort($usedRows, static fn(array $a, array $b): int => $b['share_pct'] <=> $a['share_pct']);

        return [
            'policy' => $policy,
            'category_id' => $category['id'] ?? null,
            'decl_threshold_pct' => $threshold,
            'dose_pct' => $dose,
            'metrics' => array_map(static fn(float $v): float => round($v, 4), $metrics),
            'longevity_index' => FeatureModel::longevityIndex($metrics['vol_index']),
            'cost_per_kg' => round($cost, 2),
            'cost_finished_per_kg' => round($cost * $dose / 100.0, 2),
            'rows' => $usedRows,
            'all_rows' => $rows,
            'declarations' => $declarations,
            'declaration_count' => count(array_filter($declarations, static fn(array $d): bool => $d['declared'])),
            'present_allergen_count' => count($declarations),
            'cap_ok' => count($capViolations) === 0,
            'cap_violations' => $capViolations,
            'sum_pct' => round(array_sum(array_map(static fn($x): float => (float) $x, $xById)) * 100.0, 4),
        ];
    }

    /**
     * 轮次间配方差异行（百分数点）。
     * @param array<string,float> $before
     * @param array<string,float> $after
     * @return array<int,array{id:string,name:string,before_pct:float,after_pct:float,delta_pct:float}>
     */
    public static function diff(array $before, array $after): array
    {
        $byId = Catalog::materialsById();
        $out = [];
        foreach ($byId as $id => $m) {
            $b = round((float) ($before[$id] ?? 0.0) * 100, 3);
            $a = round((float) ($after[$id] ?? 0.0) * 100, 3);
            $delta = round($a - $b, 3);
            if (abs($delta) >= 0.05) {
                $out[] = ['id' => $id, 'name' => $m['name'], 'before_pct' => $b, 'after_pct' => $a, 'delta_pct' => $delta];
            }
        }
        usort($out, static fn(array $x, array $y): int => abs($y['delta_pct']) <=> abs($x['delta_pct']));
        return $out;
    }

    /**
     * 推断“减少的原料 → 增加的原料”替代链（按香调向量余弦相似度贪心配对）。
     * @param array<string,float> $before
     * @param array<string,float> $after
     * @return array<int,array{from_id:string,from_name:string,to_id:string,to_name:string,from_delta:float,to_delta:float,similarity:float,from_cost:float,to_cost:float,from_allergens:array,to_allergens:array}>
     */
    public static function substitutions(array $before, array $after): array
    {
        $materials = Catalog::materials();
        $reduced = [];
        $added = [];
        foreach ($materials as $m) {
            $d = ((float) ($after[$m['id']] ?? 0.0) - (float) ($before[$m['id']] ?? 0.0)) * 100;
            if ($d <= -0.5) {
                $reduced[] = $m;
            } elseif ($d >= 0.5) {
                $added[] = $m;
            }
        }
        if (!$reduced || !$added) {
            return [];
        }

        $cosine = static function (array $a, array $b): float {
            $keys = array_keys(Catalog::ACCORDS);
            $dot = $na = $nb = 0.0;
            foreach ($keys as $k) {
                $x = (float) $a['vector'][$k];
                $y = (float) $b['vector'][$k];
                $dot += $x * $y;
                $na += $x * $x;
                $nb += $y * $y;
            }
            return $na > 0 && $nb > 0 ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
        };

        // 为每个减少项找最相似且未被占用的增加项；只保留香调向量高度相似的真实替代
        $pairs = [];
        foreach ($reduced as $r) {
            foreach ($added as $a) {
                $sim = $cosine($r, $a);
                if ($sim >= 0.60) {
                    $pairs[] = ['r' => $r, 'a' => $a, 'sim' => $sim];
                }
            }
        }
        usort($pairs, static fn(array $x, array $y): int => $y['sim'] <=> $x['sim']);

        $usedR = [];
        $usedA = [];
        $out = [];
        foreach ($pairs as $p) {
            $rid = $p['r']['id'];
            $aid = $p['a']['id'];
            if (isset($usedR[$rid]) || isset($usedA[$aid])) {
                continue;
            }
            $usedR[$rid] = true;
            $usedA[$aid] = true;
            $out[] = [
                'from_id' => $rid,
                'from_name' => $p['r']['name'],
                'to_id' => $aid,
                'to_name' => $p['a']['name'],
                'from_delta' => round(((float) ($after[$rid] ?? 0) - (float) ($before[$rid] ?? 0)) * 100, 2),
                'to_delta' => round(((float) ($after[$aid] ?? 0) - (float) ($before[$aid] ?? 0)) * 100, 2),
                'similarity' => round($p['sim'], 3),
                'from_cost' => (float) $p['r']['cost'],
                'to_cost' => (float) $p['a']['cost'],
                'from_allergens' => array_keys($p['r']['allergens'] ?? []),
                'to_allergens' => array_keys($p['a']['allergens'] ?? []),
            ];
        }
        return $out;
    }

    /** 把一轮迭代记录渲染成 CLI 文本报告 */
    public static function roundText(array $round): string
    {
        $L = [];
        $bar = str_repeat('═', 72);
        $L[] = $bar;
        $L[] = "第 {$round['no']} 轮迭代 ｜ 评语引擎：{$round['engine']} ｜ 声明策略：{$round['policy']}";
        $L[] = $bar;
        $L[] = "【评香师评语】{$round['comment']}";
        if (!empty($round['interpretation']['warnings'])) {
            foreach ($round['interpretation']['warnings'] as $w) {
                $L[] = "  ⚠ {$w}";
            }
        }
        $L[] = "";
        $L[] = "【评语 → 调整方向】";
        foreach ($round['interpretation']['directives'] as $d) {
            $arrow = $d['delta'] < 0 ? '↓' : '↑';
            $delta = $d['metric'] === 'formula_cost'
                ? sprintf('%+.0f 元/kg', $d['delta'])
                : sprintf('%+.2f', $d['delta']);
            $L[] = sprintf('  %-12s %s %-8s (权重 %.1f)  依据：%s', $d['label'], $arrow, $delta, $d['weight'], implode('/', $d['evidence']));
            $L[] = "      └ {$d['note']}";
        }
        if (!empty($round['interpretation']['praise'])) {
            $L[] = "  表扬/锁定线索：";
            foreach ($round['interpretation']['praise'] as $p) {
                $L[] = "    · {$p['label']}（{$p['evidence']}）→ 建议锁定 " . implode(',', $p['metrics']);
            }
        }

        $b = $round['before'];
        $a = $round['after'];
        $L[] = "";
        $L[] = "【关键指标 前 → 后】";
        $L[] = sprintf('  %-14s %8s %8s %8s', '指标', '之前', '求解后', '目标');
        foreach ($round['directive_effects'] as $e) {
            $L[] = sprintf('  %-14s %8s %8s %8s   %s',
                $e['label'],
 self::fmtMetric($e['metric'], $e['before']),
                self::fmtMetric($e['metric'], $e['after']),
                self::fmtMetric($e['metric'], $e['target']),
                $e['locked'] ? '🔒锁定' : ($e['directed'] ? '本轮指令' : '保持')
            );
        }

        $L[] = "";
        $L[] = "【成本与留香】";
        $L[] = sprintf('  配方成本：%.1f → %.1f 元/kg（%+.1f）；折算成品香精成本 %.1f → %.1f 元/kg',
            $b['cost_per_kg'], $a['cost_per_kg'], $a['cost_per_kg'] - $b['cost_per_kg'],
            $b['cost_finished_per_kg'], $a['cost_finished_per_kg']);
        $L[] = sprintf('  留香指数：%d → %d（挥发指数 %.3f → %.3f）',
            $b['longevity_index'], $a['longevity_index'], $b['metrics']['vol_index'], $a['metrics']['vol_index']);

        $L[] = "";
        $L[] = "【法规限量】";
        if ($a['cap_ok']) {
            $L[] = "  ✓ 全部原料份额均在该类别限量以内";
        } else {
            foreach ($a['cap_violations'] as $v) {
                $L[] = "  ✗ 超限：{$v['name']} 用 {$v['share_pct']}% / 限 {$v['cap_pct']}%";
            }
        }

        $L[] = "";
        $thresholdShow = $a['decl_threshold_pct'] ?? ($a['declarations'][0]['threshold_pct'] ?? 0);
        $L[] = "【致敏成分标签声明】（阈值 {$thresholdShow}% 成品）";
        if (!$a['declarations']) {
            $L[] = "  ✓ 配方中未检出受管致敏组分（零声明）";
        } else {
            foreach ($a['declarations'] as $d) {
                $mark = $d['declared'] ? '🚨需声明' : '✓线下';
                $L[] = sprintf('  %s %-28s 成品浓度 %.5f%% / 阈值 %.3f%%  %s',
                    $d['declared'] ? '●' : '○', $d['name'], $d['finished_pct'], $d['threshold_pct'], $mark);
            }
            $L[] = "  声明项数：{$a['declaration_count']}";
        }

        if (!empty($round['substitutions'])) {
            $L[] = "";
            $L[] = "【原料替代链（同气味不同来源/成本/合规）】";
            foreach ($round['substitutions'] as $s) {
                $allergenNote = '';
                if ($s['from_allergens'] || $s['to_allergens']) {
                    $allergenNote = '；致敏: [' . implode(',', $s['from_allergens']) . ']→[' . implode(',', $s['to_allergens']) . ']';
                }
                $L[] = sprintf('  %s（%+.1f%%, %d元/kg） → %s（%+.1f%%, %d元/kg, 相似度%.2f%s）',
                    $s['from_name'], $s['from_delta'], $s['from_cost'],
                    $s['to_name'], $s['to_delta'], $s['to_cost'], $s['similarity'], $allergenNote);
            }
        }

        $L[] = "";
        $L[] = "【配方表（求解后，份额 ≥0.05%）】";
        $L[] = sprintf('  %-22s %8s %8s %8s %s', '原料', '份额%', '限量%', '成本贡献', '合规/致敏');
        foreach ($a['rows'] as $r) {
            if ($r['share_pct'] < 0.05) {
                continue;
            }
            $flags = [];
            if (!$r['cap_ok']) {
                $flags[] = '限量超限!';
            }
            foreach ($r['allergens'] as $code => $al) {
                $flags[] = Catalog::ALLERGENS[$code] ?? $code;
            }
            $L[] = sprintf('  %-22s %8.2f %8.1f %8.1f   %s',
                mb_substr($r['name'], 0, 20), $r['share_pct'], $r['cap_pct'], $r['cost_contrib'], implode('、', $flags) ?: '—');
        }

        $L[] = "";
        $L[] = sprintf('【求解器】目标值 %.3f ｜ 可行=%s ｜ 扫描 %d 轮 ｜ 起点 %d ｜ 线搜索评估 %d 次',
            $round['solver']['objective'],
            $round['solver']['feasible'] ? '是' : '否',
            $round['solver']['sweeps'], $round['solver']['starts'], $round['solver']['pairEvals']);
        if (!empty($round['solver']['violations'])) {
            foreach ($round['solver']['violations'] as $v) {
                $L[] = "  ✗ 硬约束违反：{$v['tag']} excess={$v['excess']}";
            }
        }
        $L[] = $bar;
        return implode("\n", $L) . "\n";
    }

    private static function fmtMetric(string $metric, float $v): string
    {
        $digits = FeatureModel::METRICS[$metric]['digits'] ?? 2;
        if ($metric === 'formula_cost') {
            return number_format($v, 0);
        }
        return number_format($v, $digits);
    }
}
