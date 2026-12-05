<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * 评语解析器接口。规则引擎与(未来的)LLM 解析器实现同一契约,
 * 输出结构一致, 求解侧无感知。
 */
interface CommentParserInterface
{
    public function parse(string $comment): ParsedComment;
}
