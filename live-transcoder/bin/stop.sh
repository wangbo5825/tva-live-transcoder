#!/bin/bash
# 停止 transcoderd：TERM → 最多等 30s → KILL。（只管理 bin/start.sh 直接启动的进程）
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
UNIT="streaming2026-$(basename "$PREFIX").service"
systemd_active() {
  command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "$UNIT" 2>/dev/null
}
# R1：区分“进程不存在”与“进程存在但当前用户无权限（kill -0 得到 EPERM）”。
proc_exists() {
  local pid="${1:-}"
  case "$pid" in ''|*[!0-9]*) return 1 ;; esac
  [ -d "/proc/$pid" ] && return 0
  command -v ps >/dev/null 2>&1 && ps -p "$pid" >/dev/null 2>&1 && return 0
  return 1
}
proc_owner() {
  local pid="${1:-}" owner=""
  owner="$(stat -c '%U' "/proc/$pid" 2>/dev/null || true)"
  if [ -z "$owner" ] || [ "$owner" = "UNKNOWN" ]; then
    owner="$(ps -o user= -p "$pid" 2>/dev/null | tr -d '[:space:]' || true)"
  fi
  [ -n "$owner" ] || owner="其他用户"
  printf '%s' "$owner"
}
if [ ! -f "$PID_FILE" ]; then
  if systemd_active; then
    echo "系统服务 $UNIT 正在运行（由 systemd 托管）；stop.sh 只停止直接启动的进程，请用 systemctl stop $UNIT" >&2
  fi
  echo "未运行（无 pid 文件）"; exit 0
fi
pid="$(cat "$PID_FILE" 2>/dev/null || true)"
if [ -z "$pid" ] || ! kill -0 "$pid" 2>/dev/null; then
  if [ -n "$pid" ] && proc_exists "$pid"; then
    owner="$(proc_owner "$pid")"
    echo "ERROR: 进程 pid=$pid 存在但当前用户无权限停止（由其他用户 $owner 运行）；请以该用户或 root 执行 $0" >&2
    exit 4
  fi
  rm -f "$PID_FILE"; echo "未运行（pid 已失效）"; exit 0
fi
kill -TERM "$pid" 2>/dev/null || true
for _ in $(seq 1 30); do
  kill -0 "$pid" 2>/dev/null || { rm -f "$PID_FILE"; echo "已停止（pid=$pid）"; exit 0; }
  sleep 1
done
kill -KILL "$pid" 2>/dev/null || true
rm -f "$PID_FILE"
echo "已强制停止（pid=$pid）"
