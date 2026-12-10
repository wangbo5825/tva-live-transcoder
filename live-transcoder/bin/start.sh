#!/bin/bash
# 直接启动 transcoderd（不依赖 systemd，按当前用户运行）。
# 用法：bin/start.sh [--prefix <目录>] [--php <解释器>]
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
PREFIX="$(cd "$here/.." && pwd)"
PHP_BIN=""
while [ $# -gt 0 ]; do
  case "$1" in
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    -h|--help) sed -n '2,4p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "未知参数: $1" >&2; exit 2 ;;
  esac
done
if [ -z "$PHP_BIN" ]; then
  if [ -n "${TVA_PHP:-}" ]; then PHP_BIN="$TVA_PHP"
  elif [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then PHP_BIN=/opt/frampp/bin/php
  else PHP_BIN="$(command -v php 2>/dev/null || true)"; fi
fi
[ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] || { echo "ERROR: 找不到 PHP 解释器（--php / TVA_PHP / FRAMPP_HOME）" >&2; exit 1; }
PID_FILE="$PREFIX/var/state/transcoderd.pid"
LOG="$PREFIX/var/log/transcoderd.log"
mkdir -p "$PREFIX/var/state" "$PREFIX/var/log" 2>/dev/null
if [ ! -w "$PREFIX/var/state" ] || [ ! -w "$PREFIX/var/log" ]; then
  echo "ERROR: $PREFIX/var 不可写（请用安装用户执行或修正权限）" >&2; exit 1
fi
if [ -f "$PID_FILE" ]; then
  pid="$(cat "$PID_FILE" 2>/dev/null || true)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    echo "已在运行（pid=$pid）"; exit 0
  fi
  rm -f "$PID_FILE"
fi
# 首次启动时初始化状态库（幂等；失败不阻断，由 daemon 日志暴露）
if [ ! -f "$PREFIX/var/state/transcoder.sqlite" ] && [ -f "$PREFIX/bin/tvatask" ]; then
  "$PHP_BIN" "$PREFIX/bin/tvatask" init-db >/dev/null 2>&1 || true
fi
nohup "$PHP_BIN" "$PREFIX/bin/transcoderd" --skip-preflight >>"$LOG" 2>&1 &
pid=$!
echo "$pid" > "$PID_FILE"
sleep 1
if ! kill -0 "$pid" 2>/dev/null; then
  rm -f "$PID_FILE"
  echo "ERROR: 启动失败，最近日志：" >&2
  tail -5 "$LOG" 2>/dev/null >&2 || true
  exit 1
fi
echo "已启动（pid=$pid，日志 $LOG）"
