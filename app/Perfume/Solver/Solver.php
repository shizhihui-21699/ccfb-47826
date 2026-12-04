<?php
declare(strict_types=1);

namespace Perfume\Solver;

/**
 * 配方约束求解器（纯 PHP，无扩展依赖）。
 *
 * 数学形式：
 *   变量 x_i ∈ [0, cap_i]，Σ x_i = 1（x 为香精内份额分数）
 *   硬约束（线性）：
 *     - 原料按产品类别的法规限量：x_i ≤ limits[cat]/100（体现在变量上界）
 *     - avoid 策略下各致敏原成品浓度 Σ_i x_i·c_{Ai}·dose ≤ threshold·safety
 *     - 已锁定维度：|metric_k(x) - lockValue| ≤ tol（写成两条线性不等式）
 *   目标（凸）：
 *     Σ_g w_g·((m_g(x)-T_g)/scale_g)^2
 *     + λ_cost·cost(x)/COST_REF
 *     + λ_stab·Σ (x_i - x0_i)^2
 *     + minimize 策略下致敏超限的二次惩罚
 *
 * 算法：把“两原料间迁移 t”作为方向（所有零和方向都由成对迁移张成），
 * 对每一对做区间约束裁剪 + 凸函数黄金分割一维精确搜索；多轮扫描至无改进；
 * 不可行起点先做违反量最小化修复；再用确定性随机扰动多起点重启取最优。
 * 目标沿任意成对方向是凸二次/凸惩罚函数，故成对精确线搜索 + 扫描收敛到
 * 该凸问题的驻点（实际表现为稳定的近优解），且全过程确定性可复现。
 */
final class Solver
{
    private const COST_REF = 400.0;   // 成本归一化参考（元/kg）
    private const STAB_LAMBDA = 1.0;  // 相对上一轮配方的改动惩罚（温和）
    // minimize 策略：致敏物超过声明阈值的软惩罚（按超阈值倍数归一，二次+线性铰链，
    // 权重足以把解压到阈值以下；与 avoid 的硬约束区别是它允许在极端目标冲突时越线）
    private const DECL_W_Q = 120.0;
    private const DECL_W_L = 25.0;

    private int $pairEvals = 0;

