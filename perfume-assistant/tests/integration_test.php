<?php

declare(strict_types=1);

require __DIR__ . '/../autoload.php';

use PerfumeAssistant\Engine\IterationSession;
use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Model\IngredientLibrary;
use PerfumeAssistant\Nlp\RuleBasedCommentParser;
use PerfumeAssistant\Solver\FormulaOptimizer;
use PerfumeAssistant\Solver\LpSolver;

$failures = 0;
function check(string $name, bool $cond, string $detail = ''): void
{
    global $failures;
    if ($cond) {
        echo "  PASS  {$name}\n";
    } else {
        $failures++;
        echo "  FAIL  {$name}  {$detail}\n";
    }
}

$lib = IngredientLibrary::load(__DIR__ . '/../data/ingredients.json', __DIR__ . '/../data/regulations.json');
$initData = json_decode((string)file_get_contents(__DIR__ . '/../data/initial_formula.json'), true, 512, JSON_THROW_ON_ERROR);
$pct = [];
foreach ($initData['blend'] as $row) {
    $pct[$row['ingredient_id']] = (float)$row['pct'];
}

function newSession(IngredientLibrary $lib, array $pct, string $category): IterationSession
{
    return new IterationSession(
        $lib,
        new RuleBasedCommentParser(),
        new FormulaOptimizer($lib, new LpSolver()),
        $category,
        new Formula($pct),
    );
}

echo "== A. 解析器测试 ==\n";
$parser = new RuleBasedCommentParser();
$p = $parser->parse('前调太冲, 木香偏干, 留香不够, 客户希望尽量不声明致敏成分');
$targets = array_map(fn($i) => $i->target, $p->intents);
check('解析: 头香意图', in_array('topShare', $targets, true));
check('解析: 留香意图', in_array('tenacity', $targets, true));
check('解析: 标签意图', in_array('label', $targets, true));
$top = $p->byType('global')[0] ?? null;
check('解析: 前调太冲=减弱', $top !== null && $top->direction === 'decrease');

$p2 = $parser->parse('柑橘调可以再收一收');
$citrus = null;
foreach ($p2->intents as $i) {
    if ($i->target === 'citrus') {
        $citrus = $i;
    }
}
check('解析: 收一收=减弱(回归bug)', $citrus !== null && $citrus->direction === 'decrease', $citrus?->direction ?? 'null');

$p3 = $parser->parse('前调现在合适, 但麝香骨架有点单薄');
$hasTop = false;
foreach ($p3->intents as $i) {
    if ($i->target === 'topShare') {
        $hasTop = true;
    }
}
check('解析: 满意表述不生成头香指令(回归bug)', !$hasTop);
check('解析: 单薄仍生成麝香意图', $p3->hasTarget('musk'));

echo "\n== B. 配方硬约束不变量(香水类, 三轮) ==\n";
$session = newSession($lib, $pct, 'fine_fragrance');
$comments = [
    '前调太冲, 木香偏干, 留香不够',
    '花香稍微弱了一点, 柑橘调可以再收一收, 成本有点贵',
    '麝香骨架有点单薄, 留香再加强一点点, 成本继续压',
];
$records = [];
foreach ($comments as $c) {
    $records[] = $session->submitComment($c);
}

foreach ($records as $idx => $rec) {
    $round = $idx + 1;
    $f = $rec->formulaAfter;
    check("R{$round} 可行", $f !== null);
    if ($f === null) {
        continue;
    }
    // 归一化
    check("R{$round} 配比合计=100", abs($f->total() - 100.0) < 1e-4, "total={$f->total()}");

    // 法规限量
    $violation = null;
    foreach ($f->percentages() as $id => $v) {
        $limit = $lib->get($id)->limitFor('fine_fragrance');
        if ($limit !== null && $v > $limit + 1e-6) {
            $violation = "{$id}={$v} > limit={$limit}";
            break;
        }
    }
    check("R{$round} 全部原料符合法规限量", $violation === null, $violation ?? '');

    // 致敏法定硬顶(硬顶是法定限量, 高于声明阈值)
    $capViolation = null;
    foreach ($f->allergenLoads($lib) as $a => $load) {
        $cap = $lib->allergenLegalCap('fine_fragrance', $a);
        if ($load > $cap + 1e-6) {
            $capViolation = "{$a}={$load} > legalcap={$cap}";
            break;
        }
    }
    check("R{$round} 致敏物不超法定限量", $capViolation === null, $capViolation ?? '');
}

echo "\n== C. 多轮收敛不变量 ==\n";
// 留香单调不降
$tenacities = array_map(fn($r) => $r->formulaAfter->tenacityIndex($lib), $records);
$mono = true;
for ($i = 1; $i < count($tenacities); $i++) {
    if ($tenacities[$i] < $tenacities[$i - 1] - 1e-6) {
        $mono = false;
    }
}
check('留香指数单调不降', $mono, json_encode(array_map(fn($v) => round($v, 2), $tenacities)));

// 满意锁定: R2 锁定且 R3 未点名的香调不得漂移(musk 在 R3 被"麝香单薄"点名, 应被释放)
$r3Mentioned = array_map(fn($i) => $i->target, $records[2]->parsed->byType('family'));
$r2Locked = $records[1]->lockedFamilies;
$r2Profile = $records[1]->formulaAfter->noteProfile($lib->families(), $lib);
$r3Profile = $records[2]->formulaAfter->noteProfile($lib->families(), $lib);
$driftOk = true;
$driftDetail = '';
$checked = [];
foreach ($r2Locked as $family) {
    if (in_array($family, $r3Mentioned, true)) {
        continue; // 本轮点名的香调允许调整
    }
    $checked[] = $family;
    $drift = abs($r2Profile[$family] - $r3Profile[$family]);
    if ($drift > 0.005) { // P4 锁定容差 1e-4 + cleanNoise 再归一的余量
        $driftOk = false;
        $driftDetail .= "{$family}: {$r2Profile[$family]} -> {$r3Profile[$family]}; ";
    }
}
check('R2 满意且 R3 未点名的香调不被改坏', $driftOk && count($checked) > 0, $driftDetail ?: 'checked=' . implode(',', $checked));
check('被点名的 musk 已从 R3 锁定集释放', !in_array('musk', $records[2]->lockedFamilies, true));

