<?php

declare(strict_types=1);

/**
 * 极简 PSR-4 风格自动加载: PerfumeAssistant\  -> src/
 */
spl_autoload_register(function (string $class): void {
    $prefix = 'PerfumeAssistant\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
