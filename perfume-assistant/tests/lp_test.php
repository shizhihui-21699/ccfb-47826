<?php

declare(strict_types=1);

require __DIR__ . '/../autoload.php';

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

$solver = new LpSolver();

// 1. 经典两变量: max 3x+2y, 2x+y<=18, 2x+3y<=42, 3x+y<=24
//    枚举全部顶点后真实最优为 (3,12), 目标 33
$r = $solver->solve([3.0, 2.0], [
    ['coeffs' => [2.0, 1.0], 'op' => '<=', 'rhs' => 18.0],
    ['coeffs' => [2.0, 3.0], 'op' => '<=', 'rhs' => 42.0],
    ['coeffs' => [3.0, 1.0], 'op' => '<=', 'rhs' => 24.0],
], [0.0, 0.0], [INF, INF], 'max');
check('max LP feasible', $r->feasible && $r->status === 'optimal', $r->status);
check('max LP objective=33', abs($r->objective - 33.0) < 1e-6, "obj={$r->objective}");
check('max LP solution (3,12)', abs($r->x[0] - 3.0) < 1e-6 && abs($r->x[1] - 12.0) < 1e-6, json_encode($r->x));

// 2. >= 与 = 混合: min x+y s.t. x>=2, y=3
$r = $solver->solve([1.0, 1.0], [
    ['coeffs' => [1.0, 0.0], 'op' => '>=', 'rhs' => 2.0],
    ['coeffs' => [0.0, 1.0], 'op' => '=', 'rhs' => 3.0],
], [0.0, 0.0], [INF, INF], 'min');
check('mixed >=/= feasible', $r->feasible, $r->status);
check('mixed >=/= objective=5', abs($r->objective - 5.0) < 1e-6, "obj={$r->objective}");
check('mixed >=/= solution (2,3)', abs($r->x[0] - 2.0) < 1e-6 && abs($r->x[1] - 3.0) < 1e-6, json_encode($r->x));

// 3. 不可行: x>=5 且 x<=3
$r = $solver->solve([1.0], [
    ['coeffs' => [1.0], 'op' => '>=', 'rhs' => 5.0],
], [0.0], [3.0], 'min');
check('infeasible detected', !$r->feasible && $r->status === 'infeasible', $r->status);

// 4. 带非零下界: min 2x+3y, lb x=10, y=10, sum=30 => x=20,y=10, obj=70
$r = $solver->solve([2.0, 3.0], [
    ['coeffs' => [1.0, 1.0], 'op' => '=', 'rhs' => 30.0],
], [10.0, 10.0], [INF, INF], 'min');
check('nonzero lb feasible', $r->feasible, $r->status);
check('nonzero lb objective=70', abs($r->objective - 70.0) < 1e-6, "obj={$r->objective}");
check('nonzero lb solution (20,10)', abs($r->x[0] - 20.0) < 1e-6 && abs($r->x[1] - 10.0) < 1e-6, json_encode($r->x));

// 5. 上界约束: max x, x<=7
$r = $solver->solve([1.0], [], [0.0], [7.0], 'max');
check('ub constraint', $r->feasible && abs($r->x[0] - 7.0) < 1e-6, json_encode($r->x));

// 6. 归一化配方型问题: 3 变量 sum=100, 上下界, min cost
//    min 1x1+2x2+3x3, sum=100, 10<=x1<=60, x2>=20, x3<=50
//    x1 最便宜顶到 60, x3 最贵压到 0, x2=40 => obj=140
$r = $solver->solve([1.0, 2.0, 3.0], [
    ['coeffs' => [1.0, 1.0, 1.0], 'op' => '=', 'rhs' => 100.0],
    ['coeffs' => [0.0, 1.0, 0.0], 'op' => '>=', 'rhs' => 20.0],
], [10.0, 0.0, 0.0], [60.0, INF, 50.0], 'min');
check('blend LP feasible', $r->feasible, $r->status);
check('blend LP objective=140', abs($r->objective - 140.0) < 1e-5, "obj={$r->objective}");
check('blend LP solution (60,40,0)', abs($r->x[0] - 60.0) < 1e-5 && abs($r->x[1] - 40.0) < 1e-5 && abs($r->x[2] - 0.0) < 1e-5, json_encode($r->x));

// 7. 无界检测: max x, 无约束
$r = $solver->solve([1.0], [], [0.0], [INF], 'max');
check('unbounded detected', !$r->feasible && str_contains($r->status, 'unbounded'), $r->status);

echo $failures === 0 ? "\n全部 LP 测试通过\n" : "\n有 {$failures} 项失败\n";
exit($failures === 0 ? 0 : 1);
