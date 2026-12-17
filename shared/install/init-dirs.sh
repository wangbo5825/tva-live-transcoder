#!/bin/bash
# streaming2026 共享基础环境：子系统目录初始化（T4-08）
#
# 契约见 ../README.md 第 3、5 节：
#   - 目录：htdocs/ config/ src/ bin/ var/ + VERSION
#   - 权限：config/ var/ 为 0700；bin/ src/ htdocs/ 为 0755
#   - 归属：root:root
#   - 幂等：重复执行不改变已正确的状态
#   - 支持 --check：只检查不修改，返回非 0 表示不满足
#   - root 执行：非 root 直接报错退出（--check 允许非 root 只读检查）
#
# 用法：
#   ./init-dirs.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#   ./init-dirs.sh --subsystem live-transcoder --prefix ... --data-dir <独立数据盘上的目录>
#   ./init-dirs.sh --subsystem live-transcoder --prefix ... --check
#
# 退出码：0 成功/满足；1 失败或不满足；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
DATA_DIR=""
CHECK=0
RUN_AS="root"

usage() { sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --data-dir) DATA_DIR="${2:-}"; shift 2 ;;
    --run-as) RUN_AS="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }

if [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ]; then
  echo "ERROR: 需要 root 执行（--check 可用非 root 只读检查）" >&2
  exit 1
fi

# 目录 → 权限（契约第 3 节）
DIRS_MODE=(
  "htdocs:0755"
  "config:0700"
  "src:0755"
  "bin:0755"
  "var:0700"
)

FAIL=0
CHANGED=0

to_root() {
  # 仅在 root 且非 check 模式下改归属
  if [ "$(id -u)" -eq 0 ] && [ "$RUN_AS" = "root" ]; then
    chown root:root "$1" 2>/dev/null || true
  fi
}

echo "== 初始化目录：$PREFIX（subsystem=$SUBSYSTEM）=="

