<?php
declare(strict_types=1);

namespace Perfume\Project;

use Perfume\Comment\InterpreterInterface;
use Perfume\Comment\LlmInterpreter;
use Perfume\Comment\RuleBasedInterpreter;
use Perfume\Data\Catalog;
use Perfume\FeatureModel;
use Perfume\Solver\Solver;

/**
 * 迭代编排：评语解析 → 目标/锁定构建 → 约束求解 → 报告 → 状态持久化。
 * 一个项目 = 一条多轮收敛的配方演化轨迹；每轮保留前后配方与完整解释。
 */
final class IterationService
{
    private ?InterpreterInterface $interpreter;

    public function __construct(
        private readonly ProjectStore $store,
        ?InterpreterInterface $interpreter = null,
    ) {
        $this->interpreter = $interpreter; // null = 自动选择（配置了 LLM 则用，失败回退规则）
    }

    public function store(): ProjectStore
    {
        return $this->store;
    }

    public function createProject(string $name, string $categoryId, string $policy, string $seedId): array
    {
        $category = Catalog::category($categoryId); // 校验类别
        if (!in_array($policy, ['avoid', 'minimize', 'allow'], true)) {
            $policy = 'avoid';
        }
        $seed = Catalog::preset($seedId);

        $formula = [];
        $sum = 0.0;
        foreach ($seed['shares_pct'] as $matId => $pct) {
            $formula[$matId] = (float) $pct / 100.0;
            $sum += (float) $pct;
        }
        if (abs($sum - 100.0) > 0.01) {
            throw new \RuntimeException("初始配方份额合计为 {$sum}%，应为 100%");
        }

        $id = $this->store->newId();
        $now = date('c');
        $project = [
            'id' => $id,
            'name' => trim($name) !== '' ? trim($name) : $seed['name'],
            'category' => $categoryId,
            'policy' => $policy,
            'seed_id' => $seedId,
            'seed_name' => $seed['name'],
            'seed_story' => $seed['story'],
            'created_at' => $now,
            'updated_at' => $now,
            'formula' => $formula,
            'locks' => [],
            'rounds' => [],
            'current_report' => null,
        ];

        $fm = new FeatureModel();
        $project['current_report'] = Report::snapshot($fm, $formula, $category, $policy);
        $this->store->save($project);
        return $project;
    }

    public function get(string $id): ?array
    {
        return $this->store->get($id);
    }

    public function listProjects(): array
    {
        return $this->store->all();
    }

    public function delete(string $id): bool
    {
        return $this->store->delete($id);
    }

    /**
     * 执行一轮迭代并持久化。
     * @return array{project:array,round:array}
     */
    public function iterate(string $projectId, string $comment, ?string $policyOverride = null): array
    {
        $project = $this->store->get($projectId);
        if ($project === null) {
            throw new \InvalidArgumentException("项目不存在: {$projectId}");
        }
        if (trim($comment) === '') {
            throw new \InvalidArgumentException('评语不能为空');
        }
        $policy = $policyOverride ?? ($project['policy'] ?? 'avoid');
        if (!in_array($policy, ['avoid', 'minimize', 'allow'], true)) {
            $policy = $project['policy'] ?? 'avoid';
        }

        $round = $this->buildRound($project, $comment, $policy);

        $project['rounds'][] = $round;
        $project['formula'] = $round['after_formula'];
        $project['policy'] = $policy;
        $project['current_report'] = $round['after'];
        $this->store->save($project);

        return ['project' => $project, 'round' => $round];
    }

    /**
     * 只试算不落库（用于同一评语下不同声明策略的 what-if 对比）。
     */
    public function preview(string $projectId, string $comment, string $policy): array
    {
        $project = $this->store->get($projectId);
        if ($project === null) {
            throw new \InvalidArgumentException("项目不存在: {$projectId}");
        }
        return $this->buildRound($project, $comment, $policy);
    }

    /**
     * 从任意项目快照试算（不读库、不落库），便于用历史状态做策略对比。
     * opts 可注入 what-if 情景：cost_lambda（成本线性权重）、
     * cost_target_delta（成本目标位移 元/kg）、cost_weight。
     */
    public function previewProject(array $project, string $comment, string $policy, array $opts = []): array
    {
        return $this->buildRound($project, $comment, $policy, $opts);
    }

