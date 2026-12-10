#!/bin/bash
# 查看 transcoderd 状态：running/pid 或 stopped。
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
PREFIX="$(cd "$here/.." && pwd)"
while [ $# -gt 0 ]; do
  case "$1" in
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    -h|--help) sed -n '2,3p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "未知参数: $1" >&2; exit 2 ;;
  esac
done
PID_FILE="$PREFIX/var/state/transcoderd.pid"
if [ -f "$PID_FILE" ]; then
  pid="$(cat "$PID_FILE" 2>/dev/null || true)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    echo "running pid=$pid"; exit 0
  fi
  echo "stopped（pid 文件已失效）"; exit 3
fi
echo "stopped"; exit 3
