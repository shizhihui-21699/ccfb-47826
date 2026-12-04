<?php
declare(strict_types=1);

namespace Perfume\Data;

/**
 * 虚构原料库 / 产品类别法规参数 / 初始小样配方。
 *
 * 声明：本表所有原料参数（香调向量、挥发度、成本、限量、致敏含量）均为
 * 为演示系统而虚构的确定性数据，名称借用真实调香原料的常见叫法，
 * 不代表任何真实法规文本或商业报价，严禁直接用于真实生产合规判断。
 *
 * 计量单位约定（全系统统一）：
 *  - 配方份额 x：香精浓缩液内部的质量百分比，内部计算用分数(0~1)，展示用百分数。
 *  - 类别 dose：香精在成品中的添加百分比（如 EDP=18 表示 18%）。
 *  - 致敏阈值 threshold_pct：致敏物在【成品】中的质量百分比阈值
 *    （0.001 = 0.001%，对应停留类产品常见的标签声明线量级；虚构方案沿用该量级）。
 *  - limits[cat]：该原料在【香精配方】中的最大份额百分数（虚构的按类别法规/IFRA 式限量）。
 *  - allergens[code]：该原料中致敏组分的质量分数(0~1)。
 */
final class Catalog
{
    /** 香调维度（雷达图与目标向量使用） */
    public const ACCORDS = [
        'citrus'      => '柑橘',
        'green'       => '青绿',
        'floral'      => '花香',
        'fruity'      => '果香',
        'woody_dry'   => '干木',
        'woody_cream' => '润木',
        'musk'        => '麝香琥珀',
        'sweet'       => '甜香美食',
        'spicy'       => '辛香',
        'aldehyde'    => '醛香',
    ];

    /** 致敏原字典（编码 → 名称；阈值由产品类别给出） */
    public const ALLERGENS = [
        'limonene'  => '柠檬烯 Limonene',
        'linalool'  => '芳樟醇 Linalool',
        'coumarin'  => '香豆素 Coumarin',
        'citral'    => '柠檬醛 Citral',
        'geraniol'  => '香叶醇 Geraniol',
        'eugenol'   => '丁香酚 Eugenol',
        'cinnamal'  => '肉桂醛 Cinnamal',
        'oakmoss'   => '橡苔致敏复合物 OAK-MIX（虚构编码）',
    ];

    /** 产品类别：法规限量框架（虚构，量级参考真实化妆品标签规则） */
    public static function categories(): array
    {
        return [
            'edp' => [
                'id' => 'edp',
                'name' => '浓香水 EDP',
                'kind' => 'leave',
                'kind_label' => '停留类',
                'dose' => 18.0,                 // 香精添加量 %
                'decl_threshold_pct' => 0.001,   // 致敏物成品声明阈值 %
                'note' => '香精添加 18%，停留类，致敏物 >0.001% 须标签声明',
            ],
            'edt' => [
                'id' => 'edt',
                'name' => '淡香水 EDT',
                'kind' => 'leave',
                'kind_label' => '停留类',
                'dose' => 10.0,
                'decl_threshold_pct' => 0.001,
                'note' => '香精添加 10%，停留类，致敏物 >0.001% 须标签声明',
            ],
            'lotion' => [
                'id' => 'lotion',
                'name' => '香氛身体乳',
                'kind' => 'leave',
                'kind_label' => '停留类',
                'dose' => 1.2,
                'decl_threshold_pct' => 0.001,
                'note' => '香精添加 1.2%，停留类，致敏物 >0.001% 须标签声明',
            ],
            'shampoo' => [
                'id' => 'shampoo',
                'name' => '香氛洗发水',
                'kind' => 'rinse',
                'kind_label' => '淋洗类',
                'dose' => 0.8,
                'decl_threshold_pct' => 0.01,
                'note' => '香精添加 0.8%，淋洗类，致敏物 >0.01% 须标签声明',
            ],
        ];
    }

