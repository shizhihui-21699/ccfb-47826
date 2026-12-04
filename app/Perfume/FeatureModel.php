<?php
declare(strict_types=1);

namespace Perfume;

use Perfume\Data\Catalog;

/**
 * 特征模型：把配方份额 x（分数，合计 1）映射为一组线性指标。
 *
 * 所有指标都是 x 的线性函数： metric(x) = Σ_i x_i * coef[metric][i]
 * 因此评语指令可以表达为“把某指标从当前值移动 Δ”，求解器也能据此做
 * 凸二次目标的成对精确线搜索。
 */
final class FeatureModel
{
    /**
     * 指标注册表。
     * scale   : 目标残差归一化尺度（该指标变动多大算“明显”）
     * tol     : 锁定时的硬约束半宽（绝对单位）
     * digits  : 展示小数位
     * higher  : 数值越高的含义（用于 UI 箭头文案）
     */
    public const METRICS = [
        'acc_citrus'      => ['label' => '柑橘调',   'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '柑橘感更强'],
        'acc_green'       => ['label' => '青绿调',   'group' => '香调', 'scale' => 0.10, 'tol' => 0.040, 'digits' => 2, 'higher' => '青绿叶感更强'],
        'acc_floral'      => ['label' => '花香调',   'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '花香更强'],
        'acc_fruity'      => ['label' => '果香调',   'group' => '香调', 'scale' => 0.10, 'tol' => 0.040, 'digits' => 2, 'higher' => '果香更强'],
        'acc_woody_dry'   => ['label' => '干木调',   'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '干木/木屑感更强'],
        'acc_woody_cream' => ['label' => '润木调',   'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '奶油檀香更润'],
        'acc_musk'        => ['label' => '麝香琥珀', 'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '麝香琥珀底更厚'],
        'acc_sweet'       => ['label' => '甜香美食', 'group' => '香调', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '甜感更强'],
        'acc_spicy'       => ['label' => '辛香调',   'group' => '香调', 'scale' => 0.10, 'tol' => 0.040, 'digits' => 2, 'higher' => '辛香更强'],
        'acc_aldehyde'     => ['label' => '醛香调',   'group' => '香调', 'scale' => 0.10, 'tol' => 0.040, 'digits' => 2, 'higher' => '醛香/金属冲感更强'],
        'sharp'            => ['label' => '前调冲度', 'group' => '手感', 'scale' => 0.10, 'tol' => 0.035, 'digits' => 2, 'higher' => '越冲越刺激（低更好）'],
        'vol_index'       => ['label' => '挥发指数', 'group' => '留香', 'scale' => 0.10, 'tol' => 0.035, 'digits' => 2, 'higher' => '越高挥发越快、留香越短（低更好）'],
        'top_strength'    => ['label' => '前调强度', 'group' => '结构', 'scale' => 0.15, 'tol' => 0.060, 'digits' => 2, 'higher' => '前调扩散更强'],
        'heart_strength'  => ['label' => '中调强度', 'group' => '结构', 'scale' => 0.15, 'tol' => 0.060, 'digits' => 2, 'higher' => '中调更强'],
        'base_strength'   => ['label' => '后调强度', 'group' => '结构', 'scale' => 0.15, 'tol' => 0.060, 'digits' => 2, 'higher' => '后调更厚、留香更好'],
        'impact'          => ['label' => '整体香气强度', 'group' => '结构', 'scale' => 0.20, 'tol' => 0.080, 'digits' => 2, 'higher' => '整体更浓'],
        'creaminess'      => ['label' => '圆润度',   'group' => '手感', 'scale' => 0.12, 'tol' => 0.045, 'digits' => 2, 'higher' => '更圆润奶油'],
        'formula_cost'    => ['label' => '配方成本', 'group' => '成本', 'scale' => 200.0, 'tol' => 0.0, 'digits' => 0, 'higher' => '元/kg（低更好）'],
    ];

    /** @var array<string, array<int,float>> metric => 每原料系数（与 materials 列表同序） */
    private array $coefs = [];

    /** @var array<int, array> 原料列表（同序） */
    private array $materials;

    public function __construct(?array $materials = null)
    {
        $this->materials = $materials ?? Catalog::materials();
        $this->buildCoefs();
    }

    private function buildCoefs(): void
    {
        $keys = array_keys(self::METRICS);
        foreach ($keys as $metric) {
            $this->coefs[$metric] = [];
        }
        foreach ($this->materials as $i => $m) {
            $v = $m['vector'];
            $intensity = (float) $m['intensity'];
            $vol = (float) $m['volatility'];
            $sharp = (float) $m['sharpness'];
            $layer = $m['layer'];

            $this->coefs['acc_citrus'][$i]      = $intensity * (float) $v['citrus'];
            $this->coefs['acc_green'][$i]       = $intensity * (float) $v['green'];
            $this->coefs['acc_floral'][$i]      = $intensity * (float) $v['floral'];
            $this->coefs['acc_fruity'][$i]      = $intensity * (float) $v['fruity'];
            $this->coefs['acc_woody_dry'][$i]   = $intensity * (float) $v['woody_dry'];
            $this->coefs['acc_woody_cream'][$i] = $intensity * (float) $v['woody_cream'];
            $this->coefs['acc_musk'][$i]        = $intensity * (float) $v['musk'];
            $this->coefs['acc_sweet'][$i]       = $intensity * (float) $v['sweet'];
            $this->coefs['acc_spicy'][$i]       = $intensity * (float) $v['spicy'];
            $this->coefs['acc_aldehyde'][$i]    = $intensity * (float) $v['aldehyde'];

            // 冲度 = 气味强度 × 刺激系数 × 挥发度（又冲又易挥发才最“冲”）
            $this->coefs['sharp'][$i] = $intensity * $sharp * $vol;
            $this->coefs['vol_index'][$i] = $vol;
            $this->coefs['top_strength'][$i] = $intensity * (float) $layer['top'];
            $this->coefs['heart_strength'][$i] = $intensity * (float) $layer['heart'];
            $this->coefs['base_strength'][$i] = $intensity * (float) $layer['base'];
            $this->coefs['impact'][$i] = $intensity;
            $this->coefs['creaminess'][$i] = $intensity * (
                0.55 * (float) $v['woody_cream']
                + 0.30 * (float) $v['sweet']
                + 0.35 * (float) $v['musk']
            );
            // 成本：x 为分数时 Σ x*cost 即 元/kg 香精
            $this->coefs['formula_cost'][$i] = (float) $m['cost'];
        }
    }

    public function materials(): array
    {
        return $this->materials;
    }

    public function coefs(): array
    {
        return $this->coefs;
    }

    public function coef(string $metric): array
    {
        return $this->coefs[$metric] ?? [];
    }

    /**
     * 计算配方的全部指标值。
     * @param array<string,float> $xById 原料 id => 份额分数
     * @return array<string,float>
     */
    public function evaluate(array $xById): array
    {
        $x = $this->alignedX($xById);
        $out = [];
        foreach (self::METRICS as $key => $_meta) {
            $sum = 0.0;
            foreach ($this->coefs[$key] as $i => $c) {
                $sum += $c * $x[$i];
            }
            $out[$key] = $sum;
        }
        return $out;
    }

    /**
     * 把 id=>份额 对齐为与原料列表同序的分数数组。
     * @return array<int,float>
     */
    public function alignedX(array $xById): array
    {
        $x = [];
        foreach ($this->materials as $m) {
            $x[] = (float) ($xById[$m['id']] ?? 0.0);
        }
        return $x;
    }

    /**
     * 留香指数 0~100：挥发指数越低留香越好（展示用派生量）。
     */
    public static function longevityIndex(float $volIndex): int
    {
        return (int) round(max(0.0, min(1.0, 1.0 - $volIndex)) * 100);
    }

    public static function label(string $metric): string
    {
        return self::METRICS[$metric]['label'] ?? $metric;
    }
}
