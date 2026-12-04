<?php
declare(strict_types=1);

namespace Perfume\Project;

/**
 * 内置脚本化演示场景：与 bin/demo.php 同一条故事线，供 Web 端“载入演示场景”。
 * 四轮评语覆盖：前调冲 → 木香干 → 留香短 → 成本压力 + 锁定保持。
 */
final class DemoScenario
{
    public const COMMENTS = [
        1 => '前调太冲，橘子皮味刺鼻，像削下来的橙皮水；其他先还行。',
        2 => '木香偏干，像铅笔屑和干木头，希望润一点、暖一点，能带点檀香和奶香。',
        3 => '留香还是不够，下午三点左右就没味道了，尾调太薄。',
        4 => '成本还是太高，客户预算砍了两成；尾调可以再厚一点，但前调、木香这些已经满意的地方别给我动。',
    ];

    /** R3 结束后评香师确认锁定的维度 */
    public const LOCKS_AFTER_R3 = [
        'sharp',
        'acc_citrus',
        'acc_woody_dry',
        'acc_woody_cream',
        'vol_index',
    ];

    public static function run(IterationService $service, string $name = '雾林晨露 · 木质柑橘 EDP（演示场景）'): array
    {
        $project = $service->createProject($name, 'edp', 'avoid', 'seed_natural');
        $pid = $project['id'];

        foreach (self::COMMENTS as $no => $comment) {
            if ($no === 4) {
                $project = $service->setLocks($pid, self::LOCKS_AFTER_R3);
            }
            $service->iterate($pid, $comment);
        }

        return $service->get($pid) ?? $project;
    }
}
