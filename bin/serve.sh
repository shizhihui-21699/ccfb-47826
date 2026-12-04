#!/usr/bin/env bash
# 启动 Web 界面 / API（PHP 内置服务器，零依赖）
set -euo pipefail
cd "$(dirname "$0")/.."
PORT="${PORT:-8080}"
echo "🌿 调香迭代助手已启动： http://127.0.0.1:${PORT}"
echo "   按 Ctrl+C 停止。数据目录： var/projects/"
exec php -S "127.0.0.1:${PORT}" public/index.php