// 成本: R3 明确要求压成本, 应低于 R2
$costR2 = $records[1]->formulaAfter->costPerKg($lib);
$costR3 = $records[2]->formulaAfter->costPerKg($lib);
check('R3 压成本后成本下降', $costR3 < $costR2, "R2={$costR2} R3={$costR3}");

echo "\n== D. 紧约束类别(驻留护肤)的声明回退路径 ==\n";
// leave_on 阈值换算到香精内部 = 1% / 1%剂量 = 100%, 实际很宽松; 改用淋洗类 0.5% 剂量 => 阈值 2%
// 构造一个注定压不下去的场景: 限定原料库子集(通过直接验证贪心回退)
$session2 = newSession($lib, $pct, 'rinse_off');
$rec1 = $session2->submitComment('留香不够, 前调太冲');
check('淋洗类首轮可行', $rec1->formulaAfter !== null);
if ($rec1->formulaAfter !== null) {
    $loads = $rec1->formulaAfter->allergenLoads($lib);
    $allWithinHardCap = true;
    foreach ($loads as $a => $load) {
        if ($load > $lib->allergenLegalCap('rinse_off', $a) + 1e-6) {
            $allWithinHardCap = false;
        }
    }
    check('淋洗类致敏物全部在法定限量内', $allWithinHardCap);
    check('淋洗类法定限量比香水类宽(验证剂量换算)', $lib->allergenLegalCap('rinse_off', 'AL-lim') > $lib->allergenLegalCap('fine_fragrance', 'AL-lim'));
}

echo "\n== E. 不可行问题可被检测 ==\n";
// 手工构造不可行 LP: x<=3 且 x>=5
$r = (new LpSolver())->solve([1.0], [
    ['coeffs' => [1.0], 'op' => '>=', 'rhs' => 5.0],
], [0.0], [3.0], 'min');
check('不可行 LP 返回 infeasible', !$r->feasible && $r->status === 'infeasible', $r->status);

echo "\n== F. 致敏压制的取舍语义(免声明 vs 保留声明两条路径) ==\n";

// F1. 免声明路径: 压制几乎不牺牲画像 -> 接受安全线
$miniLib = IngredientLibrary::load('/tmp/perfume_test/mini_ingredients.json', '/tmp/perfume_test/mini_reg.json');
$miniRef = new Formula(['A' => 30.0, 'B' => 40.0, 'C' => 30.0]);
$miniSession = new IterationSession(
    $miniLib, new RuleBasedCommentParser(),
    new FormulaOptimizer($miniLib, new LpSolver()), 'fine_fragrance', $miniRef,
);
$miniRec = $miniSession->submitComment('柑橘调加强, 客户希望尽量不声明致敏成分');
$load = $miniRec->formulaAfter->allergenLoads($miniLib)['AL-lim'] ?? 0.0;
$safeLine = $miniLib->allergenCapInFragrance('fine_fragrance', 'AL-lim') * 0.95;
check('F1 免声明: 负载压到安全线以下', $load <= $safeLine + 1e-6, "load={$load} safe={$safeLine}");
check('F1 免声明: 配方仍归一', abs($miniRec->formulaAfter->total() - 100.0) < 1e-4);

// F2. 保留声明路径: 唯一优质料含致敏物, 压制会显著牺牲画像 -> 回退法定顶并声明
$mini2Lib = IngredientLibrary::load('/tmp/perfume_test/mini2_ingredients.json', '/tmp/perfume_test/mini2_reg.json');
$mini2Ref = new Formula(['F1' => 60.0, 'W1' => 40.0]);
$mini2Session = new IterationSession(
    $mini2Lib, new RuleBasedCommentParser(),
    new FormulaOptimizer($mini2Lib, new LpSolver()), 'fine_fragrance', $mini2Ref,
);
$mini2Rec = $mini2Session->submitComment('花香调加强, 客户希望尽量不声明致敏成分');
$fallbackTrace = false;
foreach ($mini2Rec->outcome->allergenTrace as $t) {
    if (str_contains($t, '仍需声明')) {
        $fallbackTrace = true;
    }
}
check('F2 保留声明: trace 识别出压制代价过大并回退', $fallbackTrace);
$load2 = $mini2Rec->formulaAfter->allergenLoads($mini2Lib)['AL-cit'] ?? 0.0;
$thr2 = $mini2Lib->allergenCapInFragrance('fine_fragrance', 'AL-cit');
$legal2 = $mini2Lib->allergenLegalCap('fine_fragrance', 'AL-cit');
check('F2 保留声明: 负载高于声明线但不超法定限量', $load2 > $thr2 && $load2 <= $legal2 * (1 + 1e-4) + 1e-6, "load={$load2} thr={$thr2} legal={$legal2}");
// 回退保住的花香画像应明显优于强行免声明的情形
check('F2 保留声明: 花香目标得到更好保留', ($mini2Rec->outcome->achievedProfile['floral'] ?? 0.0) > 0.2);

echo $failures === 0 ? "\n全部集成测试通过\n" : "\n有 {$failures} 项失败\n";
exit($failures === 0 ? 0 : 1);
