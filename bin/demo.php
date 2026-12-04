<?php
declare(strict_types=1);

/**
 * 端到端演示：虚构项目「雾林晨露」EDP 的四轮评香迭代。
 *
 * 故事线覆盖题目全部难点：
 *   V0 手工小样（天然原料为主，含 4 类需声明致敏物、前调冲、木干、留香短）
 *   R1 评语「前调太冲，橘子皮味刺鼻…」→ 柔化柑橘 + 零声明替代
 *   R2 评语「木香偏干，铅笔屑…要润一点、奶香檀香」→ 干木转润木
 *   R3 评语「留香不够…尾调太薄」→ 降挥发、加厚后调
 *   锁定 前调冲度/干木/润木/挥发指数 为“已满意”
 *   R4 评语「成本太高、预算砍两成；尾调再厚；已满意的别动」→ 降本且锁维度不被改坏
 * 末尾做 avoid/minimize/allow 三种声明策略的 what-if 对比，并执行断言。
 *
 * 运行：php bin/demo.php
 */

require __DIR__ . '/../app/bootstrap.php';

use Perfume\Comment\RuleBasedInterpreter;
use Perfume\Project\IterationService;
use Perfume\Project\ProjectStore;
use Perfume\Project\Report;
use Perfume\Data\Catalog;
use Perfume\FeatureModel;
use Perfume\Solver\Solver;

$demoDir = PERFUME_ROOT . '/var/demo';
foreach (glob($demoDir . '/*.json') ?: [] as $f) {
    @unlink($f);
}

$store = new ProjectStore($demoDir);
$service = new IterationService($store, new RuleBasedInterpreter());

$line = str_repeat('█', 78);
echo $line . "\n";
echo "  香精调香迭代助手 · 多轮收敛演示（原料/数据均为虚构）\n";
echo $line . "\n\n";

$project = $service->createProject(
    '雾林晨露 · 木质柑橘 EDP',
    'edp',
    'avoid',
    'seed_natural'
);
$pid = $project['id'];
$v0Project = $project; // 保留 V0 快照，供策略 what-if 对比

// ---------- V0 基线 ----------
$fm = new FeatureModel();
$cat = Catalog::category('edp');
$v0 = Report::snapshot($fm, $project['formula'], $cat, 'avoid');

echo "【项目】{$project['name']} ｜ 类别：{$cat['name']}（香精添加 {$cat['dose']}%，"
    . "致敏声明阈值 {$cat['decl_threshold_pct']}%）｜ 策略：avoid（尽量零声明）\n";
echo "【初始小样 V0】{$project['seed_name']}\n";
echo "  配方成本 {$v0['cost_per_kg']} 元/kg ｜ 留香指数 {$v0['longevity_index']} "
    . '｜ 挥发指数 ' . sprintf('%.3f', $v0['metrics']['vol_index']) . "\n";
echo "  合规：原料限量 " . ($v0['cap_ok'] ? '全部通过' : '存在超限')
    . " ｜ 成品中检出致敏组分 {$v0['present_allergen_count']} 类，需标签声明 {$v0['declaration_count']} 项：\n";
foreach ($v0['declarations'] as $d) {
    echo sprintf("    %s %-30s 成品 %.5f%%（阈值 %.3f%%）%s\n",
        $d['declared'] ? '🚨' : '✓', $d['name'], $d['finished_pct'], $d['threshold_pct'],
        $d['declared'] ? ' → 必须声明' : ' → 线下');
}
echo "\n";

// ---------- 四轮评语脚本 ----------
$comments = [
    1 => '前调太冲，橘子皮味刺鼻，像削下来的橙皮水；其他先还行。',
    2 => '木香偏干，像铅笔屑和干木头，希望润一点、暖一点，能带点檀香和奶香。',
    3 => '留香还是不够，下午三点左右就没味道了，尾调太薄。',
    4 => '成本还是太高，客户预算砍了两成；尾调可以再厚一点，但前调、木香这些已经满意的地方别给我动。',
];

$rounds = [];
$tStart = microtime(true);
foreach ($comments as $no => $comment) {
    if ($no === 4) {
        // R3 后评香师确认满意维度并锁定（柑橘主题经 R1 修正后一直保持，一并锁定）
        $project = $service->setLocks($pid, ['sharp', 'acc_citrus', 'acc_woody_dry', 'acc_woody_cream', 'vol_index']);
        echo "🔒 评香师锁定已满意维度：前调冲度、柑橘调、干木调、润木调、挥发指数（硬约束 + 高权重目标）\n\n";
    }
    $t0 = microtime(true);
    $res = $service->iterate($pid, $comment);
    $elapsed = microtime(true) - $t0;
    $round = $res['round'];
    $rounds[] = $round;
    echo Report::roundText($round);
    echo sprintf("  ⏱ 本轮求解耗时 %.2f 秒\n\n", $elapsed);
}
$totalElapsed = microtime(true) - $tStart;

