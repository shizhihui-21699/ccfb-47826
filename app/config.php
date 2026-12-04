<?php
declare(strict_types=1);

/**
 * 应用配置。所有敏感项均可用环境变量覆盖；默认离线运行，
 * 评语解析使用内置中文规则引擎，无需任何外部服务。
 */

$env = static fn(string $key, string $default = ''): string => getenv($key) !== false ? (string) getenv($key) : $default;

return [
    // 项目 JSON 持久化目录
    'store_dir' => $env('PERFUME_STORE_DIR', PERFUME_ROOT . '/var/projects'),

    // 求解器参数
    'solver' => [
        'safety_margin' => 0.9,   // avoid 策略：致敏物压到阈值的 90% 以下，留测量/配方误差余量
        'max_sweeps'    => 120,
        'restarts'      => 3,     // 从当前配方做随机扰动后的重启次数
        'golden_iters'  => 22,    // 成对迁移一维精确搜索迭代数
        'seed_base'     => 20261205,
    ],

    // 可选：OpenAI 兼容的评语大模型接口。
    // 配置后 IterationService 会优先尝试 LLM，失败自动回退规则引擎。
    // 例：LLM_BASE_URL=https://api.openai.com/v1 LLM_API_KEY=sk-... LLM_MODEL=gpt-4o-mini
    'llm' => [
        'base_url' => $env('LLM_BASE_URL'),
        'api_key'  => $env('LLM_API_KEY'),
        'model'    => $env('LLM_MODEL', 'gpt-4o-mini'),
        'timeout'  => 20,
    ],
];
