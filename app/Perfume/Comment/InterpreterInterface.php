<?php
declare(strict_types=1);

namespace Perfume\Comment;

/**
 * 评语解析器接口：把评香师的自由文本评语转成结构化调整指令。
 * 离线默认实现是 RuleBasedInterpreter；配置了 LLM 时由 LlmInterpreter 承担，
 * 失败时由 IterationService 回退到规则引擎。
 */
interface InterpreterInterface
{
    /**
     * @param string $comment 评香师自由评语
     * @param array  $context 可选上下文（当前指标值、项目信息等）
     * @return Interpretation
     */
    public function interpret(string $comment, array $context = []): Interpretation;
}
