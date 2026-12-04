<?php
declare(strict_types=1);

/**
 * 调香迭代助手 —— 应用引导
 * 零第三方依赖，PHP 8.1+（开发环境为 PHP 8.5）。
 */

define('PERFUME_ROOT', dirname(__DIR__));

$GLOBALS['PERFUME_CONFIG'] = require __DIR__ . '/config.php';

/** 读取配置 */
function perfume_config(string $key, mixed $default = null): mixed
{
    $cfg = $GLOBALS['PERFUME_CONFIG'] ?? [];
    $segments = explode('.', $key);
    $cur = $cfg;
    foreach ($segments as $seg) {
        if (is_array($cur) && array_key_exists($seg, $cur)) {
            $cur = $cur[$seg];
        } else {
            return $default;
        }
    }
    return $cur;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'Perfume\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = PERFUME_ROOT . '/app/Perfume/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/** JSON 输出（统一中文不转义） */
function perfume_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/** 读取请求体 JSON（失败返回 []） */
function perfume_request_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return $_POST ?? [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : ($_POST ?? []);
}