    /**
     * 原料库。vector 为 10 个香调维度的贡献强度(0~1)；
     * layer 为前/中/后调分布（三者和约 1）；volatility 0(定香)~1(高挥发)；
     * sharpness 为刺激/冲鼻感；cost 为虚构采购价 元/kg。
     */
    public static function materials(): array
    {
        return [
            // ---------- 柑橘（天然、含致敏萜烯，便宜但触发声明） ----------
            ['id' => 'M01', 'name' => '甜橙精油（巴西）', 'en' => 'Sweet Orange Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .95, 'green' => .12, 'floral' => .05, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => .08, 'spicy' => 0, 'aldehyde' => .10],
             'layer' => ['top' => .85, 'heart' => .15, 'base' => 0], 'volatility' => .93, 'intensity' => .90, 'sharpness' => .70,
             'cost' => 85, 'allergens' => ['limonene' => .92],
             'limits' => ['edp' => 15.0, 'edt' => 15.0, 'lotion' => 6.0, 'shampoo' => 10.0],
             'role' => '柑橘头香·天然廉价', 'desc' => '鲜亮甜橙皮香，挥发极快，含大量柠檬烯。'],
            ['id' => 'M02', 'name' => '柠檬精油（西西里）', 'en' => 'Lemon Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .95, 'green' => .20, 'floral' => 0, 'fruity' => .05, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => 0, 'spicy' => .05, 'aldehyde' => .25],
             'layer' => ['top' => .90, 'heart' => .10, 'base' => 0], 'volatility' => .96, 'intensity' => .85, 'sharpness' => .85,
             'cost' => 110, 'allergens' => ['limonene' => .65, 'citral' => .05],
             'limits' => ['edp' => 10.0, 'edt' => 10.0, 'lotion' => 4.0, 'shampoo' => 8.0],
             'role' => '柑橘头香·尖锐', 'desc' => '锋利柠檬酸，皮感冲，含柠檬烯与柠檬醛。'],
            ['id' => 'M03', 'name' => '佛手柑精油（卡拉布里亚）', 'en' => 'Bergamot Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .90, 'green' => .25, 'floral' => .20, 'fruity' => .05, 'woody_dry' => 0, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .05, 'spicy' => 0, 'aldehyde' => .15],
             'layer' => ['top' => .75, 'heart' => .25, 'base' => 0], 'volatility' => .90, 'intensity' => .80, 'sharpness' => .55,
             'cost' => 260, 'allergens' => ['limonene' => .35, 'linalool' => .08],
             'limits' => ['edp' => 8.0, 'edt' => 8.0, 'lotion' => 3.0, 'shampoo' => 6.0],
             'role' => '柑橘头香·优雅', 'desc' => '柑橘带花香与微苦，较高级但仍含致敏组分。'],
            ['id' => 'M04', 'name' => '葡萄柚精油', 'en' => 'Grapefruit Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .92, 'green' => .18, 'floral' => 0, 'fruity' => .20, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => .05, 'spicy' => 0, 'aldehyde' => .12],
             'layer' => ['top' => .88, 'heart' => .12, 'base' => 0], 'volatility' => .94, 'intensity' => .85, 'sharpness' => .60,
             'cost' => 130, 'allergens' => ['limonene' => .88],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 9.0],
             'role' => '柑橘头香·多汁', 'desc' => '苦甜柚香，清新但挥发快。'],

            // ---------- 柑橘替代：无致敏合成香基（贵一些，但免声明） ----------
            ['id' => 'M10', 'name' => '清橘香基 CT-21', 'en' => 'Citrus Accord CT-21 (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => .92, 'green' => .10, 'floral' => .05, 'fruity' => .12, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => .06, 'spicy' => 0, 'aldehyde' => .05],
             'layer' => ['top' => .70, 'heart' => .30, 'base' => 0], 'volatility' => .82, 'intensity' => .95, 'sharpness' => .22,
             'cost' => 180, 'allergens' => [],
             'limits' => ['edp' => 30.0, 'edt' => 30.0, 'lotion' => 15.0, 'shampoo' => 20.0],
             'role' => '柑橘替代·柔顺免声明', 'desc' => '重组甜橙香气，去掉萜烯刺感，无标签致敏物。'],
            ['id' => 'M11', 'name' => '柑橘浓缩 CIT-Clean', 'en' => 'Citrus Clean Concentrate (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => .88, 'green' => .08, 'floral' => .08, 'fruity' => .25, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => .05, 'sweet' => .10, 'spicy' => 0, 'aldehyde' => .04],
             'layer' => ['top' => .55, 'heart' => .40, 'base' => .05], 'volatility' => .70, 'intensity' => .90, 'sharpness' => .18,
             'cost' => 240, 'allergens' => [],
             'limits' => ['edp' => 25.0, 'edt' => 25.0, 'lotion' => 12.0, 'shampoo' => 18.0],
             'role' => '柑橘替代·圆润持久', 'desc' => '柑橘带果香与微弱底韵，挥发更慢，留香更好。'],
            ['id' => 'M12', 'name' => '青柠香基 Lime-Fresh', 'en' => 'Lime Fresh Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => .90, 'green' => .35, 'floral' => 0, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => 0, 'spicy' => .05, 'aldehyde' => .10],
             'layer' => ['top' => .80, 'heart' => .20, 'base' => 0], 'volatility' => .88, 'intensity' => .90, 'sharpness' => .30,
             'cost' => 160, 'allergens' => [],
             'limits' => ['edp' => 25.0, 'edt' => 25.0, 'lotion' => 12.0, 'shampoo' => 18.0],
             'role' => '青柠替代·清冽', 'desc' => '青柠皮与叶的清酸，比天然柠檬油柔和。'],

            // ---------- 青绿 ----------
            ['id' => 'M13', 'name' => '青叶醇（顺-3-己烯醇）', 'en' => 'cis-3-Hexenol', 'kind' => '合成单体',
             'vector' => ['citrus' => .10, 'green' => .95, 'floral' => .10, 'fruity' => 0, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => 0, 'spicy' => 0, 'aldehyde' => .10],
             'layer' => ['top' => .80, 'heart' => .20, 'base' => 0], 'volatility' => .75, 'intensity' => 1.00, 'sharpness' => .50,
             'cost' => 300, 'allergens' => [],
             'limits' => ['edp' => 5.0, 'edt' => 5.0, 'lotion' => 2.0, 'shampoo' => 3.0],
             'role' => '青绿·新鲜叶片', 'desc' => '刚揉碎的青叶气息，扩散强，用量需克制。'],
            ['id' => 'M14', 'name' => '无花果叶香基 Fig-Leaf', 'en' => 'Fig Leaf Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => .80, 'floral' => .20, 'fruity' => .15, 'woody_dry' => .10, 'woody_cream' => 0, 'musk' => .05, 'sweet' => .05, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .35, 'heart' => .55, 'base' => .10], 'volatility' => .60, 'intensity' => .80, 'sharpness' => .30,
             'cost' => 380, 'allergens' => [],
             'limits' => ['edp' => 10.0, 'edt' => 10.0, 'lotion' => 4.0, 'shampoo' => 6.0],
             'role' => '青绿·柔和奶叶', 'desc' => '无花果叶的青绿带椰奶感，比青叶醇圆润。'],

            // ---------- 花香（含芳樟醇/香叶油等致敏原料与免声明替代） ----------
            ['id' => 'M20', 'name' => '芳樟醇', 'en' => 'Linalool', 'kind' => '合成单体',
             'vector' => ['citrus' => .15, 'green' => .25, 'floral' => .70, 'fruity' => .05, 'woody_dry' => 0, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .10, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .55, 'heart' => .40, 'base' => .05], 'volatility' => .72, 'intensity' => .80, 'sharpness' => .35,
             'cost' => 120, 'allergens' => ['linalool' => 1.0],
             'limits' => ['edp' => 20.0, 'edt' => 20.0, 'lotion' => 8.0, 'shampoo' => 12.0],
             'role' => '花香·廉价通用', 'desc' => '清新铃兰-薰衣草花香，本身即标签致敏物。'],
            ['id' => 'M21', 'name' => '乙酸芳樟酯', 'en' => 'Linalyl Acetate', 'kind' => '合成单体',
             'vector' => ['citrus' => .20, 'green' => .15, 'floral' => .60, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .12, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .45, 'heart' => .50, 'base' => .05], 'volatility' => .65, 'intensity' => .70, 'sharpness' => .20,
             'cost' => 150, 'allergens' => [],
             'limits' => ['edp' => 20.0, 'edt' => 20.0, 'lotion' => 8.0, 'shampoo' => 12.0],
             'role' => '花香·佛手柑样柔和', 'desc' => '芳樟醇的酯，更甜更柔和，不在虚构致敏清单。'],
            ['id' => 'M22', 'name' => '玫瑰醇（合成）', 'en' => 'Rhodinol (synthetic)', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => .10, 'floral' => .90, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => .10, 'musk' => .05, 'sweet' => .10, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .20, 'heart' => .70, 'base' => .10], 'volatility' => .45, 'intensity' => .85, 'sharpness' => .20,
             'cost' => 420, 'allergens' => [],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 8.0],
             'role' => '玫瑰花香·干净', 'desc' => '玫瑰花瓣蜜香，中调主力，无致敏标记。'],
            ['id' => 'M23', 'name' => '香叶油（埃及）', 'en' => 'Geranium Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .05, 'green' => .30, 'floral' => .80, 'fruity' => .05, 'woody_dry' => .10, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .05, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .25, 'heart' => .65, 'base' => .10], 'volatility' => .55, 'intensity' => .85, 'sharpness' => .35,
             'cost' => 350, 'allergens' => ['geraniol' => .35],
             'limits' => ['edp' => 8.0, 'edt' => 8.0, 'lotion' => 3.0, 'shampoo' => 6.0],
             'role' => '花香·玫瑰叶', 'desc' => '玫瑰与绿叶的复合香，含香叶醇。'],
            ['id' => 'M24', 'name' => '茉莉香基 JAS-9', 'en' => 'Jasmine Accord JAS-9 (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => .15, 'floral' => .95, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => .10, 'musk' => .10, 'sweet' => .15, 'spicy' => 0, 'aldehyde' => .10],
             'layer' => ['top' => .15, 'heart' => .75, 'base' => .10], 'volatility' => .50, 'intensity' => 1.00, 'sharpness' => .25,
             'cost' => 700, 'allergens' => [],
             'limits' => ['edp' => 10.0, 'edt' => 10.0, 'lotion' => 4.0, 'shampoo' => 6.0],
             'role' => '茉莉花香·强效', 'desc' => '模拟大花茉莉的吲哚底韵，扩散强，免声明。'],
            ['id' => 'M25', 'name' => '铃兰香基 Muguet-3', 'en' => 'Muguet Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => .10, 'green' => .20, 'floral' => .90, 'fruity' => 0, 'woody_dry' => 0, 'woody_cream' => .05, 'musk' => .05, 'sweet' => .05, 'spicy' => 0, 'aldehyde' => .05],
             'layer' => ['top' => .30, 'heart' => .65, 'base' => .05], 'volatility' => .55, 'intensity' => .90, 'sharpness' => .20,
             'cost' => 320, 'allergens' => [],
             'limits' => ['edp' => 15.0, 'edt' => 15.0, 'lotion' => 6.0, 'shampoo' => 10.0],
             'role' => '铃兰花香·清新', 'desc' => '山谷百合的清亮花香，适合提亮中调。'],

            // ---------- 干木（偏干、铅笔屑感） ----------
            ['id' => 'M30', 'name' => '大西洋雪松油', 'en' => 'Cedarwood Atlas Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => 0, 'green' => .10, 'floral' => 0, 'fruity' => 0, 'woody_dry' => .95, 'woody_cream' => .10, 'musk' => .05, 'sweet' => 0, 'spicy' => .05, 'aldehyde' => 0],
             'layer' => ['top' => .10, 'heart' => .45, 'base' => .45], 'volatility' => .42, 'intensity' => .80, 'sharpness' => .30,
             'cost' => 110, 'allergens' => [],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 8.0],
             'role' => '干木·廉价主力', 'desc' => '干燥铅笔/衣柜木香气，价格低，偏干。'],
            ['id' => 'M31', 'name' => '香根草油（海地）', 'en' => 'Vetiver Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => 0, 'green' => .15, 'floral' => 0, 'fruity' => 0, 'woody_dry' => .90, 'woody_cream' => .15, 'musk' => .10, 'sweet' => .05, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .30, 'base' => .65], 'volatility' => .22, 'intensity' => .90, 'sharpness' => .25,
             'cost' => 460, 'allergens' => [],
             'limits' => ['edp' => 8.0, 'edt' => 8.0, 'lotion' => 3.0, 'shampoo' => 6.0],
             'role' => '干木·泥土定香', 'desc' => '草根与湿土的厚重底香，留香长但显干苦。'],
            ['id' => 'M32', 'name' => '柏木油', 'en' => 'Cypress Oil', 'kind' => '天然精油',
             'vector' => ['citrus' => .05, 'green' => .20, 'floral' => 0, 'fruity' => 0, 'woody_dry' => .85, 'woody_cream' => .05, 'musk' => 0, 'sweet' => 0, 'spicy' => .05, 'aldehyde' => .05],
             'layer' => ['top' => .15, 'heart' => .50, 'base' => .35], 'volatility' => .40, 'intensity' => .75, 'sharpness' => .35,
             'cost' => 140, 'allergens' => [],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 8.0],
             'role' => '干木·青绿', 'desc' => '柏树的清苦木气，带针叶青绿。'],
            ['id' => 'M33', 'name' => '铅笔屑香基 Cedar-Shaving', 'en' => 'Cedar Shaving Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => .05, 'floral' => 0, 'fruity' => 0, 'woody_dry' => .95, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .05, 'spicy' => .10, 'aldehyde' => .10],
             'layer' => ['top' => .20, 'heart' => .55, 'base' => .25], 'volatility' => .50, 'intensity' => .90, 'sharpness' => .45,
             'cost' => 150, 'allergens' => [],
             'limits' => ['edp' => 15.0, 'edt' => 15.0, 'lotion' => 6.0, 'shampoo' => 10.0],
             'role' => '干木·铅笔屑（评语雷区）', 'desc' => '刻意还原刨铅笔的干涩木屑感，正是“木香偏干”的来源。'],

            // ---------- 润木（檀香系，贵/便宜替代并存） ----------
            ['id' => 'M40', 'name' => '檀香醇（合成）', 'en' => 'Sandalwood Alcohol (synthetic)', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => 0, 'woody_dry' => .10, 'woody_cream' => .95, 'musk' => .25, 'sweet' => .15, 'spicy' => .05, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .35, 'base' => .60], 'volatility' => .18, 'intensity' => .90, 'sharpness' => .10,
             'cost' => 680, 'allergens' => [],
             'limits' => ['edp' => 15.0, 'edt' => 15.0, 'lotion' => 6.0, 'shampoo' => 10.0],
             'role' => '润木·标准奶香檀', 'desc' => '温和奶油檀香，圆润持久，价格中等偏上。'],
            ['id' => 'M41', 'name' => '檀香精油（澳洲）', 'en' => 'Sandalwood Oil (Australian)', 'kind' => '天然精油',
             'vector' => ['citrus' => 0, 'green' => .05, 'floral' => .05, 'fruity' => 0, 'woody_dry' => .05, 'woody_cream' => .90, 'musk' => .30, 'sweet' => .20, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .30, 'base' => .65], 'volatility' => .15, 'intensity' => .85, 'sharpness' => .08,
             'cost' => 1900, 'allergens' => [],
             'limits' => ['edp' => 10.0, 'edt' => 10.0, 'lotion' => 4.0, 'shampoo' => 6.0],
             'role' => '润木·顶级昂贵', 'desc' => '真实檀香油，层次最好但单价极高。'],
            ['id' => 'M42', 'name' => '奶香檀替代 Sandal-S', 'en' => 'Sandal Cream Substitute (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => .05, 'woody_dry' => .10, 'woody_cream' => .85, 'musk' => .20, 'sweet' => .25, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .40, 'base' => .55], 'volatility' => .20, 'intensity' => .85, 'sharpness' => .10,
             'cost' => 260, 'allergens' => [],
             'limits' => ['edp' => 20.0, 'edt' => 20.0, 'lotion' => 8.0, 'shampoo' => 12.0],
             'role' => '润木·高性价比替代', 'desc' => '奶油檀香与微量奶香，气味接近 M40/M41，成本大幅下降。'],
            ['id' => 'M43', 'name' => '香豆素', 'en' => 'Coumarin', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .10, 'fruity' => 0, 'woody_dry' => .15, 'woody_cream' => .40, 'musk' => .10, 'sweet' => .70, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .45, 'base' => .50], 'volatility' => .35, 'intensity' => .70, 'sharpness' => .20,
             'cost' => 150, 'allergens' => ['coumarin' => 1.0],
             'limits' => ['edp' => 3.0, 'edt' => 4.0, 'lotion' => 1.0, 'shampoo' => 2.0],
             'role' => '干草甜木·廉价但受限', 'desc' => '零陵香豆/干草香，甜暖木调，本身为标签致敏物且限量严格。'],

            // ---------- 麝香 / 琥珀 / 定香 ----------
            ['id' => 'M50', 'name' => '合成麝香 T（麝香-T 型）', 'en' => 'Synthetic Musk T (fictional)', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => 0, 'woody_dry' => .05, 'woody_cream' => .10, 'musk' => .95, 'sweet' => .10, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => 0, 'heart' => .20, 'base' => .80], 'volatility' => .12, 'intensity' => .75, 'sharpness' => .05,
             'cost' => 320, 'allergens' => [],
             'limits' => ['edp' => 20.0, 'edt' => 20.0, 'lotion' => 8.0, 'shampoo' => 12.0],
             'role' => '麝香·干净定香', 'desc' => '细腻贴肤麝香，极强定香，无致敏标记。'],
            ['id' => 'M51', 'name' => '降龙涎香醚', 'en' => 'Ambroxan', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => .05, 'floral' => 0, 'fruity' => 0, 'woody_dry' => .10, 'woody_cream' => .20, 'musk' => .90, 'sweet' => .05, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => 0, 'heart' => .15, 'base' => .85], 'volatility' => .10, 'intensity' => .90, 'sharpness' => .05,
             'cost' => 1200, 'allergens' => [],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 8.0],
             'role' => '琥珀龙涎·顶级定香', 'desc' => '温暖琥珀-龙涎底韵，留香极佳，单价高。'],
            ['id' => 'M52', 'name' => '琥珀香基 Amber-8', 'en' => 'Amber Accord Amber-8 (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => .05, 'woody_dry' => .10, 'woody_cream' => .30, 'musk' => .70, 'sweet' => .40, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .30, 'base' => .65], 'volatility' => .15, 'intensity' => .85, 'sharpness' => .08,
             'cost' => 240, 'allergens' => [],
             'limits' => ['edp' => 20.0, 'edt' => 20.0, 'lotion' => 8.0, 'shampoo' => 12.0],
             'role' => '琥珀·廉价暖底', 'desc' => '琥珀、树脂与微甜的复合底香，M43 香豆素的免声明替代之一。'],
            ['id' => 'M53', 'name' => '橡苔浸膏', 'en' => 'Oakmoss Absolute', 'kind' => '天然浸膏',
             'vector' => ['citrus' => 0, 'green' => .30, 'floral' => .05, 'fruity' => 0, 'woody_dry' => .60, 'woody_cream' => .10, 'musk' => .10, 'sweet' => .05, 'spicy' => .05, 'aldehyde' => .05],
             'layer' => ['top' => .05, 'heart' => .35, 'base' => .60], 'volatility' => .18, 'intensity' => 1.00, 'sharpness' => .40,
             'cost' => 950, 'allergens' => ['oakmoss' => .04],
             'limits' => ['edp' => 0.8, 'edt' => 1.0, 'lotion' => 0.25, 'shampoo' => 1.2],
             'role' => '苔香·严格限量', 'desc' => '潮湿苔藓与泥土气息，含受限致敏复合物，类别限量极低。'],

            // ---------- 甜香 / 美食 ----------
            ['id' => 'M60', 'name' => '香兰素', 'en' => 'Vanillin', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => .05, 'woody_dry' => 0, 'woody_cream' => .10, 'musk' => .05, 'sweet' => .95, 'spicy' => .05, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .35, 'base' => .60], 'volatility' => .16, 'intensity' => .90, 'sharpness' => .10,
             'cost' => 180, 'allergens' => [],
             'limits' => ['edp' => 10.0, 'edt' => 10.0, 'lotion' => 4.0, 'shampoo' => 6.0],
             'role' => '香草甜香·廉价', 'desc' => '经典香草奶油甜，便宜且留香长。'],
            ['id' => 'M61', 'name' => '香草净油（马达加斯加）', 'en' => 'Vanilla Absolute', 'kind' => '天然净油',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => .10, 'woody_dry' => 0, 'woody_cream' => .20, 'musk' => .10, 'sweet' => .90, 'spicy' => .05, 'aldehyde' => 0],
             'layer' => ['top' => .05, 'heart' => .30, 'base' => .65], 'volatility' => .12, 'intensity' => .80, 'sharpness' => .08,
             'cost' => 1400, 'allergens' => [],
             'limits' => ['edp' => 6.0, 'edt' => 6.0, 'lotion' => 2.5, 'shampoo' => 4.0],
             'role' => '香草·顶级', 'desc' => '天然香草的深邃甜香，价格昂贵。'],
            ['id' => 'M62', 'name' => '焦糖美食香基 Gourmand-C', 'en' => 'Gourmand Caramel Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => 0, 'fruity' => .30, 'woody_dry' => 0, 'woody_cream' => .10, 'musk' => .10, 'sweet' => .95, 'spicy' => .10, 'aldehyde' => 0],
             'layer' => ['top' => .10, 'heart' => .45, 'base' => .45], 'volatility' => .20, 'intensity' => .95, 'sharpness' => .15,
             'cost' => 220, 'allergens' => [],
             'limits' => ['edp' => 12.0, 'edt' => 12.0, 'lotion' => 5.0, 'shampoo' => 8.0],
             'role' => '美食甜香·焦糖', 'desc' => '焦糖、太妃与烤杏仁的甜食感。'],

            // ---------- 辛香 / 醛香（冲感来源） ----------
            ['id' => 'M70', 'name' => '丁香酚', 'en' => 'Eugenol', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => .05, 'floral' => .20, 'fruity' => 0, 'woody_dry' => .10, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .10, 'spicy' => .90, 'aldehyde' => .05],
             'layer' => ['top' => .25, 'heart' => .55, 'base' => .20], 'volatility' => .50, 'intensity' => 1.00, 'sharpness' => .60,
             'cost' => 160, 'allergens' => ['eugenol' => 1.0],
             'limits' => ['edp' => 2.0, 'edt' => 2.5, 'lotion' => 0.5, 'shampoo' => 1.5],
             'role' => '辛香·丁香', 'desc' => '浓烈丁香辛香，本身为致敏物，限量低。'],
            ['id' => 'M71', 'name' => '肉桂醛', 'en' => 'Cinnamaldehyde', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => 0, 'fruity' => .05, 'woody_dry' => .05, 'woody_cream' => 0, 'musk' => 0, 'sweet' => .15, 'spicy' => .95, 'aldehyde' => .20],
             'layer' => ['top' => .30, 'heart' => .50, 'base' => .20], 'volatility' => .45, 'intensity' => 1.10, 'sharpness' => .80,
             'cost' => 200, 'allergens' => ['cinnamal' => 1.0],
             'limits' => ['edp' => 1.0, 'edt' => 1.2, 'lotion' => 0.3, 'shampoo' => 0.8],
             'role' => '辛香·肉桂·强刺激', 'desc' => '灼热肉桂气息，皮肤刺激性强，法规限量极严。'],
            ['id' => 'M72', 'name' => '醛香 C-11（脂肪醛香基）', 'en' => 'Aldehyde C-11 Accord (fictional)', 'kind' => '合成香基',
             'vector' => ['citrus' => .30, 'green' => .05, 'floral' => .10, 'fruity' => 0, 'woody_dry' => 0, 'woody_cream' => 0, 'musk' => 0, 'sweet' => 0, 'spicy' => .05, 'aldehyde' => .95],
             'layer' => ['top' => .85, 'heart' => .15, 'base' => 0], 'volatility' => .90, 'intensity' => 1.25, 'sharpness' => .95,
             'cost' => 210, 'allergens' => [],
             'limits' => ['edp' => 3.0, 'edt' => 3.0, 'lotion' => 1.0, 'shampoo' => 2.0],
             'role' => '醛香·经典冲鼻', 'desc' => '经典醛香的肥皂-金属冲刺感，“前调太冲”的主要贡献者。'],
            ['id' => 'M73', 'name' => '茴香脑', 'en' => 'Anethole', 'kind' => '合成单体',
             'vector' => ['citrus' => 0, 'green' => 0, 'floral' => .05, 'fruity' => .05, 'woody_dry' => 0, 'woody_cream' => .05, 'musk' => 0, 'sweet' => .30, 'spicy' => .70, 'aldehyde' => 0],
             'layer' => ['top' => .35, 'heart' => .50, 'base' => .15], 'volatility' => .55, 'intensity' => .90, 'sharpness' => .50,
             'cost' => 170, 'allergens' => [],
             'limits' => ['edp' => 4.0, 'edt' => 4.0, 'lotion' => 1.5, 'shampoo' => 3.0],
             'role' => '辛香·茴香甘草', 'desc' => '甜茴香与甘草气息，比肉桂温和。'],

            // ---------- 虚构中性载体 / 余量基底 ----------
            ['id' => 'M99', 'name' => '中性定香载体 B-00', 'en' => 'Neutral Fixative Carrier B-00 (fictional)', 'kind' => '虚拟载体',
             'vector' => ['citrus' => .02, 'green' => .02, 'floral' => .02, 'fruity' => .02, 'woody_dry' => .02, 'woody_cream' => .02, 'musk' => .05, 'sweet' => .02, 'spicy' => 0, 'aldehyde' => 0],
             'layer' => ['top' => .10, 'heart' => .30, 'base' => .60], 'volatility' => .10, 'intensity' => .12, 'sharpness' => 0,
             'cost' => 38, 'allergens' => [],
             'limits' => ['edp' => 100.0, 'edt' => 100.0, 'lotion' => 100.0, 'shampoo' => 100.0],
             'role' => '无嗅载体·配方余量', 'desc' => '虚构的低气味合成载体兼定香基底，用于补足配方 100% 与拉低挥发指数。'],
        ];
    }

    /** 初始小样配方（评香师手工 V0，百分数，合计 100） */
    public static function presets(): array
    {
        return [
            'seed_natural' => [
                'id' => 'seed_natural',
                'name' => '雾林晨露 · 手工小样 V0（天然原料为主）',
                'category' => 'edp',
                'shares_pct' => [
                    'M01' => 10.0, 'M02' => 5.0, 'M03' => 2.0,
                    'M20' => 3.0,
                    'M43' => 2.5,
                    'M30' => 7.0, 'M31' => 2.5, 'M33' => 3.0,
                    'M40' => 4.0,
                    'M50' => 5.0,
                    'M60' => 3.0,
                    'M53' => 0.7,
                    'M72' => 1.2,
                    'M13' => 1.0,
                    'M99' => 50.1,
                ],
                'story' => '评香师按“柑橘-干木-麝香”构思的第一版小样：天然柑橘与干木占比高，含多种致敏原料，前调锋利、木调偏干、留香偏短。',
            ],
        ];
    }

    /** @return array<string,array> 以 id 为键的原料表 */
    public static function materialsById(): array
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::materials() as $m) {
                $map[$m['id']] = $m;
            }
        }
        return $map;
    }

    public static function category(string $id): array
    {
        $cats = self::categories();
        if (!isset($cats[$id])) {
            throw new \InvalidArgumentException("未知产品类别: {$id}");
        }
        return $cats[$id];
    }

    public static function preset(string $id): array
    {
        $presets = self::presets();
        if (!isset($presets[$id])) {
            throw new \InvalidArgumentException("未知初始配方: {$id}");
        }
        return $presets[$id];
    }
}
