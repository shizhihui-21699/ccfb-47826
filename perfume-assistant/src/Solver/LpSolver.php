<?php

declare(strict_types=1);

namespace PerfumeAssistant\Solver;

/**
 * 通用线性规划:
 *   min(或 max) c·x
 *   s.t. A x <= b / A x >= b / A x = b
 *        lb <= x <= ub
 *
 * 纯 PHP 两阶段单纯形实现(表上作业 + Bland 反循环规则), 无扩展依赖。
 * 设计目标是教学级清晰与配方问题(数十变量)的稳定性, 不是高性能求解器。
 */
final class LpSolver
{
    private const EPS = 1e-9;

    /**
     * @param float[] $c
     * @param array<int, array{coeffs: float[], op: string, rhs: float}> $constraints
     * @param float[] $lb
     * @param float[] $ub
     */
    public function solve(array $c, array $constraints, array $lb, array $ub, string $sense = 'min'): LpResult
    {
        $n = count($c);
        if ($n === 0) {
            throw new \InvalidArgumentException('决策变量数不能为 0');
        }
        $sense = strtolower($sense) === 'max' ? 'max' : 'min';

        // ---- 1. 变量下界平移: x' = x - lb, 使新变量下界为 0, rhs 同步平移 ----
        $rows = [];
        foreach ($constraints as $con) {
            if (count($con['coeffs']) !== $n) {
                throw new \InvalidArgumentException('约束系数宽度与变量数不一致');
            }
            $shift = 0.0;
            foreach ($con['coeffs'] as $j => $a) {
                $shift += $a * $lb[$j];
            }
            $rows[] = ['coeffs' => array_values($con['coeffs']), 'op' => $con['op'], 'rhs' => $con['rhs'] - $shift];
        }
        $upper = [];
        foreach ($ub as $j => $u) {
            $upper[$j] = $u - $lb[$j];
        }

        // ---- 2. 估算列数: x'(n) | 每行一个松弛/剩余/人工列(>= 行占两列) ----
        $extraCols = 0;
        foreach ($rows as $r) {
            $extraCols += $r['op'] === '>=' ? 2 : 1;
        }
        foreach ($upper as $u) {
            if (is_finite($u)) {
                $extraCols++; // 上界行的松弛列
            }
        }
        $totalCols = $n + $extraCols;
        $width = $totalCols + 1; // 末列为 rhs

        $tableau = [];
        $basis = [];   // 行索引 => 基变量列
        $artifCols = []; // 人工列 => 行索引
        $col = $n;

        foreach ($rows as $r) {
            $row = array_fill(0, $width, 0.0);
            foreach ($r['coeffs'] as $j => $a) {
                $row[$j] = $a;
            }
            $row[$totalCols] = $r['rhs'];
            if ($r['op'] === '<=') {
                $row[$col] = 1.0;
                $basis[] = $col;
                $col++;
            } elseif ($r['op'] === '>=') {
                $row[$col] = -1.0; // 剩余变量
                $col++;
                $row[$col] = 1.0;  // 人工变量
                $artifCols[$col] = count($tableau);
                $basis[] = $col;
                $col++;
            } else { // '='
                $row[$col] = 1.0;
                $artifCols[$col] = count($tableau);
                $basis[] = $col;
                $col++;
            }
            $tableau[] = $row;
        }

        // 上界约束 x'_j <= upper_j: 自带 +1 松弛列, 天然可行
        foreach ($upper as $j => $u) {
            if (!is_finite($u)) {
                continue;
            }
            $row = array_fill(0, $width, 0.0);
            $row[$j] = 1.0;
            $row[$col] = 1.0;
            $row[$totalCols] = $u;
            $basis[] = $col;
            $col++;
            $tableau[] = $row;
        }

        $m = count($tableau);

        // ---- 3. 第一阶段: 最大化 z = -(人工变量之和) ----
        // 统一采用最大化表约定: 目标行为方程形 z + Σ r_j x_j = z0,
        // r_j<0 入基, 全部 r_j>=0 即最优。
        // 人工行求和: Σa + Σ e_j x_j = v, 而 z = -Σa = -v + Σ e_j x_j,
        // 方程形: z - Σ e_j x_j = -v。
        if ($artifCols !== []) {
            $sum = array_fill(0, $width, 0.0);
            foreach ($artifCols as $acol => $rowIdx) {
                foreach ($tableau[$rowIdx] as $j => $v) {
                    $sum[$j] += $v;
                }
            }
            $obj = array_fill(0, $width, 0.0);
            for ($j = 0; $j < $totalCols; $j++) {
                $obj[$j] = -$sum[$j];
            }
            foreach ($artifCols as $acol => $_) {
                $obj[$acol] = 0.0; // 人工变量自身不进目标
            }
            $obj[$totalCols] = -$sum[$totalCols]; // z0 = -v
            $tableau[$m] = $obj;

            $status = $this->runSimplex($tableau, $basis, array_keys($artifCols));
            if ($status !== 'optimal') {
                return new LpResult(false, "phase1:{$status}", [], 0.0);
            }
            // z0 趋近 0 才可行; 明显小于 0 说明人工变量驱不到零
            if ($tableau[$m][$totalCols] < -1e-7) {
                return new LpResult(false, 'infeasible', [], 0.0);
            }
        }

        // ---- 4. 第二阶段: 真实目标, 统一转最大化 p·x ----
        // 用户 max c·x => p=c, 方程行系数 -c; 用户 min c·x => p=-c, 方程行系数 +c。
        $obj = array_fill(0, $width, 0.0);
        for ($j = 0; $j < $n; $j++) {
            $obj[$j] = $sense === 'max' ? -$c[$j] : $c[$j];
        }
        // 消去基变量在目标行中的分量
        foreach ($basis as $rowIdx => $bcol) {
            if ($bcol < $n) {
                $factor = $obj[$bcol];
                if (abs($factor) > self::EPS) {
                    foreach ($obj as $j => $_) {
                        $obj[$j] -= $factor * $tableau[$rowIdx][$j];
                    }
                }
            }
        }
        $tableau[$m] = $obj;

        $status = $this->runSimplex($tableau, $basis, array_keys($artifCols));
        if ($status !== 'optimal') {
            return new LpResult(false, "phase2:{$status}", [], 0.0);
        }

        // ---- 5. 读解并平移回原变量 ----
        $xPrime = array_fill(0, $n, 0.0);
        foreach ($basis as $rowIdx => $bcol) {
            if ($bcol < $n) {
                $xPrime[$bcol] = $tableau[$rowIdx][$totalCols];
            }
        }
        $x = [];
        foreach ($xPrime as $j => $v) {
            $val = $v + $lb[$j];
            $x[$j] = abs($val) < 1e-8 ? 0.0 : $val;
        }

        $objective = 0.0;
        foreach ($c as $j => $cj) {
            $objective += $cj * $x[$j];
        }

        return new LpResult(true, 'optimal', $x, $objective);
    }