    /**
     * @param array $req 见类文件头/ IterationService::buildSolverRequest
     * @return array{x:array<int,float>,objective:float,feasible:bool,violations:array<int,array>,sweeps:int,starts:int,pairEvals:int}
     */
    public function solve(array $req): array
    {
        $materials = $req['materials'];
        $coefs = $req['coefs'];
        $n = count($materials);
        $catId = $req['category']['id'] ?? 'edp';
        $dose = (float) $req['category']['dose'];
        $threshold = (float) $req['category']['decl_threshold_pct'];
        $safety = (float) ($req['safety_margin'] ?? 0.9);
        $policy = $req['policy'] ?? 'avoid';
        $goals = $req['goals'];
        $locks = $req['locks'] ?? [];
        $x0 = array_map('floatval', $req['x0']);
        if (count($x0) !== $n) {
            throw new \InvalidArgumentException('x0 长度与原料表不一致');
        }
        $costLambda = (float) ($req['cost_lambda'] ?? 1.0);
        $maxSweeps = (int) ($req['max_sweeps'] ?? 120);
        $restarts = (int) ($req['restarts'] ?? 3);
        $golden = (int) ($req['golden_iters'] ?? 22);
        $seed = (int) ($req['seed'] ?? 1);

        // 变量上界：类别法规限量（份额分数）
        $caps = [];
        $costs = [];
        foreach ($materials as $i => $m) {
            $limitPct = (float) ($m['limits'][$catId] ?? 100.0);
            $caps[$i] = min(1.0, $limitPct / 100.0);
            $costs[$i] = (float) $m['cost'];
        }

        // 硬线性约束 [{q: float[], b: float, tag: string}]，统一为 q·x ≤ b
        $hard = [];

        // 致敏原聚合约束（avoid 为硬约束；minimize/allow 仅在目标里惩罚/不处理）
        $allergenQs = []; // code => q vector
        if ($policy === 'avoid') {
            foreach ($this->allergenCodes($materials) as $code) {
                $q = array_fill(0, $n, 0.0);
                foreach ($materials as $i => $m) {
                    $c = (float) ($m['allergens'][$code] ?? 0.0);
                    if ($c > 0.0) {
                        $q[$i] = $c * $dose; // 成品中该致敏物百分数系数
                    }
                }
                $hard[] = ['q' => $q, 'b' => $threshold * $safety, 'tag' => 'allergen:' . $code];
                $allergenQs[$code] = $q;
            }
        } elseif ($policy === 'minimize') {
            foreach ($this->allergenCodes($materials) as $code) {
                $q = array_fill(0, $n, 0.0);
                foreach ($materials as $i => $m) {
                    $c = (float) ($m['allergens'][$code] ?? 0.0);
                    if ($c > 0.0) {
                        $q[$i] = $c * $dose;
                    }
                }
                $allergenQs[$code] = $q;
            }
        }

        // 锁定维度：指标值夹在 [value-tol, value+tol]
        foreach ($locks as $lock) {
            $metric = $lock['metric'];
            if (!isset($coefs[$metric])) {
                continue;
            }
            $c = array_map('floatval', $coefs[$metric]);
            $tol = max(1e-4, (float) ($lock['tol'] ?? 0.03));
            $v = (float) $lock['value'];
            $hard[] = ['q' => $c, 'b' => $v + $tol, 'tag' => 'lock-up:' . $metric];
            $hard[] = ['q' => array_map(static fn(float $v): float => -$v, $c), 'b' => -($v - $tol), 'tag' => 'lock-lo:' . $metric];
        }

        // 目标预处理
        $goalTerms = [];
        foreach ($goals as $g) {
            $metric = $g['metric'];
            if (!isset($coefs[$metric])) {
                continue;
            }
            $scale = max(1e-6, (float) $g['scale']);
            $w = (float) ($g['weight'] ?? 1.0);
            $goalTerms[] = [
                'c' => array_map('floatval', $coefs[$metric]),
                't' => (float) $g['target'],
                'w2' => $w / ($scale * $scale),
                'metric' => $metric,
            ];
        }

        $rng = new DeterministicRng($seed);
        $this->pairEvals = 0;

        $best = null;
        $bestF = INF;
        $totalSweeps = 0;
        $starts = 0;

        $startPoints = [$x0];
        for ($r = 1; $r <= $restarts; $r++) {
            $pert = $x0;
            // 随机可行（界内）成对迁移扰动
            for ($k = 0; $k < 50; $k++) {
                $i = $rng->int(0, $n - 1);
                $j = $rng->int(0, $n - 1);
                if ($i === $j) {
                    continue;
                }
                $lo = max(-$pert[$i], $pert[$j] - $caps[$j]);
                $hi = min($caps[$i] - $pert[$i], $pert[$j]);
                if ($hi <= $lo) {
                    continue;
                }
                $t = $lo + $rng->float() * ($hi - $lo);
                $pert[$i] += $t;
                $pert[$j] -= $t;
            }
            $startPoints[] = $pert;
        }

        foreach ($startPoints as $si => $start) {
            $starts++;
            $x = $start;

            // 不可行起点先修复（最小化硬约束违反量）
            $viol0 = $this->violation($x, $hard);
            if ($viol0 > 1e-10) {
                $x = $this->repair($x, $caps, $hard, 200, $golden);
            }

            [$x, $sweeps] = $this->descend(
                $x, $caps, $hard, $goalTerms, $costs, $x0, $costLambda,
                $allergenQs, $threshold, $policy, $maxSweeps, $golden, $rng, $si > 0
            );
            $totalSweeps += $sweeps;

            $violations = $this->hardViolations($x, $hard);
            $feasible = $this->violation($x, $hard) < 1e-8;
            $f = $this->objective($x, $goalTerms, $costs, $x0, $costLambda, $allergenQs, $threshold, $policy);

            // 优先可行解；同为可行取目标更小
            $candidate = ['x' => $x, 'f' => $f, 'feasible' => $feasible, 'violations' => $violations];
            if ($best === null
                || ($feasible && !$best['feasible'])
                || ($feasible === $best['feasible'] && $f < $bestF)) {
                $best = $candidate;
                $bestF = $f;
            }
        }

        // 最终再做一次修复兜底（数值误差）
        if (!$best['feasible']) {
            $best['x'] = $this->repair($best['x'], $caps, $hard, 300, $golden);
            $best['violations'] = $this->hardViolations($best['x'], $hard);
            $best['feasible'] = $this->violation($best['x'], $hard) < 1e-8;
            $best['objective'] = $this->objective($best['x'], $goalTerms, $costs, $x0, $costLambda, $allergenQs, $threshold, $policy);
        } else {
            $best['objective'] = $bestF;
        }

        return [
            'x' => array_map(static fn(float $v): float => max(0.0, $v), $best['x']),
            'objective' => $best['objective'],
            'feasible' => $best['feasible'],
            'violations' => $best['violations'],
            'sweeps' => $totalSweeps,
            'starts' => $starts,
            'pairEvals' => $this->pairEvals,
        ];
    }

