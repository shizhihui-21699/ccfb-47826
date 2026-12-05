<?php

declare(strict_types=1);

namespace PerfumeAssistant\Model;

/**
 * 原料库 + 法规配置的内存视图, 由 data/*.json 装载。
 */
final class IngredientLibrary
{
    /** @var array<string, Ingredient> */
    private array $items = [];

    /**
     * @param Ingredient[] $ingredients
     * @param array<string, array{name_zh: string, allergen_thresholds: array<string, float>, typical_fragrance_dose_pct: float}> $categories
     * @param array<string, array{name_zh: string, name_en: string}> $allergens
     * @param string[] $families
     * @param array<string, string> $familyZh
     */
    public function __construct(
        array $ingredients,
        private readonly array $categories,
        private readonly array $allergens,
        private readonly array $families,
        private readonly array $familyZh,
    ) {
        foreach ($ingredients as $ing) {
            $this->items[$ing->id] = $ing;
        }
    }

    public static function load(string $ingredientFile, string $regulationFile): self
    {
        $ingData = json_decode((string)file_get_contents($ingredientFile), true, 512, JSON_THROW_ON_ERROR);
        $regData = json_decode((string)file_get_contents($regulationFile), true, 512, JSON_THROW_ON_ERROR);

        $ingredients = [];
        foreach ($ingData['ingredients'] as $row) {
            $ingredients[] = new Ingredient(
                id: $row['id'],
                nameZh: $row['name_zh'],
                nameEn: $row['name_en'],
                family: $row['family'],
                volatility: (float)$row['volatility'],
                tenacity: (int)$row['tenacity'],
                cost: (float)$row['cost'],
                allergen: $row['allergen'],
                natural: (bool)$row['natural'],
                limits: array_map(static fn($v) => $v === null ? null : (float)$v, $row['limits']),
                profile: array_map('floatval', $row['profile']),
            );
        }

        $families = $ingData['_meta']['families'];
        $familyZh = $ingData['_meta']['families_zh'];

        return new self($ingredients, $regData['categories'], $regData['allergens'], $families, $familyZh);
    }

    public function get(string $id): Ingredient
    {
        return $this->items[$id] ?? throw new \OutOfBoundsException("未知原料: {$id}");
    }

    /**
     * @return Ingredient[]
     */
    public function all(): array
    {
        return array_values($this->items);
    }

    /**
     * @return string[]
     */
    public function ids(): array
    {
        return array_keys($this->items);
    }

    /**
     * @return string[]
     */
    public function families(): array
    {
        return $this->families;
    }

    public function familyZh(string $family): string
    {
        return $this->familyZh[$family] ?? $family;
    }

    public function categoryName(string $category): string
    {
        return $this->categories[$category]['name_zh'] ?? $category;
    }

    /**
     * 致敏物「标签声明阈值」换算到香精内部的最大百分比。
     * 低于此值可免声明; 规则: 成品阈值 / 香精在成品中的添加比例。
     */
    public function allergenCapInFragrance(string $category, string $allergenId): float
    {
        $cat = $this->categories[$category] ?? throw new \OutOfBoundsException("未知产品类别: {$category}");
        $threshold = $cat['allergen_thresholds'][$allergenId]
            ?? throw new \OutOfBoundsException("未知致敏物: {$allergenId}");
        $dose = $cat['typical_fragrance_dose_pct'] / 100.0;
        return $threshold / $dose * 100.0;
    }

    /**
     * 致敏物「法定限量硬顶」换算到香精内部的百分比。
     * 与声明阈值是两个概念: 法定限量内合法, 但超过声明阈值仍须标签标注。
     */
    public function allergenLegalCap(string $category, string $allergenId): float
    {
        $multiplier = $this->categories[$category]['legal_caps_multiplier'] ?? 1.0;
        return $this->allergenCapInFragrance($category, $allergenId) * $multiplier;
    }

    public function allergenName(string $allergenId): string
    {
        return $this->allergens[$allergenId]['name_zh'] ?? $allergenId;
    }

    /**
     * @return array<string, array{name_zh: string, name_en: string}>
     */
    public function allergenCatalog(): array
    {
        return $this->allergens;
    }

    /**
     * 同香调替代原料清单(按成本升序), 用于报告"用什么替代了什么"。
     *
     * @return Ingredient[]
     */
    public function substitutesFor(Ingredient $ingredient): array
    {
        $out = array_filter($this->all(), static fn(Ingredient $i) =>
            $i->family === $ingredient->family && $i->id !== $ingredient->id);
        usort($out, static fn(Ingredient $a, Ingredient $b) => $a->cost <=> $b->cost);
        return $out;
    }
}
