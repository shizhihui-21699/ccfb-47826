<?php
declare(strict_types=1);

namespace Perfume\Comment;

use Perfume\FeatureModel;

/**
 * OpenAI 兼容 Chat Completions 接口的评语解析适配器（可选）。
 *
 * 配置 LLM_BASE_URL / LLM_API_KEY / LLM_MODEL 后启用；
 * 任何网络、鉴权、JSON 校验失败都抛出 RuntimeException，
 * 由 IterationService 捕获并回退 RuleBasedInterpreter，保证离线可用。
 */
final class LlmInterpreter implements InterpreterInterface
{
    public function __construct(private readonly array $config) {}

    public static function configured(): bool
    {
        $cfg = perfume_config('llm', []);
        return is_array($cfg) && !empty($cfg['base_url']) && !empty($cfg['api_key']) && function_exists('curl_init');
    }

    public function interpret(string $comment, array $context = []): Interpretation
    {
        $metricInfo = [];
        foreach (FeatureModel::METRICS as $key => $meta) {
            $metricInfo[] = "- {$key}（{$meta['label']}）：调整增量参考范围 ±0.05~±0.20；formula_cost 为元/kg，增量参考 ±30~±120";
        }

        $system = "你是资深香精公司的评香评语结构化助手。评香师用中文自由描述小样问题，"
            . "你要把评语转成可被配方求解器使用的指标调整指令。只输出 JSON，不要输出解释。\n"
            . "可用指标：\n" . implode("\n", $metricInfo) . "\n"
            . "规则：delta 为目标指标相对当前值的增量，负值表示降低；方向要符合调香常识"
            . "（如“前调太冲”→ sharp/acc_aldehyde/top_strength 下调；“木香偏干”→ acc_woody_dry 下调、acc_woody_cream 上调；"
            . "“留香不够”→ vol_index 下调、base_strength 上调；“成本高”→ formula_cost 负增量）。"
            . "没有提到的指标不要给指令。若评语含满意/保持语义，放入 praise。";

        $payload = [
            'model' => $this->config['model'] ?? 'gpt-4o-mini',
            'temperature' => 0.1,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => "当前指标值：" . json_encode($context['metrics'] ?? new \stdClass(), JSON_UNESCAPED_UNICODE)
                    . "\n评香师评语：{$comment}\n\n请输出："
                    . '{"directives":[{"metric":"sharp","delta":-0.1,"weight":4,"evidence":"原文片段","note":"调整方向"}],'
                    . '"praise":[{"aspect":"woody","label":"木调","metrics":["acc_woody_cream"],"evidence":"原文片段"}]}'],
            ],
        ];

        $url = rtrim($this->config['base_url'], '/') . '/chat/completions';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->config['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int) ($this->config['timeout'] ?? 20),
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            throw new \RuntimeException("LLM 请求失败: {$err}");
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("LLM 接口返回 HTTP {$status}: " . mb_substr((string) $body, 0, 300));
        }
        $resp = json_decode((string) $body, true);
        $content = $resp['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) {
            throw new \RuntimeException('LLM 响应缺少 choices[0].message.content');
        }
        $data = json_decode($content, true);
        if (!is_array($data) || !isset($data['directives']) || !is_array($data['directives'])) {
            throw new \RuntimeException('LLM 返回的 JSON 结构无效');
        }

        $validKeys = array_keys(FeatureModel::METRICS);
        $directives = [];
        $evidence = [];
        foreach ($data['directives'] as $d) {
            if (!is_array($d) || !isset($d['metric'], $d['delta'])) {
                continue;
            }
            $metric = (string) $d['metric'];
            if (!in_array($metric, $validKeys, true)) {
                continue;
            }
            $delta = (float) $d['delta'];
            if ($metric !== 'formula_cost') {
                $delta = max(-0.32, min(0.32, $delta));
            }
            $ev = (string) ($d['evidence'] ?? $comment);
            $directives[] = [
                'metric' => $metric,
                'label' => FeatureModel::label($metric),
                'delta' => round($delta, 4),
                'weight' => (float) ($d['weight'] ?? 4.0),
                'direction' => $delta < 0 ? '下调' : '上调',
                'evidence' => [$ev],
                'note' => (string) ($d['note'] ?? ''),
                'rules' => ['llm'],
            ];
            $evidence[] = "LLM：{$ev} → " . FeatureModel::label($metric) . ' ' . ($delta < 0 ? '↓' : '↑');
        }

        $praise = [];
        foreach ($data['praise'] ?? [] as $p) {
            if (is_array($p) && isset($p['metrics']) && is_array($p['metrics'])) {
                $praise[] = [
                    'aspect' => (string) ($p['aspect'] ?? 'custom'),
                    'label' => (string) ($p['label'] ?? '已满意维度'),
                    'metrics' => array_values(array_intersect($validKeys, array_map('strval', $p['metrics']))),
                    'evidence' => (string) ($p['evidence'] ?? $comment),
                ];
            }
        }

        return new Interpretation('llm:' . ($this->config['model'] ?? 'unknown'), $comment, $directives, $evidence, $praise);
    }
}
