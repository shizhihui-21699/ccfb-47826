<?php
declare(strict_types=1);

namespace Perfume\Comment;

use Perfume\FeatureModel;

/**
 * 中文评语文本 → 香调调整指令的规则模型（离线、确定性、可解释）。
 *
 * 设计：
 *  - 评语先按标点切分句段，每条“症状短语 → 指标增量”规则在【句段内】匹配，
 *    程度副词（太/非常/有点/稍微…）只影响同一句段内命中的规则，避免跨症状放大；
 *  - 同一指标被多条规则/多个句段命中时，取位移最大的一条作为本轮指令
 *    （重复证据保留在 evidence 中），防止多规则叠加导致单轮过冲；
 *    跨轮收敛由多轮迭代 + 锁定机制保证；
 *  - 额外识别“满意/别动”类表扬分句，给出建议锁定的维度。
 *
 * 这是系统在无外部大模型时的默认“评语模型”；LlmInterpreter 可替换它，
 * 两者输出同构，求解器不关心指令来源。
 */
final class RuleBasedInterpreter implements InterpreterInterface
{
    private const STRONG = ['非常', '特别', '极其', '格外', '十分', '很', '太', '超', '巨', '严重', '厉害'];
    private const WEAK = ['有点', '一点儿', '一点', '稍微', '稍许', '些许', '微微', '比较', '些'];

