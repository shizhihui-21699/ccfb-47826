<?php

declare(strict_types=1);

namespace PerfumeAssistant\Model;

/**
 * 一版配方: ingredientId => 质量百分比, 总和为 100。
 */
final class Formula
{
    /** @var array<string, float> */
    private array $pct;

    /**
     * @param array<string, float> $pct
     */
    public function __construct(array $pct, public string $version = '')
    {
        $this->pct = [];
        foreach ($pct as $id => $v) {
            $v = (float)$v;
            if (abs($v) > 1e-12) {
                $this->pct[$id] = $v;
            }
        }
    }

    /**
     * @return array<string, float>
     */
    public function percentages(): array
    {
        return $this->pct;
    }

    public function get(string $id): float
    {
        return $this->pct[$id] ?? 0.0;
    }

    public function total(): float
    {
        return array_sum($this->pct);
    }

    /**
     * 香调画像: sum_i pct_i * profile_i(f), 再按总量归一化为占比。
     *
     * @param string[] $families
     * @return array<string, float> 各香调占比, 和为 1
     */
    public function noteProfile(array $families, IngredientLibrary $library): array
    {
        $raw = array_fill_keys($families, 0.0);
        $weightSum = 0.0;
        foreach ($this->pct as $id => $pct) {
            $ing = $library->get($id);
            foreach ($ing->normalizedProfile() as $f => $w) {
                if (isset($raw[$f])) {
                    $raw[$f] += $pct * $w;
                }
            }
            $weightSum += $pct;
        }
        if ($weightSum <= 0.0) {
            return $raw;
        }
        foreach ($raw as $f => $v) {
            $raw[$f] = $v / $weightSum;
        }
        return $raw;
    }

    /**
     * 留香指数(0-100): 加权平均 tenacity * 10。
     */
    public function tenacityIndex(IngredientLibrary $library): float
    {
        $idx = 0.0;
        foreach ($this->pct as $id => $pct) {
            $idx += $pct * $library->get($id)->tenacity * 10.0;
        }
        return $idx / 100.0;
    }

    /**
     * 头香占比: volatility >= 0.85 的原料质量占比。
     */
    public function topNoteShare(IngredientLibrary $library, float $cutoff = 0.85): float
    {
        $share = 0.0;
        foreach ($this->pct as $id => $pct) {
            if ($library->get($id)->volatility >= $cutoff) {
                $share += $pct;
            }
        }
        return $share;
    }

    /**
     * 单位成本(CNY/kg): 按配比加权。
     */
    public function costPerKg(IngredientLibrary $library): float
    {
        $cost = 0.0;
        foreach ($this->pct as $id => $pct) {
            $cost += $pct / 100.0 * $library->get($id)->cost;
        }
        return $cost;
    }

    /**
     * 各致敏物在香精内的总质量百分比。
     *
     * @return array<string, float> allergenId => pct
     */
    public function allergenLoads(IngredientLibrary $library): array
    {
        $loads = [];
        foreach ($this->pct as $id => $pct) {
            $a = $library->get($id)->allergen;
            if ($a !== null) {
                $loads[$a] = ($loads[$a] ?? 0.0) + $pct;
            }
        }
        return $loads;
    }

    /**
     * 把求解器输出的向量转回 Formula。
     *
     * @param string[] $ids
     * @param float[] $x
     */
    public static function fromVector(array $ids, array $x, string $version = ''): self
    {
        $pct = [];
        foreach ($ids as $i => $id) {
            $pct[$id] = $x[$i] ?? 0.0;
        }
        return new self($pct, $version);
    }
}
