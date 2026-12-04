<?php
declare(strict_types=1);

/**
 * 离线自测：评语解析规则、求解器硬约束/锁定/确定性、类别法规差异、存储往返。
 * 运行：php bin/selftest.php   （全部通过退出码 0）
 */

require __DIR__ . '/../app/bootstrap.php';

use Perfume\Comment\RuleBasedInterpreter;
use Perfume\Data\Catalog;
use Perfume\FeatureModel;
use Perfume\Project\ProjectStore;
use Perfume\Project\Report;
use Perfume\Solver\Solver;

$failures = [];
$passes = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures, &$passes): void {
    if ($ok) {
        $passes++;
        echo "  ✅ {$name}\n";
    } else {
        $failures[] = $name . ($detail !== '' ? "（{$detail}）" : '');
        echo "  ❌ {$name} {$detail}\n";
    }
};

echo "═══ 1. 评语解析器 ═══\n";
$interp = new RuleBasedInterpreter();

$r = $interp->interpret('前调太冲，橘子皮味刺鼻，像削下来的橙皮水。');
$map = [];
foreach ($r->directives as $d) {
    $map[$d['metric']] = $d['delta'];
}
$check('“前调太冲/橘子皮”→ sharp 下调', isset($map['sharp']) && $map['sharp'] < 0, json_encode($map, JSON_UNESCAPED_UNICODE));
$check('  → 柑橘调保留性上调', isset($map['acc_citrus']) && $map['acc_citrus'] > 0);
$check('  → 证据片段非空', count($r->evidence) >= 2);
$check('  → 引擎标识 rule-lexicon-v2', $r->engine === 'rule-lexicon-v2');

$r = $interp->interpret('木香偏干，像铅笔屑和干木头，希望润一点、带点檀香奶香。');
$map = [];
foreach ($r->directives as $d) {
    $map[$d['metric']] = $d['delta'];
}
$check('“木香偏干/铅笔屑”→ 干木下调', ($map['acc_woody_dry'] ?? 0) < 0);
$check('  → 润木上调', ($map['acc_woody_cream'] ?? 0) > 0);
$check('  → 圆润度上调', ($map['creaminess'] ?? 0) > 0);

$r = $interp->interpret('留香还是不够，下午就没味道了，尾调太薄。');
$map = [];
foreach ($r->directives as $d) {
    $map[$d['metric']] = $d['delta'];
}
$check('“留香还是不够”（含插入语）→ 挥发指数下调', ($map['vol_index'] ?? 0) < 0);
$check('  → 后调强度上调（多条证据取最强不叠加过冲）', ($map['base_strength'] ?? 0) > 0 && $map['base_strength'] <= 0.2);

$r = $interp->interpret('成本还是太高，客户预算砍了两成。');
$map = [];
foreach ($r->directives as $d) {
    $map[$d['metric']] = $d['delta'];
}
$check('“成本还是太高/预算”→ formula_cost 负增量且权重高',
    isset($map['formula_cost']) && $map['formula_cost'] < 0, json_encode($map));

$r = $interp->interpret('花香不够，而且太甜了，有点腻。');
$map = [];
foreach ($r->directives as $d) {
    $map[$d['metric']] = $d['delta'];
}
$check('“花香不够”→ 花香上调', ($map['acc_floral'] ?? 0) > 0);
$check('“太甜/腻”→ 甜香下调', ($map['acc_sweet'] ?? 0) < 0);

$r = $interp->interpret('这轮前调柔和多了，满意；木香也保持住，别动。');
$check('表扬句被识别并给出锁定线索', count($r->praise) >= 1, json_encode($r->praise, JSON_UNESCAPED_UNICODE));

$r = $interp->interpret('');
$check('空评语不产生指令并告警', count($r->directives) === 0 && count($r->warnings) === 1);
$r = $interp->interpret('今天车间天气不错，设备运转正常。');
$check('无关评语给出未命中告警', count($r->directives) === 0 && count($r->warnings) === 1);

echo "\n═══ 2. 求解器硬约束与锁定 ═══\n";
$fm = new FeatureModel();
$materials = $fm->materials();
$edp = Catalog::category('edp');
$seed = Catalog::preset('seed_natural');
$x0 = [];
foreach ($seed['shares_pct'] as $id => $pct) {
    $x0[$id] = $pct / 100.0;
}
$x0Aligned = $fm->alignedX($x0);
$v0Metrics = $fm->evaluate($x0);

$neutralGoals = [];
foreach (FeatureModel::METRICS as $key => $meta) {
    if ($key === 'formula_cost') {
        continue;
    }
    $neutralGoals[] = ['metric' => $key, 'target' => $v0Metrics[$key], 'weight' => 2.0, 'scale' => $meta['scale']];
}

$solver = new Solver();
$req = [
    'materials' => $materials, 'coefs' => $fm->coefs(), 'category' => $edp,
    'policy' => 'avoid', 'goals' => $neutralGoals, 'locks' => [],
    'x0' => $x0Aligned, 'cost_lambda' => 1.0, 'seed' => 12345,
    'max_sweeps' => 80, 'restarts' => 2, 'golden_iters' => 18,
];
$res1 = $solver->solve($req);
$res2 = $solver->solve($req);
$check('同一种子两次求解结果完全一致（可复现）', $res1['x'] === $res2['x']);
$check('avoid 求解可行且无硬约束违反', $res1['feasible'] && empty($res1['violations']), json_encode($res1['violations']));