    /**
     * 症状规则表。delta 为指标单位（与 FeatureModel 系数尺度一致，对应“普通强度”一次调整）。
     * @return array<int,array{id:string,name:string,phrases:array<int,string>,directives:array<int,array{metric:string,delta:float,weight?:float,note:string}>}>
     */
    public function rules(): array
    {
        return [
            [
                'id' => 'sharp_harsh',
                'name' => '前调冲鼻/刺激',
                'phrases' => ['太冲', '很冲', '好冲', '冲鼻', '刺鼻', '冲得', '有点冲', '冲了', '刺激', '呛鼻', '呛人', '冲'],
                'directives' => [
                    ['metric' => 'sharp', 'delta' => -0.10, 'note' => '降低前调冲度（减少高挥发强刺激原料）'],
                    ['metric' => 'acc_aldehyde', 'delta' => -0.05, 'note' => '减弱醛香冲刺感'],
                    ['metric' => 'top_strength', 'delta' => -0.04, 'note' => '略收前调扩散'],
                ],
            ],
            [
                'id' => 'citrus_peel',
                'name' => '柑橘皮刺/削皮水感',
                'phrases' => ['橘子皮', '桔子皮', '橙皮', '橘皮', '削皮', '果皮', '橙子皮', '橘子皮味', '橙皮水', '削皮水'],
                'directives' => [
                    ['metric' => 'sharp', 'delta' => -0.12, 'note' => '去掉果皮般的刺感，改用柔顺柑橘香基'],
                    ['metric' => 'acc_citrus', 'delta' => 0.06, 'note' => '保留柑橘主题但换成圆润表达'],
                ],
            ],
            [
                'id' => 'citrus_weak',
                'name' => '柑橘主题不足',
                'phrases' => ['柑橘不够', '柑橘味弱', '柑橘淡', '柑橘不明显', '柑橘没了', '柑橘感弱', '橘子味淡', '橘子味弱', '桔子味淡', '柠檬味弱', '柠檬不够', '柠檬淡', '前调没有柑橘'],
                'directives' => [
                    ['metric' => 'acc_citrus', 'delta' => 0.14, 'weight' => 4.5, 'note' => '补强柑橘香调'],
                    ['metric' => 'top_strength', 'delta' => 0.04, 'note' => '补强前调存在感'],
                ],
            ],
            [
                'id' => 'woody_dry',
                'name' => '木香偏干/铅笔屑',
                'phrases' => ['木香偏干', '木香太干', '木质偏干', '木质太干', '木头味干', '木香干', '木头干', '太干', '偏干', '干木头', '干木', '铅笔屑', '铅笔', '木屑', '木头发柴', '发柴', '干涩', '木屑味'],
                'directives' => [
                    ['metric' => 'acc_woody_dry', 'delta' => -0.13, 'note' => '减少干涩干木（雪松/铅笔屑香基）'],
                    ['metric' => 'acc_woody_cream', 'delta' => 0.13, 'note' => '增加奶油润木（檀香系）'],
                    ['metric' => 'creaminess', 'delta' => 0.09, 'note' => '提升整体圆润度'],
                ],
            ],
            [
                'id' => 'woody_creamy_want',
                'name' => '想要更温润/奶香檀香',
                'phrases' => ['润一点', '更润', '润些', '温润', '滋润', '奶香', '奶油', '檀香感不够', '檀香不够', '檀香再', '暖一点', '温暖一点', '木调太硬', '木香太硬', '木质太硬', '柔和一点', '柔顺一点', '温润一点'],
                'directives' => [
                    ['metric' => 'acc_woody_cream', 'delta' => 0.14, 'weight' => 4.5, 'note' => '增加奶香檀香的润木表达'],
                    ['metric' => 'creaminess', 'delta' => 0.09, 'note' => '增加奶油圆润感'],
                    ['metric' => 'acc_sweet', 'delta' => 0.05, 'note' => '以微甜烘托温润'],
                    ['metric' => 'acc_woody_dry', 'delta' => -0.05, 'note' => '压一点干木棱角'],
                ],
            ],
            [
                'id' => 'longevity_short',
                'name' => '留香不足',
                'phrases' => ['留香不够', '留香短', '留香时间短', '留香时间', '留香差', '留香不行', '留香不好', '不持久', '持久不够', '持久度差', '持久度不够', '留不住', '下午就没', '上午就没', '一会儿就没', '就没味', '就没味道', '没味道了', '很快就散', '散得快'],
                'directives' => [
                    ['metric' => 'vol_index', 'delta' => -0.11, 'weight' => 5.0, 'note' => '降低高挥发原料占比，延长留香'],
                    ['metric' => 'base_strength', 'delta' => 0.09, 'note' => '加厚后调定香'],
                ],
            ],
            [
                'id' => 'base_weak',
                'name' => '尾调/后调太薄',
                'phrases' => ['尾调短', '尾调弱', '尾调太薄', '尾调薄', '后调弱', '后调薄', '后调不够', '后调不明显', '尾调不明显', '底味薄', '底味弱', '尾调没东西', '后调没东西'],
                'directives' => [
                    ['metric' => 'base_strength', 'delta' => 0.13, 'weight' => 4.5, 'note' => '补强后调结构'],
                    ['metric' => 'acc_musk', 'delta' => 0.06, 'note' => '增加麝香琥珀类定香底'],
                ],
            ],
            [
                'id' => 'base_thicker',
                'name' => '希望尾调更厚',
                'phrases' => ['再厚一点', '厚一点', '厚些', '加厚', '更厚', '尾调厚', '后调厚', '底更厚', '厚实一点', '厚实', '再厚', '尾调再厚', '后调再厚'],
                'directives' => [
                    ['metric' => 'base_strength', 'delta' => 0.10, 'weight' => 4.0, 'note' => '在成本约束下加厚后调'],
                    ['metric' => 'acc_musk', 'delta' => 0.05, 'note' => '增加琥珀麝香底韵'],
                ],
            ],
            [
                'id' => 'sweet_too',
                'name' => '过甜/甜腻',
                'phrases' => ['太甜', '甜腻', '太腻', '腻', '甜度太高', '太甜了', '甜得发腻', '齁', '甜过头'],
                'directives' => [
                    ['metric' => 'acc_sweet', 'delta' => -0.13, 'note' => '削减甜香/美食原料'],
                    ['metric' => 'creaminess', 'delta' => -0.05, 'note' => '降低奶油感'],
                ],
            ],
            [
                'id' => 'floral_weak',
                'name' => '花香不足',
                'phrases' => ['花香不够', '花味淡', '花香弱', '花香淡', '花香不明显', '花香味不够', '玫瑰味弱', '玫瑰不够', '茉莉不够', '花味不够'],
                'directives' => [
                    ['metric' => 'acc_floral', 'delta' => 0.15, 'weight' => 4.5, 'note' => '补强花香调'],
                ],
            ],
            [
                'id' => 'too_strong',
                'name' => '整体太浓',
                'phrases' => ['太浓', '味道太重', '香气太重', '香味太浓', '浓得', '太香了', '香太强', '味道太冲', '熏人', '头晕'],
                'directives' => [
                    ['metric' => 'impact', 'delta' => -0.11, 'note' => '降低整体香气强度（增加载体余量）'],
                    ['metric' => 'top_strength', 'delta' => -0.04, 'note' => '收前调'],
                    ['metric' => 'heart_strength', 'delta' => -0.04, 'note' => '收中调'],
                ],
            ],
            [
                'id' => 'too_weak',
                'name' => '整体太淡/扩散弱',
                'phrases' => ['太淡', '味道淡', '香味淡', '香气弱', '不够香', '太轻', '扩散弱', '扩散差', '闻不到', '没扩散'],
                'directives' => [
                    ['metric' => 'impact', 'delta' => 0.13, 'weight' => 4.0, 'note' => '提高整体香气强度'],
                    ['metric' => 'top_strength', 'delta' => 0.04, 'note' => '增强扩散'],
                ],
            ],
            [
                'id' => 'alcohol_feel',
                'name' => '酒精/溶剂感',
                'phrases' => ['酒精味', '酒精感', '酒味重', '酒精', '溶剂味', '溶剂感', '化工味', '化学味'],
                'directives' => [
                    ['metric' => 'sharp', 'delta' => -0.07, 'note' => '降低高挥发冲刺组分以弱化酒精/溶剂感'],
                    ['metric' => 'vol_index', 'delta' => -0.04, 'note' => '减少高挥发原料'],
                ],
            ],
            [
                'id' => 'cost_pressure',
                'name' => '成本压力/要求降价',
                'phrases' => ['成本高', '成本太高', '成本还是高', '成本还是偏高', '成本偏高', '成本高了', '太贵', '价格高', '价钱高', '预算', '成本压', '压成本', '降低成本', '成本降', '成本往下', '便宜点', '便宜一些', '再便宜', '造价高', '成本控制', '砍预算', '预算砍', '客户压价', '报价高'],
                'directives' => [
                    ['metric' => 'formula_cost', 'delta' => -60.0, 'weight' => 6.0, 'note' => '配方成本目标下调约 60 元/kg，并提高成本优化权重'],
                ],
            ],
        ];
    }