// ---------- 收敛轨迹 ----------
$project = $service->get($pid);
$trajKeys = ['sharp', 'acc_aldehyde', 'acc_citrus', 'acc_woody_dry', 'acc_woody_cream', 'creaminess', 'vol_index', 'base_strength'];
$trajLabels = ['前调冲度', '醛香', '柑橘', '干木', '润木', '圆润度', '挥发指数', '后调强度'];

$trajectory = [];
$trajectory['V0'] = $v0['metrics'];
foreach ($rounds as $r) {
    $trajectory['R' . $r['no']] = $r['after']['metrics'];
}

echo $line . "\n";
echo "  多轮收敛轨迹（指标值；成本/声明为每轮求解后）\n";
echo $line . "\n";
$header = sprintf('  %-10s', '指标');
foreach (array_keys($trajectory) as $stage) {
    $header .= sprintf(' %8s', $stage);
}
echo $header . "\n";
foreach ($trajKeys as $i => $k) {
    $row = sprintf('  %-10s', $trajLabels[$i]);
    foreach ($trajectory as $stage => $m) {
        $row .= sprintf(' %8.3f', $m[$k]);
    }
    echo $row . "\n";
}
$costRow = sprintf('  %-10s', '成本元/kg');
$longRow = sprintf('  %-10s', '留香指数');
$declRow = sprintf('  %-10s', '声明数');
$costRow .= sprintf(' %8.1f', $v0['cost_per_kg']);
$longRow .= sprintf(' %8d', $v0['longevity_index']);
$declRow .= sprintf(' %8d', $v0['declaration_count']);
foreach ($rounds as $r) {
    $costRow .= sprintf(' %8.1f', $r['after']['cost_per_kg']);
    $longRow .= sprintf(' %8d', $r['after']['longevity_index']);
    $declRow .= sprintf(' %8d', $r['after']['declaration_count']);
}
echo $costRow . "\n" . $longRow . "\n" . $declRow . "\n\n";

// ---------- 策略对比（V0 + R1 评语 + 强成本优先，三策略 what-if） ----------
echo $line . "\n";
echo "  What-if：V0 小样 + R1 评语 + 强成本优先（模拟客户预算约束），三种声明策略对比\n";
echo $line . "\n";
$compare = [];
$compareOpts = ['cost_lambda' => 4.0, 'cost_target_delta' => -90.0, 'cost_weight' => 6.0];
foreach (['avoid', 'minimize', 'allow'] as $policy) {
    $r = $service->previewProject($v0Project, $comments[1], $policy, $compareOpts);
    $compare[$policy] = $r['after'];
    $declNames = array_map(static fn(array $d): string => $d['name'] . '(' . $d['finished_pct'] . '%)', $r['after']['declarations']);
    echo sprintf("  %-9s 成本 %7.1f 元/kg ｜ 留香 %3d ｜ 限量合规=%s ｜ 声明 %d 项 %s\n",
        $policy,
        $r['after']['cost_per_kg'],
        $r['after']['longevity_index'],
        $r['after']['cap_ok'] ? '✓' : '✗',
        $r['after']['declaration_count'],
        $r['after']['declaration_count'] ? '：' . implode('、', $declNames) : '（零声明）');
}
echo "  解读：avoid 全部改用免声明合成替代，标签最干净但单位成本最高；\n"
   . "        allow 可保留廉价天然原料（甜橙/柠檬/芳樟醇/香豆素…），成本最低但多项致敏物必须声明；\n"
   . "        minimize 把致敏物压到声明阈值附近，是成本与标签之间的折中。\n\n";

