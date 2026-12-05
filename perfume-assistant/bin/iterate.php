<?php

declare(strict_types=1);

require __DIR__ . '/../autoload.php';

use PerfumeAssistant\Engine\IterationSession;
use PerfumeAssistant\Model\Formula;
use PerfumeAssistant\Model\IngredientLibrary;
use PerfumeAssistant\Nlp\RuleBasedCommentParser;
use PerfumeAssistant\Report\RoundReporter;
use PerfumeAssistant\Solver\FormulaOptimizer;
use PerfumeAssistant\Solver\LpSolver;

$dataDir = __DIR__ . '/../data';
$library = IngredientLibrary::load($dataDir . '/ingredients.json', $dataDir . '/regulations.json');
$initialData = json_decode((string)file_get_contents($dataDir . '/initial_formula.json'), true, 512, JSON_THROW_ON_ERROR);

$pct = [];
foreach ($initialData['blend'] as $row) {
    $pct[$row['ingredient_id']] = (float)$row['pct'];
}
$initial = new Formula($pct, 'V0');
$category = $initialData['category'];

$session = new IterationSession(
    library: $library,
    parser: new RuleBasedCommentParser(),
    optimizer: new FormulaOptimizer($library, new LpSolver()),
    category: $category,
    initialFormula: $initial,
);
$reporter = new RoundReporter($library, $category);

// 三轮典型评香评语(覆盖: 头香/质感/留香/标签/成本/香调量感, 且后两轮验证"满意不破坏")
$comments = [
    '前调太冲, 木香偏干, 留香不够, 客户希望尽量不声明致敏成分',
    '花香稍微弱了一点, 柑橘调可以再收一收, 成本有点贵',
    '前调现在合适, 但麝香骨架有点单薄, 留香再加强一点点, 成本继续压',
];

$line = str_repeat('=', 78);

echo $line . "\n";
echo "项目: {$initialData['project']}  |  类别: {$library->categoryName($category)}\n";
echo "初始配方: {$initialData['formula_version']}  原料数: " . count($initial->percentages()) . "\n";
echo $line . "\n";

foreach ($comments as $comment) {
    $record = $session->submitComment($comment);
    $summary = $reporter->roundSummary($record);
    renderRound($summary, $reporter, $library, $line);
}

echo $line . "\n";
echo "全会话收敛轨迹\n";
echo $line . "\n";
$trace = $reporter->sessionTrace($session);
printf("最终版本: %s | 锁定香调: %s\n", $trace['final_version'], implode('、', $trace['satisfied_families']) ?: '无');
echo str_pad('轮次', 8) . str_pad('留香指数', 12) . str_pad('头香占比%', 12) . str_pad('成本元/kg', 12) . "需声明致敏物\n";
foreach ($trace['rounds'] as $r) {
    if (!$r['feasible']) {
        echo "R{$r['round']} 不可行\n";
        continue;
    }
    printf(
        "V%-7d %-12s %-12s %-12s %d\n",
        $r['round'], $r['tenacity'], $r['top_share_pct'], $r['cost'], $r['declared_allergens'],
    );
}

echo "\n完成。\n";

/**
 * @param array<string, mixed> $s
 */
function renderRound(array $s, RoundReporter $reporter, IngredientLibrary $library, string $line): void
{
    echo "\n" . $line . "\n";
    echo "第 {$s['round']} 轮评语: 「{$s['comment']}」\n";
    echo $line . "\n";

    echo "解析出的调整意图:\n";
    foreach ($s['intents'] as $i) {
        $target = $i['target'] ?? '-';
        if (in_array($i['type'], ['family', 'quality'], true)) {
            $target = $i['type'] === 'family' ? $library->familyZh($target) : $target;
        }
        printf("  - [%s] %s | %s | 强度%.2f\n     %s\n", $i['type'], $target, $i['direction'], $i['magnitude'], $i['rationale']);
    }

    if (!$s['feasible']) {
        echo "!! 求解失败: {$s['reason']}\n";
        return;
    }

    echo "\n锁定香调(上轮满意且本轮未提及): " . (implode('、', array_map(fn($f) => $library->familyZh($f), $s['locked_families'])) ?: '无') . "\n";

    echo "\n香调目标生成:\n";
    foreach ($s['target_trace'] as $t) {
        echo "  - {$t}\n";
    }

    echo "\n致敏物标签策略(贪心免声明):\n";
    foreach ($s['allergen_trace'] as $t) {
        echo "  - {$t}\n";
    }

    $m = $s['metrics'];
    echo "\n关键指标变化:\n";
    printf(
        "  留香指数: %.2f -> %.2f | 头香占比: %.2f%% -> %.2f%% | 成本: %.1f -> %.1f 元/kg | 画像L1偏差: %.4f\n",
        $m['tenacity_before'], $m['tenacity_after'],
        $m['top_share_before_pct'], $m['top_share_after_pct'],
        $m['cost_before'], $m['cost_after'],
        $s['profile']['l1_deviation'],
    );

    echo "\n标签声明判定:\n";
    foreach ($s['labels'] as $r) {
        $flag = $r['must_declare'] ? '需声明' : '免声明';
        printf("  %-28s 负载 %7.4f%% / 阈值 %7.4f%%  [%s]\n", $r['allergen'], $r['load_pct'], $r['threshold_pct'], $flag);
    }

    echo "\n原料调整(替代逻辑):\n";
    foreach ($s['changes']['substitutions'] as $note) {
        echo "  - {$note}\n";
    }
    echo "  新增原料: " . (count($s['changes']['added']) ? implode('、', array_column($s['changes']['added'], 'name')) : '无') . "\n";
    echo "  移除原料: " . (count($s['changes']['removed']) ? implode('、', array_column($s['changes']['removed'], 'name')) : '无') . "\n";

    echo "\n新版配方(前 12 项):\n";
    echo str_pad('原料', 28) . str_pad('香调', 12) . str_pad('占比%', 10) . str_pad('元/kg', 10) . "属性\n";
    foreach (array_slice($s['formula'], 0, 12) as $r) {
        $tags = [];
        if ($r['natural']) {
            $tags[] = '天然';
        }
        if ($r['allergen']) {
            $tags[] = $r['allergen'];
        }
        printf("%-28s %-12s %-10.3f %-10d %s\n", $r['name'], $r['family'], $r['pct'], $r['cost_per_kg'], implode('/', $tags));
    }
    echo "  ... 共 " . count($s['formula']) . " 种原料, 配比合计 " . round(array_sum(array_column($s['formula'], 'pct')), 3) . "%\n";
}