    /**
     * 表上单纯形主循环(Bland 规则), 就地改写 $tableau 与 $basis。
     *
     * @param float[][] $tableau
     * @param array<int, int> $basis
     * @param int[] $ignoreCols 人工变量列, 第二阶段不得入基
     */
    private function runSimplex(array &$tableau, array &$basis, array $ignoreCols = []): string
    {
        $ignore = array_flip($ignoreCols);
        $rhsCol = count($tableau[0]) - 1;
        $objRow = array_key_last($tableau);
        $maxIter = 10000;

        for ($iter = 0; $iter < $maxIter; $iter++) {
            // 入基: 目标行负系数的最小下标列(Bland)
            $enter = -1;
            for ($j = 0; $j < $rhsCol; $j++) {
                if (isset($ignore[$j])) {
                    continue;
                }
                if ($tableau[$objRow][$j] < -self::EPS) {
                    $enter = $j;
                    break;
                }
            }
            if ($enter === -1) {
                return 'optimal';
            }

            // 出基: 最小正比值, 平手取最小行下标(Bland)
            $leave = -1;
            $bestRatio = INF;
            foreach ($basis as $rowIdx => $_) {
                $a = $tableau[$rowIdx][$enter];
                if ($a > self::EPS) {
                    $rhs = $tableau[$rowIdx][$rhsCol];
                    if ($rhs < -self::EPS) {
                        continue;
                    }
                    $ratio = $rhs / $a;
                    if ($ratio < $bestRatio - self::EPS) {
                        $bestRatio = $ratio;
                        $leave = $rowIdx;
                    }
                }
            }
            if ($leave === -1) {
                return 'unbounded';
            }

            // 主元归一
            $pivot = $tableau[$leave][$enter];
            for ($j = 0; $j <= $rhsCol; $j++) {
                $tableau[$leave][$j] /= $pivot;
            }
            // 全行消元
            foreach ($tableau as $rowIdx => $_) {
                if ($rowIdx === $leave) {
                    continue;
                }
                $factor = $tableau[$rowIdx][$enter];
                if (abs($factor) < self::EPS) {
                    continue;
                }
                for ($j = 0; $j <= $rhsCol; $j++) {
                    $tableau[$rowIdx][$j] -= $factor * $tableau[$leave][$j];
                }
            }
            $basis[$leave] = $enter;
        }

        return 'iteration-limit';
    }
}
