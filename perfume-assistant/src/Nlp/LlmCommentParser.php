<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * LLM 评语解析器的参考骨架(非功能实现, 展示如何在不改求解侧的前提下替换规则引擎)。
 *
 * 落地步骤:
 *   1. 调 LLM 时用 structured output / function calling, 强制返回本类给出的 JSON Schema
 *   2. 把模型输出映射为 AdjustmentIntent[] (未知香调/指标要丢弃并在 warnings 里留痕)
 *   3. 解析失败时回退 RuleBasedCommentParser, 保证评语永远能产出确定性结果
 *
 * 输出 JSON 结构:
 * {
 *   "intents": [
 *     {
 *       "type": "family|quality|global",
 *       "target": "woody|dry|tenacity|cost|label|topShare|...",
 *       "direction": "increase|decrease|maintain",
 *       "magnitude": 0.0-1.0,
 *       "phrase": "评语原文片段",
 *       "rationale": "模型给出的简短中文解释"
 *     }
 *   ]
 * }
 */
final class LlmCommentParser implements CommentParserInterface
{
    /** 规则引擎作为兜底, LLM 不可用/输出非法时保证确定性 */
    public function __construct(
        private readonly RuleBasedCommentParser $fallback,
        private readonly ?LlmClient $client = null,
    ) {
    }

    public function parse(string $comment): ParsedComment
    {
        if ($this->client === null) {
            return $this->fallback->parse($comment);
        }

        try {
            $raw = $this->client->complete($this->prompt($comment));
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $intents = [];
            foreach ($data['intents'] ?? [] as $row) {
                // 白名单校验: LLM 幻觉出的目标直接丢弃, 不允许污染下游 LP
                if (!$this->isKnownTarget($row)) {
                    continue;
                }
                $intents[] = new AdjustmentIntent(
                    type: (string)$row['type'],
                    target: $row['target'],
                    direction: in_array($row['direction'], [
                        AdjustmentIntent::DIR_INCREASE,
                        AdjustmentIntent::DIR_DECREASE,
                        AdjustmentIntent::DIR_MAINTAIN,
                    ], true) ? $row['direction'] : AdjustmentIntent::DIR_MAINTAIN,
                    magnitude: max(0.0, min(1.0, (float)($row['magnitude'] ?? 0.5))),
                    phrase: (string)($row['phrase'] ?? ''),
                    rationale: (string)($row['rationale'] ?? ''),
                );
            }
            if ($intents === []) {
                return $this->fallback->parse($comment);
            }
            return new ParsedComment($comment, $intents);
        } catch (\Throwable) {
            // 任何异常(网络/JSON/超时)都回退确定性引擎, 评香流程不中断
            return $this->fallback->parse($comment);
        }
    }

    private function prompt(string $comment): string
    {
        return <<<PROMPT
        你是调香评语解析器。把评香师的中文自由评语转成结构化调整意图。
        只输出符合约定 Schema 的 JSON, 不要解释。
        评语: {$comment}
        PROMPT;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isKnownTarget(array $row): bool
    {
        $type = $row['type'] ?? '';
        $target = $row['target'] ?? '';
        $knownFamilies = ['citrus', 'green', 'floral', 'fruity', 'spicy', 'woody', 'resinous', 'gourmand', 'musk'];
        $knownQuality = ['dry', 'harsh', 'thin', 'heavy', 'synthetic'];
        $knownGlobal = ['tenacity', 'cost', 'label', 'topShare'];
        return match ($type) {
            'family' => in_array($target, $knownFamilies, true),
            'quality' => in_array($target, $knownQuality, true),
            'global' => in_array($target, $knownGlobal, true),
            default => false,
        };
    }
}
