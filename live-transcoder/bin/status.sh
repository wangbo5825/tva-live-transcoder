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
if [ -f "$PID_FILE" ]; then
  pid="$(cat "$PID_FILE" 2>/dev/null || true)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
    echo "running pid=$pid"; exit 0
  fi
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
