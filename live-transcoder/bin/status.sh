#!/bin/bash
# 查看 transcoderd 状态：running/pid 或 stopped。（只反映 bin/start.sh 直接启动的进程）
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
if [ -f "$PID_FILE" ]; then
  pid="$(cat "$PID_FILE" 2>/dev/null || true)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    echo "running pid=$pid"; exit 0
  fi
  if [ -n "$pid" ] && proc_exists "$pid"; then
    owner="$(proc_owner "$pid")"
    echo "running pid=$pid（由其他用户 $owner 运行；当前用户无权限检查和停止）"
    exit 0
  fi
  rm -f "$PID_FILE" 2>/dev/null || true
  echo "stopped（pid 文件已失效）"
  if systemd_active; then
    echo "note: 系统服务 $UNIT 正在运行（由 systemd 托管，请用 systemctl status $UNIT 查看）" >&2
  fi
  exit 3
fi
if systemd_active; then
  echo "stopped（但系统服务 $UNIT 正在运行，由 systemd 托管；请用 systemctl status $UNIT 查看）"; exit 3
fi
echo "stopped"; exit 3