    /** 表扬/锁定线索：分句 → 建议锁定的指标组 */
    private const PRAISE_WORDS = ['满意', '不错', '可以', '喜欢', '很好', '挺好', '舒服', '到位', '就这样', '别动', '别改', '不要动', '保持', '满意了', '赞', '高级了', '对味'];

    /** @var array<int,array{aspect:string,label:string,keywords:array<int,string>,metrics:array<int,string>}> */
    private const ASPECTS = [
        ['aspect' => 'top_soft', 'label' => '前调柔和不冲', 'keywords' => ['前调', '头香', '开场', '第一下'], 'metrics' => ['sharp', 'top_strength', 'acc_aldehyde']],
        ['aspect' => 'citrus', 'label' => '柑橘表现', 'keywords' => ['柑橘', '橘子', '桔子', '橙', '柠檬', '柚'], 'metrics' => ['acc_citrus']],
        ['aspect' => 'floral', 'label' => '花香表现', 'keywords' => ['花', '玫瑰', '茉莉', '铃兰'], 'metrics' => ['acc_floral']],
        ['aspect' => 'woody', 'label' => '木调润度', 'keywords' => ['木', '檀香', '雪松', '香根', '柏'], 'metrics' => ['acc_woody_dry', 'acc_woody_cream', 'creaminess']],
        ['aspect' => 'longevity', 'label' => '留香/后调', 'keywords' => ['留香', '持久', '尾调', '后调', '底调', '定香'], 'metrics' => ['vol_index', 'base_strength', 'acc_musk']],
        ['aspect' => 'sweet', 'label' => '甜香平衡', 'keywords' => ['甜', '香草', '焦糖'], 'metrics' => ['acc_sweet', 'creaminess']],
    ];