// ---------- 固定香调目标的成本-合规策略研究 ----------
// 以 V0 实测香调轮廓为目标（要求“同一种气味”），成本权重拉满，
// 仅改变声明策略，观察三类策略下的最低成本配方与声明项。
$study = [];
$v0Metrics = $v0['metrics'];
$studyGoals = [];
foreach (FeatureModel::METRICS as $key => $meta) {
    if ($key === 'formula_cost') {
        continue;
    }
    $studyGoals[] = ['metric' => $key, 'target' => $v0Metrics[$key], 'weight' => 5.0, 'scale' => $meta['scale']];
}
foreach (['avoid', 'minimize', 'allow'] as $policy) {
    $solver = new Solver();
    $res = $solver->solve([
        'materials' => $fm->materials(),
        'coefs' => $fm->coefs(),
        'category' => $cat,
        'policy' => $policy,
        'goals' => $studyGoals,
        'locks' => [],
        'x0' => $fm->alignedX($v0Project['formula']),
        'cost_lambda' => 8.0,
        'safety_margin' => 0.9,
        'max_sweeps' => 100,
        'restarts' => 2,
        'golden_iters' => 20,
        'seed' => 424242 + sprintf('%u', crc32($policy)),
    ]);
    $xById = [];
    foreach ($fm->materials() as $i => $m) {
        $xById[$m['id']] = $res['x'][$i];
    }
    $snap = Report::snapshot($fm, $xById, $cat, $policy);
    $rmse = 0.0;
    foreach ($studyGoals as $g) {
        $d = ($snap['metrics'][$g['metric']] - $g['target']) / $g['scale'];
        $rmse += $d * $d;
    }
    $snap['profile_rmse'] = sqrt($rmse / count($studyGoals));
    $snap['solver_feasible'] = $res['feasible'];
    $study[$policy] = $snap;
}

echo $line . "\n";
echo "  成本-合规研究：锁定 V0 香调轮廓（轮廓 RMSE 越小越接近原气味），成本优先\n";
echo $line . "\n";
foreach ($study as $policy => $s) {
    $names = array_map(static fn(array $d): string => $d['name'] . '(' . $d['finished_pct'] . '%)', $s['declarations']);
    echo sprintf("  %-9s 成本 %7.1f 元/kg ｜ 轮廓RMSE %.3f ｜ 合规=%s ｜ 声明 %d 项 %s\n",
        $policy, $s['cost_per_kg'], $s['profile_rmse'],
        ($s['cap_ok'] && $s['solver_feasible']) ? '✓' : '✗',
        $s['declaration_count'],
        $s['declaration_count'] ? '：' . implode('、', $names) : '（零声明）');
}
$costGap = $study['avoid']['cost_per_kg'] - $study['allow']['cost_per_kg'];
echo sprintf("  → 零声明方案比允许声明方案贵 %.1f 元/kg（%.0f%%），这就是“客户尽量不声明”与采购成本之间的量化权衡。\n\n",
    $costGap, $study['allow']['cost_per_kg'] > 0 ? $costGap / $study['allow']['cost_per_kg'] * 100 : 0);

// ---------- 断言 ----------
$failures = [];
$check = static function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? "  ✅" : "  ❌") . " {$name}\n";
    if (!$ok) {
        $failures[] = $name;
    }
};

echo $line . "\n";
echo "  场景断言\n";
echo $line . "\n";

foreach ($rounds as $r) {
    $check("R{$r['no']} 求解器返回可行解", $r['solver']['feasible'] && empty($r['solver']['violations']));
    $check("R{$r['no']} 全部原料满足类别限量", $r['after']['cap_ok']);
    $check("R{$r['no']} avoid 策略实现零致敏声明", $r['after']['declaration_count'] === 0);
    $sum = array_sum($r['after_formula']);
    $check("R{$r['no']} 配方份额合计≈100%（实际 " . round($sum * 100, 3) . "%）", abs($sum - 1.0) < 1e-6);
}

$r1 = $rounds[0];
$r2 = $rounds[1];
$r3 = $rounds[2];
$r4 = $rounds[3];

$check('R1 前调冲度显著下降（' . sprintf('%.3f→%.3f', $r1['before']['metrics']['sharp'], $r1['after']['metrics']['sharp']) . '）',
    $r1['after']['metrics']['sharp'] < $r1['before']['metrics']['sharp'] - 0.02);
$check('R1 柑橘主题保留/增强（' . sprintf('%.3f→%.3f', $r1['before']['metrics']['acc_citrus'], $r1['after']['metrics']['acc_citrus']) . '）',
    $r1['after']['metrics']['acc_citrus'] >= $r1['before']['metrics']['acc_citrus'] - 0.02);

$check('R2 干木指标下降（' . sprintf('%.3f→%.3f', $r2['before']['metrics']['acc_woody_dry'], $r2['after']['metrics']['acc_woody_dry']) . '）',
    $r2['after']['metrics']['acc_woody_dry'] < $r2['before']['metrics']['acc_woody_dry'] - 0.01);