    /**
     * 设置锁定维度：以当前配方的指标值为锁定基准（满意即冻结该方面）。
     * @param array<int,string> $metricKeys
     */
    public function setLocks(string $projectId, array $metricKeys): array
    {
        $project = $this->store->get($projectId);
        if ($project === null) {
            throw new \InvalidArgumentException("项目不存在: {$projectId}");
        }
        $fm = new FeatureModel();
        $metrics = $fm->evaluate($project['formula']);
        $locks = [];
        $since = count($project['rounds']);
        foreach ($metricKeys as $key) {
            $key = (string) $key;
            if (!isset(FeatureModel::METRICS[$key]) || $key === 'formula_cost') {
                continue;
            }
            $locks[] = [
                'metric' => $key,
                'label' => FeatureModel::label($key),
                'value' => round($metrics[$key], 5),
                'tol' => FeatureModel::METRICS[$key]['tol'],
                'since_round' => $since,
            ];
        }
        $project['locks'] = $locks;
        $this->store->save($project);
        return $project;
    }

    /**
     * 核心：解析评语 → 构建目标/约束 → 求解 → 报告。
     *
     * @param array $opts what-if 情景选项（见 previewProject）
     */
    private function buildRound(array $project, string $comment, string $policy, array $opts = []): array
    {
        $fm = new FeatureModel();
        $materials = $fm->materials();
        $category = Catalog::category($project['category']);
        $beforeX = $project['formula'];
        $beforeSnap = Report::snapshot($fm, $beforeX, $category, $policy);

        $interpretation = $this->interpret($comment, [
            'metrics' => $beforeSnap['metrics'],
            'project' => ['name' => $project['name'], 'category' => $project['category']],
        ]);

        $lockMap = [];
        foreach ($project['locks'] as $lock) {
            $lockMap[$lock['metric']] = $lock;
        }

        // 目标 1：所有指标先锚定上一轮实测值——未被评语提及的方面默认保持，
        // 这是“上一轮满意的方面不能被改坏”的第一层保护（软保持，权重足以抵抗
        // 单轮指令的过冲；明确满意的维度另加锁定硬约束）。
        $goals = [];
        foreach (FeatureModel::METRICS as $key => $meta) {
            $goals[] = [
                'metric' => $key,
                'target' => $beforeSnap['metrics'][$key],
                'weight' => 1.1,
                'scale' => $meta['scale'],
            ];
        }

        // 目标 2：评语指令带来的位移目标（高权重）
        $costBoost = false;
        $effects = [];
        $effectIndex = [];
        foreach ($interpretation->directives as $d) {
            $key = $d['metric'];
            if (!isset(FeatureModel::METRICS[$key])) {
                continue;
            }
            $target = $beforeSnap['metrics'][$key] + (float) $d['delta'];
            $goals[] = [
                'metric' => $key,
                'target' => $target,
                'weight' => (float) ($d['weight'] ?? 4.0),
                'scale' => FeatureModel::METRICS[$key]['scale'],
            ];
            if ($key === 'formula_cost') {
                $costBoost = true;
            }
            $effects[] = [
                'metric' => $key,
                'label' => FeatureModel::label($key),
                'before' => $beforeSnap['metrics'][$key],
                'target' => round($target, 4),
                'after' => null,
                'locked' => isset($lockMap[$key]),
                'directed' => true,
                'delta_requested' => (float) $d['delta'],
            ];
            $effectIndex[$key] = count($effects) - 1;
        }

        // what-if 情景注入：额外的强成本目标（策略对比用）
        if (isset($opts['cost_target_delta'])) {
            $costDelta = (float) $opts['cost_target_delta'];
            $costTarget = $beforeSnap['metrics']['formula_cost'] + $costDelta;
            $goals[] = [
                'metric' => 'formula_cost',
                'target' => $costTarget,
                'weight' => (float) ($opts['cost_weight'] ?? 6.0),
                'scale' => FeatureModel::METRICS['formula_cost']['scale'],
            ];
            $costBoost = true;
            $effects[] = [
                'metric' => 'formula_cost',
                'label' => FeatureModel::label('formula_cost'),
                'before' => $beforeSnap['metrics']['formula_cost'],
                'target' => round($costTarget, 1),
                'after' => null,
                'locked' => false,
                'directed' => true,
                'delta_requested' => $costDelta,
            ];
            $effectIndex['formula_cost'] = count($effects) - 1;
        }

        // 目标 3：已锁定维度的冻结目标（高权重软目标 + 求解器内硬区间约束）
        foreach ($project['locks'] as $lock) {
            $key = $lock['metric'];
            $goals[] = [
                'metric' => $key,
                'target' => (float) $lock['value'],
                'weight' => 7.0,
                'scale' => FeatureModel::METRICS[$key]['scale'],
            ];
            if (!isset($effectIndex[$key])) {
                $effects[] = [
                    'metric' => $key,
                    'label' => $lock['label'] ?? FeatureModel::label($key),
                    'before' => $beforeSnap['metrics'][$key],
                    'target' => (float) $lock['value'],
                    'after' => null,
                    'locked' => true,
                    'directed' => false,
                    'delta_requested' => 0.0,
                ];
                $effectIndex[$key] = count($effects) - 1;
            }
        }

        $solverCfg = perfume_config('solver', []);
        $seed = ((int) perfume_config('solver.seed_base', 20261205)
            + (int) sprintf('%u', crc32($project['id']))
            + (count($project['rounds']) + 1) * 104729) & 0x7fffffff;

        $request = [
            'materials' => $materials,
            'coefs' => $fm->coefs(),
            'category' => $category,
            'policy' => $policy,
            'goals' => $goals,
            'locks' => $project['locks'],
            'x0' => $fm->alignedX($beforeX),
            'cost_lambda' => isset($opts['cost_lambda'])
                ? (float) $opts['cost_lambda']
                : ($costBoost ? 3.2 : 1.0),
            'safety_margin' => (float) ($solverCfg['safety_margin'] ?? 0.9),
            'max_sweeps' => (int) ($solverCfg['max_sweeps'] ?? 120),
            'restarts' => (int) ($solverCfg['restarts'] ?? 3),
            'golden_iters' => (int) ($solverCfg['golden_iters'] ?? 22),
            'seed' => $seed,
        ];

        $solver = new Solver();
        $result = $solver->solve($request);

        $afterX = [];
        foreach ($fm->materials() as $i => $m) {
            $afterX[$m['id']] = (float) $result['x'][$i];
        }
        $afterSnap = Report::snapshot($fm, $afterX, $category, $policy);

        foreach ($effects as $idx => $e) {
            $effects[$idx]['after'] = $afterSnap['metrics'][$e['metric']] ?? null;
        }

        return [
            'no' => count($project['rounds']) + 1,
            'comment' => $comment,
            'created_at' => date('c'),
            'engine' => $interpretation->engine,
            'interpretation' => $interpretation->toArray(),
            'policy' => $policy,
            'locks_active' => array_values($project['locks']),
            'cost_boost' => $costBoost,
            'goals_count' => count($goals),
            'solver' => [
                'objective' => round($result['objective'], 4),
                'feasible' => $result['feasible'],
                'violations' => $result['violations'],
                'sweeps' => $result['sweeps'],
                'starts' => $result['starts'],
                'pairEvals' => $result['pairEvals'],
                'seed' => $seed,
            ],
            'before' => $beforeSnap,
            'after' => $afterSnap,
            'after_formula' => $afterX,
            'diff' => Report::diff($beforeX, $afterX),
            'substitutions' => Report::substitutions($beforeX, $afterX),
            'directive_effects' => $effects,
        ];
    }

    /**
     * 评语解析：显式注入的解释器优先；否则尝试 LLM，失败回退规则引擎。
     */
    private function interpret(string $comment, array $context): \Perfume\Comment\Interpretation
    {
        if ($this->interpreter !== null) {
            return $this->interpreter->interpret($comment, $context);
        }
        if (LlmInterpreter::configured()) {
            try {
                $llm = new LlmInterpreter((array) perfume_config('llm', []));
                return $llm->interpret($comment, $context);
            } catch (\Throwable $e) {
                $rule = new RuleBasedInterpreter();
                $base = $rule->interpret($comment, $context);
                return new \Perfume\Comment\Interpretation(
                    'rule-lexicon-v1（LLM 不可用已回退：' . mb_substr($e->getMessage(), 0, 120) . '）',
                    $base->raw,
                    $base->directives,
                    $base->evidence,
                    $base->praise,
                    array_merge($base->warnings, ['LLM 调用失败，使用本地规则引擎解析。'])
                );
            }
        }
        return (new RuleBasedInterpreter())->interpret($comment, $context);
    }
}
