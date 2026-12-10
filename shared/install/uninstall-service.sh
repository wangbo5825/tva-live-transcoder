#!/bin/bash
# 移除 streaming2026 子系统 systemd unit（system 或 user），保留数据。
#
# 用法：./uninstall-service.sh --subsystem live-transcoder [--unit-dir <dir>]
#       install-service.sh --uninstall 保留兼容，本脚本为独立入口。
set -uo pipefail

SUBSYSTEM=""
UNIT_DIR=""
while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --unit-dir) UNIT_DIR="${2:-}"; shift 2 ;;
    -h|--help) sed -n '2,5p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "未知参数: $1" >&2; exit 2 ;;
  esac
done
[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
UNIT="streaming2026-${SUBSYSTEM}.service"

removed=0
if [ -n "$UNIT_DIR" ]; then
  dirs="$UNIT_DIR"
else
  dirs="/etc/systemd/system ${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
fi
for dir in $dirs; do
  file="$dir/$UNIT"
  [ -f "$file" ] || continue
  if [ "$dir" = "/etc/systemd/system" ]; then
    [ "$(id -u)" -eq 0 ] || { echo "跳过 $file（需要 root）" >&2; continue; }
    systemctl stop "$UNIT" 2>/dev/null || true
    systemctl disable "$UNIT" 2>/dev/null || true
    rm -f "$file" && removed=1
    systemctl daemon-reload 2>/dev/null || true
  else
    systemctl --user stop "$UNIT" 2>/dev/null || true
    systemctl --user disable "$UNIT" 2>/dev/null || true
    rm -f "$file" && removed=1
    systemctl --user daemon-reload 2>/dev/null || true
  fi
  echo "已移除 $file"
done
if [ "$removed" -eq 1 ]; then
  echo "数据目录未删除（按需手动清理）"
else
  echo "未找到 unit：$UNIT（幂等，无需处理）"
fi
exit 0
