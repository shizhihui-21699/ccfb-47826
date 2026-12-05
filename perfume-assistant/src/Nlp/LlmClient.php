<?php

declare(strict_types=1);

namespace PerfumeAssistant\Nlp;

/**
 * LLM 客户端抽象。实际项目中由 HTTP 适配器实现(如内部模型网关)。
 */
interface LlmClient
{
    /**
     * 发送 prompt, 返回模型文本输出(约定为 JSON 字符串)。
     */
    public function complete(string $prompt): string;
}
