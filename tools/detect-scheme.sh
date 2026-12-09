#!/usr/bin/env bash
# 便捷入口：实际逻辑在 detect-scheme.py（Python3 跨平台，避开 bash 3.2 的 mapfile 等坑）
exec python3 "$(dirname "${BASH_SOURCE[0]}")/detect-scheme.py" "$@"