for entry in "${DIRS_MODE[@]}"; do
  rel="${entry%%:*}"
  mode="${entry##*:}"
  dir="$PREFIX/$rel"

  if [ -d "$dir" ]; then
    cur="$(stat -c '%a' "$dir" 2>/dev/null || echo '')"
    # stat 返回 "700"，参数写的是 "0700"：按八进制转成十进制比较，避免字符串误判
    cur_i=$((8#${cur:-0})); mode_i=$((8#$mode))
    if [ "$CHECK" -eq 1 ]; then
      if [ "$cur_i" -eq "$mode_i" ]; then
        echo "  [OK]   $rel 已存在，权限 $cur"
      else
        echo "  [FAIL] $rel 权限 $cur，应为 $mode"
        FAIL=1
      fi
    else
      if [ "$cur_i" -ne "$mode_i" ]; then
        chmod "$mode" "$dir" && CHANGED=$((CHANGED+1)) && echo "  [FIX]  $rel 权限 $cur → $mode"
      else
        echo "  [OK]   $rel 权限正确（$cur）"
      fi
      to_root "$dir"
    fi
  else
    if [ "$CHECK" -eq 1 ]; then
      echo "  [FAIL] $rel 不存在"
      FAIL=1
    else
      mkdir -p "$dir" && chmod "$mode" "$dir" && to_root "$dir" \
        && CHANGED=$((CHANGED+1)) && echo "  [NEW]  $rel（$mode）"
    fi
  fi
done

# var 下的子目录：state / log / media / run（录制子系统另有 recordings）
if [ "$CHECK" -eq 1 ]; then
  for sub in state log media run; do
    [ -d "$PREFIX/var/$sub" ] && echo "  [OK]   var/$sub" || { echo "  [FAIL] var/$sub 不存在"; FAIL=1; }
  done
  if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
    [ -d "$PREFIX/var/recordings" ] && echo "  [OK]   var/recordings" || { echo "  [FAIL] var/recordings 不存在"; FAIL=1; }
  fi
else
  for sub in state log media run; do
    d="$PREFIX/var/$sub"
    if [ ! -d "$d" ]; then
      mkdir -p "$d" && chmod 0700 "$d" && to_root "$d" && CHANGED=$((CHANGED+1)) && echo "  [NEW]  var/$sub"
    fi
  done
  if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
    d="$PREFIX/var/recordings"
    if [ ! -d "$d" ]; then
      mkdir -p "$d" && chmod 0700 "$d" && to_root "$d" && CHANGED=$((CHANGED+1)) && echo "  [NEW]  var/recordings"
    fi
  fi
fi

# API 令牌（T4-50b）：live-transcoder 首次安装生成随机令牌；已存在不覆盖，避免升级换 token。
TOKEN_FILE="$PREFIX/var/state/api-token.txt"
if [ "$SUBSYSTEM" != "live-transcoder" ]; then
  # 只对转码子系统成立的逻辑：其它子系统的令牌策略由各自子系统负责，这里显式说明而不是静默跳过。
  [ "$CHECK" -eq 1 ] && echo "  [INFO] 子系统 $SUBSYSTEM 不由本脚本生成 API 令牌（仅 live-transcoder）"
fi
if [ "$SUBSYSTEM" = "live-transcoder" ]; then
  if [ -f "$TOKEN_FILE" ]; then
    [ "$CHECK" -eq 1 ] && echo "  [OK]   var/state/api-token.txt（已存在）"
  elif [ "$CHECK" -eq 1 ]; then
    echo "  [WARN] var/state/api-token.txt 不存在（API 将拒绝鉴权，首次安装应生成）"
  else
    token="$(openssl rand -hex 24 2>/dev/null || true)"
    if [ -z "$token" ]; then
      token="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    fi
    if [ -n "$token" ] && printf '%s\n' "$token" > "$TOKEN_FILE"; then
      chmod 0600 "$TOKEN_FILE" && to_root "$TOKEN_FILE" \
        && CHANGED=$((CHANGED+1)) && echo "  [NEW]  var/state/api-token.txt（随机令牌 0600，勿提交）"
    else
      echo "  [FAIL] 生成 var/state/api-token.txt 失败"
      FAIL=1
    fi
  fi
fi

# VERSION 文件（若不存在则创建，内容由调用方负责）
if [ ! -f "$PREFIX/VERSION" ]; then
  if [ "$CHECK" -eq 1 ]; then
    echo "  [WARN] VERSION 不存在（首次安装可忽略）"
  else
    printf '%s\n' "0.0.0" > "$PREFIX/VERSION" && chmod 0644 "$PREFIX/VERSION" && to_root "$PREFIX/VERSION" \
      && echo "  [NEW]  VERSION（占位 0.0.0，安装包应覆盖）"
    CHANGED=$((CHANGED+1))
  fi
fi

# 数据目录（媒体输出，可独立盘）
if [ -n "$DATA_DIR" ]; then
  if [ -d "$DATA_DIR" ]; then
    [ "$CHECK" -eq 1 ] && echo "  [OK]   数据目录 $DATA_DIR" || echo "  [OK]   数据目录已存在"
  else
    if [ "$CHECK" -eq 1 ]; then
      echo "  [FAIL] 数据目录不存在: $DATA_DIR"
      FAIL=1
    else
      mkdir -p "$DATA_DIR" && chmod 0755 "$DATA_DIR" && to_root "$DATA_DIR" \
        && CHANGED=$((CHANGED+1)) && echo "  [NEW]  数据目录 $DATA_DIR（0755，媒体输出需要）"
    fi
  fi
fi

echo
if [ "$CHECK" -eq 1 ]; then
  [ "$FAIL" -eq 0 ] && { echo "结论：目录与权限满足"; exit 0; } || { echo "结论：不满足"; exit 1; }
else
  if [ "$FAIL" -eq 0 ]; then
    echo "完成：变更 $CHANGED 项（幂等，重复执行无额外变化）"
    exit 0
  fi
  echo "完成但有失败项，请检查上面的 [FAIL]"
  exit 1
fi