$xById = [];
foreach ($materials as $i => $m) {
    $xById[$m['id']] = $res1['x'][$i];
}
$snap = Report::snapshot($fm, $xById, $edp, 'avoid');
$check('求解后份额合计=100%', abs($snap['sum_pct'] - 100.0) < 1e-6, "sum={$snap['sum_pct']}");
$check('所有原料满足 EDP 类别限量', $snap['cap_ok'], json_encode($snap['cap_violations'], JSON_UNESCAPED_UNICODE));
$check('avoid 策略下致敏声明数为 0', $snap['declaration_count'] === 0,
    implode(';', array_map(static fn($d) => $d['name'] . '=' . $d['finished_pct'], $snap['declarations'])));

// 锁定冲突测试：目标想把 sharp 推高，但 sharp 被硬锁定在 V0 值附近
$lockSharp = ['metric' => 'sharp', 'value' => $v0Metrics['sharp'], 'tol' => 0.03];
$conflictGoals = $neutralGoals;
$conflictGoals[] = ['metric' => 'sharp', 'target' => $v0Metrics['sharp'] + 0.30, 'weight' => 12.0, 'scale' => 0.10];
$reqLock = $req;
$reqLock['goals'] = $conflictGoals;
$reqLock['locks'] = [$lockSharp];
$reqLock['seed'] = 999;
$resLock = $solver->solve($reqLock);
$xLock = [];
foreach ($materials as $i => $m) {
    $xLock[$m['id']] = $resLock['x'][$i];
}
$mLock = $fm->evaluate($xLock);
$lockHeld = $resLock['feasible'] && empty($resLock['violations'])
    && abs($mLock['sharp'] - $v0Metrics['sharp']) <= 0.03 + 1e-6;
$check('锁定维度在强冲突目标下仍落在硬容差内', $lockHeld,
    sprintf('feasible=%s lock=%.4f actual=%.4f violations=%s',
        $resLock['feasible'] ? '1' : '0', $v0Metrics['sharp'], $mLock['sharp'],
        json_encode($resLock['violations'], JSON_UNESCAPED_UNICODE)));

echo "\n═══ 3. 产品类别差异（洗发水淋洗类） ═══\n";
$shampoo = Catalog::category('shampoo');
$check('淋洗类阈值高于停留类（0.01 > 0.001）', $shampoo['decl_threshold_pct'] > $edp['decl_threshold_pct']);
$check('洗发水香精添加量低于 EDP（0.8 < 18）', $shampoo['dose'] < $edp['dose']);

// 构造一个满足洗发水限量的起点（香豆素限 2%，把 V0 的 2.5% 裁到 2%，余量给载体）
$xShampoo = $x0;
$xShampoo['M43'] = 0.02;
$xShampoo['M99'] = ($xShampoo['M99'] ?? 0) + 0.005;
$resSh = $solver->solve([
    'materials' => $materials, 'coefs' => $fm->coefs(), 'category' => $shampoo,
    'policy' => 'avoid', 'goals' => $neutralGoals, 'locks' => [],
    'x0' => $fm->alignedX($xShampoo), 'cost_lambda' => 1.0, 'seed' => 777,
    'max_sweeps' => 80, 'restarts' => 2, 'golden_iters' => 18,
]);
$xShById = [];
foreach ($materials as $i => $m) {
    $xShById[$m['id']] = $resSh['x'][$i];
}
$snapSh = Report::snapshot($fm, $xShById, $shampoo, 'avoid');
$check('洗发水类别下求解可行且限量全通过', $resSh['feasible'] && $snapSh['cap_ok'], json_encode($snapSh['cap_violations'], JSON_UNESCAPED_UNICODE));
$check('洗发水 avoid 同样零声明（阈值更宽）', $snapSh['declaration_count'] === 0);

echo "\n═══ 4. 存储往返 ═══\n";
$tmpDir = sys_get_temp_dir() . '/perfume-selftest-' . bin2hex(random_bytes(4));
$store = new ProjectStore($tmpDir);
$pid = $store->newId();
$project = ['id' => $pid, 'name' => '自测项目', 'category' => 'edp', 'policy' => 'avoid',
    'created_at' => date('c'), 'updated_at' => date('c'), 'formula' => $x0, 'locks' => [], 'rounds' => [],
    'current_report' => null];
$store->save($project);
$loaded = $store->get($pid);
$check('项目保存后可读取且内容一致', $loaded !== null && $loaded['name'] === '自测项目' && count($store->all()) === 1);
$check('路径穿越 id 被净化', str_contains($store->path('../../etc/passwd'), $tmpDir));
$check('删除项目成功', $store->delete($pid) && $store->get($pid) === null);
@array_map('unlink', glob($tmpDir . '/*.json') ?: []);
@rmdir($tmpDir);

echo "\n════════════════════════════════════════\n";
if ($failures) {
    echo "❌ 自测失败 " . count($failures) . " 项，通过 {$passes} 项：\n";
    foreach ($failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
echo "✅ 自测全部通过（{$passes} 项检查）。\n";
exit(0);
