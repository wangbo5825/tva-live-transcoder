#!/bin/bash
# streaming2026 共享基础环境：子系统卸载（T4-08）
#
# 契约见 ../README.md 第 5 节：
#   - 停止服务、保留数据或按需删除（--purge）
#   - 幂等：重复执行不报错
#   - 支持 --check：只报告将会做什么，不执行
#   - root 执行（--check 允许非 root）
#
# 用法：
#   ./uninstall.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#   ./uninstall.sh ... --purge            # 同时删除前缀目录（危险，需显式）
#   ./uninstall.sh ... --check            # 只报告
#   ./uninstall.sh ... --keep-config      # --purge 时先把 config/ 备份到同级目录（默认不保留）
#
# 退出码：0 成功/满足；1 失败；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
UNIT_DIR="/etc/systemd/system"
CHECK=0
PURGE=0
KEEP_CONFIG=0

usage() { sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --unit-dir) UNIT_DIR="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    --purge) PURGE=1; shift ;;
    --keep-config) KEEP_CONFIG=1; shift ;;
    --no-keep-config) KEEP_CONFIG=0; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }

UNIT="streaming2026-${SUBSYSTEM}.service"
UNIT_PATH="$UNIT_DIR/$UNIT"

if [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ]; then
  echo "ERROR: 需要 root 执行（--check 可用非 root）" >&2
  exit 1
fi

echo "== 卸载：$SUBSYSTEM（prefix=$PREFIX）=="

if [ "$CHECK" -eq 1 ]; then
  echo "  [INFO] unit: $UNIT_PATH $([ -f "$UNIT_PATH" ] && echo '存在，将被停止并移除' || echo '不存在')."
  echo "  [INFO] 前缀目录: $PREFIX $([ -d "$PREFIX" ] && echo '存在' || echo '不存在')."
  if [ "$PURGE" -eq 1 ]; then
    echo "  [INFO] 将删除前缀目录（保留 config/=$KEEP_CONFIG）"
  else
    echo "  [INFO] 保留全部数据（未指定 --purge）"
  fi
  exit 0
fi

# 1) 停服务
if command -v systemctl >/dev/null 2>&1; then
  if systemctl list-unit-files 2>/dev/null | grep -q "^${UNIT}"; then
    systemctl stop "$UNIT" 2>/dev/null && echo "  [OK] 已停止服务"
    systemctl disable "$UNIT" 2>/dev/null && echo "  [OK] 已取消自启"
  else
    echo "  [OK] 服务未安装（跳过）"
  fi
fi

# 2) 移除 unit
if [ -f "$UNIT_PATH" ]; then
  rm -f "$UNIT_PATH" && echo "  [OK] 已移除 $UNIT_PATH"
  command -v systemctl >/dev/null 2>&1 && systemctl daemon-reload 2>/dev/null && echo "  [OK] daemon-reload"
else
  echo "  [OK] unit 不存在（幂等）"
fi

# 3) 数据目录
if [ "$PURGE" -eq 1 ]; then
  if [ ! -d "$PREFIX" ]; then
    echo "  [OK] 前缀目录不存在（幂等）"
  else
    keepdir=""
    if [ "$KEEP_CONFIG" -eq 1 ] && [ -d "$PREFIX/config" ]; then
      keepdir="${PREFIX}.config-$(date +%Y%m%d%H%M%S)"
      cp -a "$PREFIX/config" "$keepdir" 2>/dev/null && echo "  [OK] config 已备份到 $keepdir"
    fi
    rm -rf "$PREFIX" && echo "  [OK] 已删除前缀目录 $PREFIX"
    [ -n "${keepdir:-}" ] && echo "  [OK] 配置备份保留在 $keepdir"
  fi
else
  echo "  [OK] 保留数据目录 $PREFIX（如需删除请加 --purge）"
fi

echo "完成"