    public function interpret(string $comment, array $context = []): Interpretation
    {
        $text = trim($comment);
        if ($text === '') {
            return new Interpretation('rule-v1', $text, [], [], [], ['空评语：未产生任何调整指令']);
        }

        // 按标点切分句段，规则在句段内匹配（程度系数也按句段计算）
        $clauses = preg_split('/[，。！？；、,;!?\n\r]+/u', $text) ?: [$text];

        // metric => 合并后的指令
        $merged = [];
        $evidence = [];
        $hitRuleIds = [];

        foreach ($clauses as $clause) {
            $clause = trim($clause);
            if ($clause === '') {
                continue;
            }
            $boost = $this->intensityBoost($clause);
            $matchText = $this->normalizeForMatch($clause);
            foreach ($this->rules() as $rule) {
                $hitPhrase = $this->matchPhrase($matchText, $rule['phrases']);
                if ($hitPhrase === null) {
                    continue;
                }
                $hitRuleIds[$rule['id']] = true;
                $evidence[] = "『{$hitPhrase}』→ {$rule['name']}" . ($boost !== 1.0 ? "（程度×{$boost}）" : '');

                foreach ($rule['directives'] as $d) {
                    $key = $d['metric'];
                    $delta = $d['delta'] * $boost;
                    if (!isset($merged[$key])) {
                        $merged[$key] = [
                            'metric' => $key,
                            'delta' => 0.0,           // 取最强一条（带符号）
                            'abs' => 0.0,
                            'weight' => $d['weight'] ?? 4.0,
                            'evidence' => [],
                            'notes' => [],
                            'rules' => [],
                        ];
                    }
                    $m = &$merged[$key];
                    if (abs($delta) > $m['abs'] + 1e-12) {
                        $m['delta'] = $delta;
                        $m['abs'] = abs($delta);
                    }
                    $m['weight'] = max($m['weight'], $d['weight'] ?? 4.0);
                    $m['evidence'][] = $hitPhrase;
                    $m['notes'][] = $d['note'];
                    $m['rules'][] = $rule['id'];
                    unset($m);
                }
            }
        }

        $out = [];
        foreach ($merged as $m) {
            $delta = $m['delta'];
            if ($m['metric'] !== 'formula_cost') {
                // 单轮单指标位移安全限幅
                $delta = max(-0.28, min(0.28, $delta));
                $delta = round($delta, 4);
            } else {
                $delta = round($delta, 1);
            }
            $label = FeatureModel::label($m['metric']);
            $out[] = [
                'metric' => $m['metric'],
                'label' => $label,
                'delta' => $delta,
                'weight' => $m['weight'],
                'direction' => $delta < 0 ? '下调' : '上调',
                'evidence' => array_values(array_unique($m['evidence'])),
                'note' => implode('；', array_values(array_unique($m['notes']))),
                'rules' => array_values(array_unique($m['rules'])),
            ];
        }

        $praise = $this->detectPraise($text);
        $warnings = [];
        if (!$hitRuleIds) {
            $warnings[] = '未命中已知评语音义模式：已按“维持现状”处理，可在界面手动锁定/调整。';
        }

        return new Interpretation('rule-lexicon-v2', $text, $out, $evidence, $praise, $warnings);
    }

    /** 句段内程度系数：强副词加重，弱副词减轻；默认 1.0 */
    private function intensityBoost(string $clause): float
    {
        foreach (self::STRONG as $w) {
            if (mb_strpos($clause, $w) !== false) {
                return 1.25;
            }
        }
        foreach (self::WEAK as $w) {
            if (mb_strpos($clause, $w) !== false) {
                return 0.8;
            }
        }
        return 1.0;
    }

    /**
     * 匹配前剥离口语插入/填充词，使“留香还是不够”归一为“留香不够”。
     * 不剥离程度词（太/有点/一点），因为它们本身是短语的一部分且已用于系数。
     */
    private function normalizeForMatch(string $text): string
    {
        $fillers = ['还是', '真的', '确实', '感觉', '觉得', '好像', '似乎', '目前', '现在', '这一轮', '这轮', '这次', '那个', '这个', '反正', '就是'];
        return str_replace($fillers, '', $text);
    }

    /**
     * @param array<int,string> $phrases
     */
    private function matchPhrase(string $text, array $phrases): ?string
    {
        // 长短语优先，避免短词遮蔽更具体的表达
        usort($phrases, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($phrases as $p) {
            if (mb_strpos($text, $p) !== false) {
                return $p;
            }
        }
        return null;
    }

    /**
     * 按标点切分句段，识别“满意/别动”表扬并关联香调维度。
     * @return array<int,array{aspect:string,label:string,metrics:array<int,string>,evidence:string}>
     */
    private function detectPraise(string $text): array
    {
        $clauses = preg_split('/[，。！？；、,;!?\n\r]+/u', $text) ?: [];
        $found = [];
        foreach ($clauses as $clause) {
            $clause = trim($clause);
            if ($clause === '') {
                continue;
            }
            $praiseHit = false;
            foreach (self::PRAISE_WORDS as $w) {
                if (mb_strpos($clause, $w) !== false) {
                    $praiseHit = true;
                    break;
                }
            }
            if (!$praiseHit) {
                continue;
            }
            foreach (self::ASPECTS as $a) {
                foreach ($a['keywords'] as $kw) {
                    if (mb_strpos($clause, $kw) !== false) {
                        $found[$a['aspect']] = [
                            'aspect' => $a['aspect'],
                            'label' => $a['label'],
                            'metrics' => $a['metrics'],
                            'evidence' => $clause,
                        ];
                        break;
                    }
                }
            }
        }
        return array_values($found);
    }
}
