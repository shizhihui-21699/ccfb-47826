<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * 评香师中文自由评语 -> 结构化调整意图。
 *
 * 这是确定性规则引擎: 同一评语永远得到同一结果, 每条意图都带触发短语与人话解释,
 * 便于调香师审计。生产环境可实现 CommentParserInterface 替换为 LLM 解析器
 * (输出相同的 AdjustmentIntent 结构即可), 引擎其余部分无需改动。
 */
final class RuleBasedCommentParser implements CommentParserInterface
{
    /** 香调关键词 => family 标识 */
    private const FAMILY_KEYWORDS = [
        'citrus'   => ['柑橘', '柠檬', '橙子', '甜橙', '香柠檬', '柚子', '西柚', '果香头'],
        'green'    => ['青绿', '青叶', '草叶', '青草', '薰衣草', '叶香'],
        'floral'   => ['花香', '玫瑰', '茉莉', '铃兰', '白花', '花'],
        'fruity'   => ['果香', '桃子', '桃', '覆盆子', '莓', '水果', '菠萝'],
        'spicy'    => ['辛香', '丁香', '肉桂', '豆蔻', '香料', '辛辣'],
        'woody'    => ['木香', '檀香', '广藿香', '香根草', '柏木', '雪松', '木质'],
        'resinous' => ['树脂', '香脂', '龙涎', '琥珀', '安息香', '膏香'],
        'gourmand' => ['美食', '香草', '香兰', '奶油', '焦糖', '甜香'],
        'musk'     => ['麝香', '佳乐', '动物香'],
    ];

    /** 质感(非量感)关键词: 触发特定原料偏好而非香调总量调整 */
    private const QUALITY_KEYWORDS = [
        'dry'    => ['偏干', '太干', '干涩', '干苦', '干燥'],
        'harsh'  => ['冲', '刺鼻', '尖锐', '生硬', '攻击性'],
        'thin'   => ['单薄', '薄', '空洞', '寡淡'],
        'heavy'  => ['闷', '厚重', '腻', '浑浊'],
        'synthetic' => ['化学感', '合成感', '塑料味', '廉价感'],
    ];

    /** 减弱措辞 */
    private const DECREASE_WORDS = ['太冲', '太', '过', '偏', '减弱', '压低', '降低', '减少', '收敛', '收一收', '收一点', '弱化', '淡', '少', '压一压', '降', '收'];
    /** 增强措辞 */
    private const INCREASE_WORDS = ['加强', '增加', '提升', '补足', '放大', '多一点', '再来点', '增强', '突出', '不够', '不足', '欠缺', '加', '提'];
    /** 满意/中性措辞: 该方面本轮不得生成调整指令 */
    private const SATISFIED_WORDS = ['合适', '满意', '挺好', '不错', '可以了', '没问题', '正好', '到位', '保持'];
    /** 强程度词 */
    private const STRONG_WORDS = ['太', '非常', '极其', '严重', '明显', '完全', '根本'];
    /** 弱程度词 */
    private const WEAK_WORDS = ['有点', '稍微', '略', '微微', '少许', '一点点'];

    public function parse(string $comment): ParsedComment
    {
        $text = trim($comment);
        // 按中英文标点拆成评价小句, 每句独立抽意图, 解决"前调太冲但留香不够"这类复合句
        $clauses = preg_split('/[。；;！!？?，,、]+/u', $text) ?: [];
        $clauses = array_values(array_filter(array_map('trim', $clauses), static fn($s) => $s !== ''));

        $intents = [];
        foreach ($clauses as $clause) {
            $intents = array_merge($intents, $this->parseClause($clause));
        }

        // 同目标同方向的意图去重, 保留强度最大的
        $merged = [];
        foreach ($intents as $intent) {
            $key = $intent->type . '|' . $intent->target . '|' . $intent->direction;
            if (!isset($merged[$key]) || $intent->magnitude > $merged[$key]->magnitude) {
                $merged[$key] = $intent;
            }
        }

        return new ParsedComment(rawComment: $text, intents: array_values($merged));
    }