    /** 收集原料表中出现过的全部致敏原编码 */
    private function allergenCodes(array $materials): array
    {
        $codes = [];
        foreach ($materials as $m) {
            foreach (array_keys($m['allergens'] ?? []) as $code) {
                $codes[$code] = true;
            }
        }
        return array_keys($codes);
    }

    /** 硬约束违反平方和 */
    private function violation(array $x, array $hard): float
    {
        $v = 0.0;
        foreach ($hard as $c) {
            $h = 0.0;
            foreach ($c['q'] as $i => $q) {
                $h += $q * $x[$i];
            }
            $excess = $h - $c['b'];
            if ($excess > 0.0) {
                $v += $excess * $excess;
            }
        }
        return $v;
    }

    /** 具体违反条目（供报告/断言） */
    private function hardViolations(array $x, array $hard): array
    {
        $out = [];
        foreach ($hard as $c) {
            $h = 0.0;
            foreach ($c['q'] as $i => $q) {
                $h += $q * $x[$i];
            }
            if ($h - $c['b'] > 1e-7) {
                $out[] = ['tag' => $c['tag'], 'value' => $h, 'bound' => $c['b'], 'excess' => $h - $c['b']];
            }
        }
        return $out;
    }

    /**
     * 可行性修复：在界内成对迁移，最小化硬约束违反平方和（凸）。
     */
    private function repair(array $x, array $caps, array $hard, int $maxSweeps, int $golden): array
    {
        $n = count($x);
        for ($sweep = 0; $sweep < $maxSweeps; $sweep++) {
            $moved = false;
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $lo = max(-$x[$i], $x[$j] - $caps[$j]);
                    $hi = min($caps[$i] - $x[$i], $x[$j]);
                    if ($hi <= $lo + 1e-12) {
                        continue;
                    }
                    // 沿 t 的违反函数 V(t)
                    $consts = [];
                    $slopes = [];
                    $v0 = 0.0;
                    foreach ($hard as $c) {
                        $h0 = 0.0;
                        foreach ($c['q'] as $k => $q) {
                            $h0 += $q * $x[$k];
                        }
                        $d = $c['q'][$i] - $c['q'][$j];
                        $z0 = $h0 - $c['b'];
                        // max(0, z0 + d t)^2
                        $v0 += $this->sq(max(0.0, $z0));
                        $consts[] = $z0;
                        $slopes[] = $d;
                    }
                    $fAt = function (float $t) use ($consts, $slopes): float {
                        $v = 0.0;
                        foreach ($consts as $k => $z0) {
                            $z = $z0 + $slopes[$k] * $t;
                            if ($z > 0.0) {
                                $v += $z * $z;
                            }
                        }
                        return $v;
                    };
                    $tBest = $this->goldenMin($fAt, $lo, $hi, $golden);
                    if ($fAt($tBest) < $fAt(0.0) - 1e-12 && abs($tBest) > 1e-12) {
                        $x[$i] += $tBest;
                        $x[$j] -= $tBest;
                        $moved = true;
                    }
                }
            }
            if (!$moved || $this->violation($x, $hard) < 1e-10) {
                break;
            }
        }
        return $x;
    }

    /**
     * 主下降：成对方向精确线搜索扫描。
     *
     * @return array{0:array<int,float>,1:int}
     */
    private function descend(
        array $x, array $caps, array $hard, array $goalTerms,
        array $costs, array $x0, float $costLambda,
        array $allergenQs, float $threshold, string $policy,
        int $maxSweeps, int $golden, DeterministicRng $rng, bool $shufflePairs
    ): array {
        $n = count($x);
        $pairs = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $pairs[] = [$i, $j];
            }
        }

        for ($sweep = 0; $sweep < $maxSweeps; $sweep++) {
            if ($shufflePairs) {
                $rng->shuffle($pairs);
            }
            $improved = false;

            foreach ($pairs as [$i, $j]) {
                // 基础界区间：x_i += t, x_j -= t
                $lo = max(-$x[$i], $x[$j] - $caps[$j]);
                $hi = min($caps[$i] - $x[$i], $x[$j]);

                // 叠加全部硬线性约束区间
                $feasible = true;
                foreach ($hard as $c) {
                    $h0 = 0.0;
                    foreach ($c['q'] as $k => $q) {
                        $h0 += $q * $x[$k];
                    }
                    $d = $c['q'][$i] - $c['q'][$j];
                    $b = $c['b'] - $h0; // h0 + d t ≤ b → d t ≤ b
                    if (abs($d) < 1e-14) {
                        if ($b < -1e-9) {
                            $feasible = false; // 当前点就违反（修复失败时）
                        }
                        continue;
                    }
                    $bound = $b / $d;
                    if ($d > 0) {
                        $hi = min($hi, $bound);
                    } else {
                        $lo = max($lo, $bound);
                    }
                }
                if (!$feasible || $hi <= $lo + 1e-12) {
                    continue;
                }

                $fPair = $this->pairObjective(
                    $x, $i, $j, $goalTerms, $costs, $x0, $costLambda,
                    $allergenQs, $threshold, $policy
                );

                $tGold = $this->goldenMin($fPair, $lo, $hi, $golden);
                $candidates = [$lo, $hi, 0.0, $tGold];
                $tBest = 0.0;
                $fBest = $fPair(0.0);
                foreach ($candidates as $t) {
                    if ($t < $lo - 1e-12 || $t > $hi + 1e-12) {
                        continue;
                    }
                    $f = $fPair($t);
                    if ($f < $fBest - 1e-11) {
                        $fBest = $f;
                        $tBest = $t;
                    }
                }

                if (abs($tBest) > 1e-12 && $fBest < $fPair(0.0) - 1e-9) {
                    $x[$i] += $tBest;
                    $x[$j] -= $tBest;
                    $improved = true;
                }
            }

            if (!$improved) {
                return [$x, $sweep + 1];
            }
        }
        return [$x, $maxSweeps];
    }

    /**
     * 构造某一对迁移方向上的目标函数 F(t)（凸）。
     */
    private function pairObjective(
        array $x, int $i, int $j, array $goalTerms,
        array $costs, array $x0, float $costLambda,
        array $allergenQs, float $threshold, string $policy
    ): \Closure {
        // 各目标当前残差与沿 t 斜率
        $goalData = [];
        foreach ($goalTerms as $g) {
            $m0 = 0.0;
            foreach ($g['c'] as $k => $coef) {
                $m0 += $coef * $x[$k];
            }
            $r0 = $m0 - $g['t'];
            $dg = $g['c'][$i] - $g['c'][$j];
            $goalData[] = ['r0' => $r0, 'dg' => $dg, 'w2' => $g['w2']];
        }

        $cost0 = 0.0;
        foreach ($costs as $k => $c) {
            $cost0 += $c * $x[$k];
        }
        $costSlope = $costs[$i] - $costs[$j];

        $stabConst = 0.0;
        for ($k = 0, $n = count($x); $k < $n; $k++) {
            if ($k === $i || $k === $j) {
                continue;
            }
            $d = $x[$k] - $x0[$k];
            $stabConst += $d * $d;
        }
        $xi0 = $x0[$i];
        $xj0 = $x0[$j];
        $xi = $x[$i];
        $xj = $x[$j];

        // minimize 策略的致敏惩罚数据
        $declData = [];
        if ($policy === 'minimize') {
            foreach ($allergenQs as $code => $q) {
                $g0 = 0.0;
                foreach ($q as $k => $qq) {
                    $g0 += $qq * $x[$k];
                }
                $dg = $q[$i] - $q[$j];
                $declData[] = ['g0' => $g0, 'dg' => $dg, 'thr' => max(1e-9, $threshold)];
            }
        }

        $self = $this;
        return function (float $t) use (
            $goalData, $cost0, $costSlope, $costLambda, $stabConst,
            $xi, $xj, $xi0, $xj0, $declData, $self
        ): float {
            $this->pairEvals++;
            $f = 0.0;
            foreach ($goalData as $gd) {
                $r = $gd['r0'] + $gd['dg'] * $t;
                $f += $gd['w2'] * $r * $r;
            }
            $f += $costLambda * ($cost0 + $costSlope * $t) / Solver::COST_REF;

            $di = ($xi + $t) - $xi0;
            $dj = ($xj - $t) - $xj0;
            $f += Solver::STAB_LAMBDA * ($stabConst + $di * $di + $dj * $dj);

            foreach ($declData as $dd) {
                $g = $dd['g0'] + $dd['dg'] * $t;
                $excess = max(0.0, $g - $dd['thr']) / $dd['thr'];
                $f += Solver::DECL_W_Q * $excess * $excess + Solver::DECL_W_L * $excess;
            }
            return $f;
        };
    }

    /** 全量目标值（结果评估用） */
    private function objective(
        array $x, array $goalTerms, array $costs, array $x0,
        float $costLambda, array $allergenQs, float $threshold, string $policy
    ): float {
        $f = 0.0;
        foreach ($goalTerms as $g) {
            $m = 0.0;
            foreach ($g['c'] as $k => $coef) {
                $m += $coef * $x[$k];
            }
            $r = $m - $g['t'];
            $f += $g['w2'] * $r * $r;
        }
        $cost = 0.0;
        foreach ($costs as $k => $c) {
            $cost += $c * $x[$k];
        }
        $f += $costLambda * $cost / self::COST_REF;

        $stab = 0.0;
        foreach ($x as $k => $xv) {
            $d = $xv - $x0[$k];
            $stab += $d * $d;
        }
        $f += self::STAB_LAMBDA * $stab;

        if ($policy === 'minimize') {
            foreach ($allergenQs as $q) {
                $g = 0.0;
                foreach ($q as $k => $qq) {
                    $g += $qq * $x[$k];
                }
                $excess = max(0.0, $g - $threshold) / max(1e-9, $threshold);
                $f += self::DECL_W_Q * $excess * $excess + self::DECL_W_L * $excess;
            }
        }
        return $f;
    }

    /** 黄金分割一维最小值（凸/单峰函数） */
    private function goldenMin(\Closure $f, float $lo, float $hi, int $iters): float
    {
        if ($hi <= $lo) {
            return $lo;
        }
        $gr = (sqrt(5.0) - 1.0) / 2.0; // 0.618
        $c = $hi - $gr * ($hi - $lo);
        $d = $lo + $gr * ($hi - $lo);
        $fc = $f($c);
        $fd = $f($d);
        for ($k = 0; $k < $iters; $k++) {
            if ($fc < $fd) {
                $hi = $d;
                $d = $c;
                $fd = $fc;
                $c = $hi - $gr * ($hi - $lo);
                $fc = $f($c);
            } else {
                $lo = $c;
                $c = $d;
                $fc = $fd;
                $d = $lo + $gr * ($hi - $lo);
                $fd = $f($d);
            }
        }
        $x1 = ($lo + $hi) / 2.0;
        return $f($x1) < $f($c) ? $x1 : $c;
    }

    private function sq(float $v): float
    {
        return $v * $v;
    }
}

/** 确定性伪随机数（基于 mt_rand 固定种子），保证同 seed 结果可复现 */
final class DeterministicRng
{
    public function __construct(int $seed)
    {
        mt_srand($seed & 0x7fffffff);
    }

    public function float(): float
    {
        return mt_rand() / (float) mt_getrandmax();
    }

    public function int(int $min, int $max): int
    {
        return mt_rand($min, $max);
    }

    /** @param array<int,mixed> $arr */
    public function shuffle(array &$arr): void
    {
        // Fisher–Yates，使用本 RNG 的确定性序列
        for ($i = count($arr) - 1; $i > 0; $i--) {
            $j = $this->int(0, $i);
            $tmp = $arr[$i];
            $arr[$i] = $arr[$j];
            $arr[$j] = $tmp;
        }
    }
}
