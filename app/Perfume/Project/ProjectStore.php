<?php
declare(strict_types=1);

namespace Perfume\Project;

/**
 * 项目 JSON 文件存储（零依赖）。每个项目一个 JSON 文件，
 * 写入采用临时文件 + rename 原子替换。
 */
final class ProjectStore
{
    public function __construct(private readonly string $dir)
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function newId(): string
    {
        return 'p_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    }

    /** @return array<int,array> 项目摘要（不含完整轮次，按更新时间倒序） */
    public function all(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data) || !isset($data['id'])) {
                continue;
            }
            $out[] = $this->summary($data);
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));
        return $out;
    }

    public function get(string $id): ?array
    {
        $file = $this->path($id);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public function save(array $project): void
    {
        $project['updated_at'] = date('c');
        $file = $this->path($project['id']);
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(4));
        $json = json_encode($project, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('项目 JSON 编码失败');
        }
        file_put_contents($tmp, $json, LOCK_EX);
        rename($tmp, $file);
    }

    public function delete(string $id): bool
    {
        $file = $this->path($id);
        if (is_file($file)) {
            return unlink($file);
        }
        return false;
    }

    public function path(string $id): string
    {
        // 防路径穿越
        $id = preg_replace('/[^A-Za-z0-9_\-]/', '', $id) ?? '';
        return $this->dir . '/' . $id . '.json';
    }

    private function summary(array $p): array
    {
        $rounds = $p['rounds'] ?? [];
        $current = $p['current_report'] ?? null;
        return [
            'id' => $p['id'],
            'name' => $p['name'] ?? '(未命名)',
            'category' => $p['category'] ?? 'edp',
            'policy' => $p['policy'] ?? 'avoid',
            'created_at' => $p['created_at'] ?? null,
            'updated_at' => $p['updated_at'] ?? null,
            'round_count' => count($rounds),
            'lock_count' => count($p['locks'] ?? []),
            'current_cost' => $current['cost_per_kg'] ?? null,
            'current_longevity' => $current['longevity_index'] ?? null,
            'declaration_count' => $current['declaration_count'] ?? null,
            'cap_ok' => $current['cap_ok'] ?? null,
        ];
    }
}