    /**
     * @return AdjustmentIntent[]
     */
    private function parseClause(string $clause): array
    {
        $intents = [];

        // ---- 全局指标 ----
        if ($this->containsAny($clause, ['留香', '持香', '持久', '尾韵', '余香'])) {
            $dir = $this->containsAny($clause, self::DECREASE_WORDS)
                ? AdjustmentIntent::DIR_DECREASE : AdjustmentIntent::DIR_INCREASE;
            $intents[] = new AdjustmentIntent(
                type: 'global',
                target: 'tenacity',
                direction: $dir,
                magnitude: $this->magnitude($clause),
                phrase: $clause,
                rationale: $dir === AdjustmentIntent::DIR_INCREASE
                    ? '留香不足 -> 提高低挥发/高 tenacity 原料占比, 设定留香指数下限'
                    : '留香过长 -> 放松留香指数约束',
            );
        }
        if ($this->containsAny($clause, ['成本', '价格', '贵', '便宜', '预算'])) {
            $dir = $this->containsAny($clause, ['便宜', '降低', '压', '少', '降'])
                ? AdjustmentIntent::DIR_DECREASE : AdjustmentIntent::DIR_DECREASE;
            $intents[] = new AdjustmentIntent(
                type: 'global',
                target: 'cost',
                direction: $dir,
                magnitude: $this->magnitude($clause),
                phrase: $clause,
                rationale: '成本诉求 -> 在满足香调与法规前提下最小化加权单位成本, 优先低成本替代原料',
            );
        }
        if ($this->containsAny($clause, ['标签', '声明', '致敏', '过敏原', '不用标', '不想标', '免标'])) {
            $intents[] = new AdjustmentIntent(
                type: 'global',
                target: 'label',
                direction: AdjustmentIntent::DIR_DECREASE,
                magnitude: $this->magnitude($clause),
                phrase: $clause,
                rationale: '客户希望尽量不声明致敏物 -> 对各致敏物尝试压到标签阈值以下, 压不下去的才保留声明',
            );
        }
        if ($this->containsAny($clause, ['头香', '前调', '开场', '开篇'])) {
            // "前调现在合适" 类满意表述: 不生成调整指令(该维度自然进入锁定集)
            if (!$this->isSatisfied($clause)) {
                $dir = $this->containsAny($clause, self::DECREASE_WORDS)
                    ? AdjustmentIntent::DIR_DECREASE : AdjustmentIntent::DIR_INCREASE;
                $intents[] = new AdjustmentIntent(
                    type: 'global',
                    target: 'topShare',
                    direction: $dir,
                    magnitude: $this->magnitude($clause),
                    phrase: $clause,
                    rationale: $dir === AdjustmentIntent::DIR_DECREASE
                        ? '前调太冲 -> 约束高挥发原料(volatility>=0.85)总占比上限, 同时与留香目标协同'
                        : '前调不足 -> 提高高挥发原料占比下限',
                );
            }
        }

        // ---- 质感问题 ----
        foreach (self::QUALITY_KEYWORDS as $quality => $words) {
            if ($this->containsAny($clause, $words)) {
                $intents[] = new AdjustmentIntent(
                    type: 'quality',
                    target: $quality,
                    direction: AdjustmentIntent::DIR_DECREASE,
                    magnitude: $this->magnitude($clause),
                    phrase: $clause,
                    rationale: $this->qualityRationale($quality),
                );
            }
        }

        // ---- 香调量感 ----
        foreach (self::FAMILY_KEYWORDS as $family => $words) {
            if ($this->containsAny($clause, $words) && !$this->isSatisfied($clause)) {
                $dir = $this->direction($clause);
                $intents[] = new AdjustmentIntent(
                    type: 'family',
                    target: $family,
                    direction: $dir,
                    magnitude: $this->magnitude($clause),
                    phrase: $clause,
                    rationale: $this->familyRationale($family, $dir),
                );
            }
        }

        return $intents;
    }

    /**
     * 该小句是否在表达"满意/保持"(且没有同时出现明确的增减诉求)。
     */
    private function isSatisfied(string $clause): bool
    {
        if (!$this->containsAny($clause, self::SATISFIED_WORDS)) {
            return false;
        }
        return !$this->containsAny($clause, self::DECREASE_WORDS)
            && !$this->containsAny($clause, ['不够', '不足', '欠缺', '加强', '增加', '提升']);
    }

    private function direction(string $clause): string
    {
        // 先判减弱: "收一收/压低/太冲/偏..." 优先级高于泛化的增强词
        if ($this->containsAny($clause, self::DECREASE_WORDS)) {
            return AdjustmentIntent::DIR_DECREASE;
        }
        // "不够/不足/欠缺/再加"类 => 增强
        if ($this->containsAny($clause, ['不够', '不足', '欠缺', '弱', '淡', '少', '加强', '增加', '提升', '多一点'])) {
            return AdjustmentIntent::DIR_INCREASE;
        }
        return AdjustmentIntent::DIR_INCREASE;
    }

    private function magnitude(string $clause): float
    {
        if ($this->containsAny($clause, self::STRONG_WORDS)) {
            return AdjustmentIntent::MAG_STRONG;
        }
        if ($this->containsAny($clause, self::WEAK_WORDS)) {
            return AdjustmentIntent::MAG_SMALL;
        }
        return AdjustmentIntent::MAG_MEDIUM;
    }

    private function qualityRationale(string $quality): string
    {
        return match ($quality) {
            'dry' => '木香偏干 -> 增加树脂/膏香类(香脂、龙涎)与湿润感原料权重, 降低柏木烯等干木头原料占比',
            'harsh' => '气味尖锐 -> 用更圆润的合成/天然替代原料, 并收紧高挥发头香总量',
            'thin' => '整体单薄 -> 提高基香(麝香/树脂/木香)骨架占比',
            'heavy' => '过于厚重 -> 降低高 tenacity 原料占比, 给头香与中段让空间',
            'synthetic' => '合成感 -> 在同香调内提高天然原料或高品质替代料的优先级(成本会上升, 由成本目标权衡)',
            default => '质感调整',
        };
    }

    private function familyRationale(string $family, string $dir): string
    {
        $verb = $dir === AdjustmentIntent::DIR_INCREASE ? '提高' : '降低';
        return "香调量感调整 -> {$verb} {$family} 香调画像占比, 在该香调内部优先选择满足法规与标签约束的原料";
    }

    /**
     * @param string[] $words
     */
    private function containsAny(string $text, array $words): bool
    {
        foreach ($words as $w) {
            if (mb_strpos($text, $w) !== false) {
                return true;
            }
        }
        return false;
    }
}