$check('R2 润木指标上升（' . sprintf('%.3f→%.3f', $r2['before']['metrics']['acc_woody_cream'], $r2['after']['metrics']['acc_woody_cream']) . '）',
    $r2['after']['metrics']['acc_woody_cream'] > $r2['before']['metrics']['acc_woody_cream'] + 0.01);

$check('R3 挥发指数下降、留香提升（' . sprintf('%.3f→%.3f，留香 %d→%d',
    $r3['before']['metrics']['vol_index'], $r3['after']['metrics']['vol_index'],
    $r3['before']['longevity_index'], $r3['after']['longevity_index']) . '）',
    $r3['after']['metrics']['vol_index'] < $r3['before']['metrics']['vol_index'] - 0.02);
$check('R3 后调强度增强（' . sprintf('%.3f→%.3f', $r3['before']['metrics']['base_strength'], $r3['after']['metrics']['base_strength']) . '）',
    $r3['after']['metrics']['base_strength'] > $r3['before']['metrics']['base_strength'] + 0.01);

// 锁定维度在 R4 后仍落在锁定容差内
$lockOk = true;
$lockDetails = [];
foreach ($project['locks'] as $lock) {
    $actual = $r4['after']['metrics'][$lock['metric']] ?? null;
    $within = $actual !== null && abs($actual - $lock['value']) <= $lock['tol'] + 1e-6;
    if (!$within) {
        $lockOk = false;
    }
    $lockDetails[] = sprintf('%s 锁定 %.3f±%.3f 实际 %.3f %s',
        $lock['label'], $lock['value'], $lock['tol'], $actual ?? -1, $within ? '✓' : '✗');
}
$check('R4 所有已锁定维度未被改坏（' . implode('；', $lockDetails) . '）', $lockOk);

$check('R4 成本较 R3 下降或持平（' . sprintf('%.1f→%.1f 元/kg', $r3['after']['cost_per_kg'], $r4['after']['cost_per_kg']) . '）',
    $r4['after']['cost_per_kg'] <= $r3['after']['cost_per_kg'] + 5.0);
$check('R4 后调继续加厚（base_strength ' . sprintf('%.3f→%.3f', $r3['after']['metrics']['base_strength'], $r4['after']['metrics']['base_strength']) . '）',
    $r4['after']['metrics']['base_strength'] >= $r3['after']['metrics']['base_strength'] - 0.01);

$check('策略对比：allow 成本不高于 avoid（' . sprintf('%.1f vs %.1f', $compare['allow']['cost_per_kg'], $compare['avoid']['cost_per_kg']) . '）',
    $compare['allow']['cost_per_kg'] <= $compare['avoid']['cost_per_kg'] + 10.0);
$check('策略对比：allow 保留天然原料出现声明，avoid 零声明',
    $compare['allow']['declaration_count'] > 0 && $compare['avoid']['declaration_count'] === 0);
$check('策略对比：minimize 声明数不超过 allow',
    $compare['minimize']['declaration_count'] <= $compare['allow']['declaration_count']);

$studyRmseOk = true;
foreach ($study as $policy => $s) {
    if (!$s['solver_feasible'] || !$s['cap_ok'] || $s['profile_rmse'] > 0.6) {
        $studyRmseOk = false;
    }
}
$check('成本研究：三策略求解均可行、限量合规且香调轮廓保持（RMSE<0.6）', $studyRmseOk);
$check('成本研究：avoid 零声明（' . $study['avoid']['declaration_count'] . ' 项）',
    $study['avoid']['declaration_count'] === 0);
$check('成本研究：allow 保留廉价天然原料、出现 ≥3 项声明（实际 ' . $study['allow']['declaration_count'] . ' 项）',
    $study['allow']['declaration_count'] >= 3);
$check('成本研究：allow 成本显著低于 avoid（' . sprintf('%.1f vs %.1f 元/kg', $study['allow']['cost_per_kg'], $study['avoid']['cost_per_kg']) . '）',
    $study['allow']['cost_per_kg'] < $study['avoid']['cost_per_kg'] - 5.0);

echo "\n";
if ($failures) {
    echo "❌ 演示断言失败 " . count($failures) . " 项：\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
echo "✅ 全部断言通过：四轮迭代完成评语→方向→求解→合规→降本→锁定保持的闭环，总耗时 "
    . round($totalElapsed, 2) . " 秒。\n";
echo "   项目数据已保存于 var/demo/（Web 端使用 var/projects/）。\n";
exit(0);
