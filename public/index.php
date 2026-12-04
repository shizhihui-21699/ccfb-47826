<?php
declare(strict_types=1);

/**
 * Web 入口 / API 前端控制器。
 * 启动：php -S 127.0.0.1:8080 public/index.php
 * （或 bin/serve.sh）
 */

require __DIR__ . '/../app/bootstrap.php';

use Perfume\Comment\RuleBasedInterpreter;
use Perfume\Data\Catalog;
use Perfume\Project\DemoScenario;
use Perfume\Project\IterationService;
use Perfume\Project\ProjectStore;

$store = new ProjectStore((string) perfume_config('store_dir', PERFUME_ROOT . '/var/projects'));
$service = new IterationService($store, new RuleBasedInterpreter());

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---------- 静态资源 ----------
if (str_starts_with($path, '/assets/')) {
    $name = basename(substr($path, strlen('/assets/')));
    $file = __DIR__ . '/assets/' . $name;
    if (preg_match('/^[A-Za-z0-9_.\-]+$/', $name) && is_file($file)) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = ['css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon'];
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header('Cache-Control: no-cache');
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit('asset not found');
}

// ---------- 页面 ----------
if ($path === '/' || $path === '/index.php') {
    readfile(__DIR__ . '/page.html');
    exit;
}

// ---------- API 工具 ----------
$fail = static function (string $msg, int $status = 400) {
    perfume_json(['error' => $msg], $status);
};

// ---------- API 路由 ----------
if ($path === '/api/catalog' && $method === 'GET') {
    perfume_json([
        'categories' => array_values(Catalog::categories()),
        'materials' => Catalog::materials(),
        'allergens' => Catalog::ALLERGENS,
        'metrics' => FeatureModelMetrics(),
        'accords' => Catalog::ACCORDS,
        'presets' => array_values(Catalog::presets()),
        'policies' => [
            ['id' => 'avoid', 'name' => '尽量零声明', 'desc' => '致敏物成品浓度硬压到阈值 90% 以下，标签无需声明；优先免声明替代原料'],
            ['id' => 'minimize', 'name' => '最少声明', 'desc' => '允许越线但对每项声明施加高惩罚，求解器主动把致敏物压到阈值附近'],
            ['id' => 'allow', 'name' => '允许声明', 'desc' => '只受原料类别限量约束，可使用廉价天然致敏原料，成本最低但标签声明最多'],
        ],
        'interpreter' => [
            'engine' => class_exists(\Perfume\Comment\LlmInterpreter::class) && \Perfume\Comment\LlmInterpreter::configured() ? 'llm+rule-fallback' : 'rule-lexicon-v2',
            'llm_configured' => \Perfume\Comment\LlmInterpreter::configured(),
        ],
    ]);
}

if ($path === '/api/projects' && $method === 'GET') {
    perfume_json(['projects' => $store->all()]);
}

if ($path === '/api/projects' && $method === 'POST') {
    $body = perfume_request_json();
    try {
        $project = $service->createProject(
            (string) ($body['name'] ?? ''),
            (string) ($body['category'] ?? 'edp'),
            (string) ($body['policy'] ?? 'avoid'),
            (string) ($body['seed_id'] ?? 'seed_natural')
        );
        perfume_json(['project' => $project], 201);
    } catch (\Throwable $e) {
        $fail($e->getMessage(), 400);
    }
}

if ($path === '/api/demo/scenario' && $method === 'POST') {
    try {
        $project = DemoScenario::run($service);
        perfume_json(['project' => $project]);
    } catch (\Throwable $e) {
        $fail('演示场景执行失败：' . $e->getMessage(), 500);
    }
}

if (preg_match('#^/api/projects/([A-Za-z0-9_\-]+)$#', $path, $m)) {
    $pid = $m[1];

    if ($method === 'GET') {
        $project = $service->get($pid);
        if ($project === null) {
            $fail('项目不存在', 404);
        }
        perfume_json(['project' => $project]);
    }

    if ($method === 'DELETE') {
        perfume_json(['ok' => $service->delete($pid)]);
    }

    if ($method === 'POST' && str_ends_with($path, '/iterate') === false) {
        // 兜底：集合级动作
        $fail('未知动作', 404);
    }
}

if (preg_match('#^/api/projects/([A-Za-z0-9_\-]+)/iterate$#', $path, $m) && $method === 'POST') {
    $body = perfume_request_json();
    $comment = trim((string) ($body['comment'] ?? ''));
    if ($comment === '') {
        $fail('评语不能为空');
    }
    $policy = isset($body['policy']) && is_string($body['policy']) ? $body['policy'] : null;
    try {
        $result = $service->iterate($m[1], $comment, $policy);
        perfume_json($result, 200);
    } catch (\InvalidArgumentException $e) {
        $fail($e->getMessage(), 404);
    } catch (\Throwable $e) {
        $fail('求解失败：' . $e->getMessage(), 500);
    }
}

if (preg_match('#^/api/projects/([A-Za-z0-9_\-]+)/locks$#', $path, $m) && $method === 'POST') {
    $body = perfume_request_json();
    $keys = is_array($body['metrics'] ?? null) ? $body['metrics'] : [];
    $keys = array_map('strval', $keys);
    try {
        $project = $service->setLocks($m[1], $keys);
        perfume_json(['project' => $project]);
    } catch (\InvalidArgumentException $e) {
        $fail($e->getMessage(), 404);
    }
}

$fail('未找到路由：' . $path, 404);

/** 指标注册表（供前端展示） */
function FeatureModelMetrics(): array
{
    return \Perfume\FeatureModel::METRICS;
}
