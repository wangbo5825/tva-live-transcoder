#!/bin/bash
# streaming2026 共享基础环境：frampp 运行时安装/校验（T4-08）
#
# 契约见 ../README.md 第 5 节：
#   - 安装或校验 frampp 运行时；优先随包二进制，下载必须校验哈希
#   - 幂等：已安装且版本满足则不重复安装
#   - 支持 --check：只校验不修改
#   - root 执行（--check 允许非 root）
#   - 架构：x86_64 / aarch64，按架构选包，不混装
#
# 用法：
#   ./install-runtime.sh --prefix /opt/frampp --check
#   ./install-runtime.sh --prefix /opt/frampp --package /path/frampp-0.9.0-linux-x86_64.run
#   ./install-runtime.sh --prefix /opt/frampp --package ... --sha256 <hex>
#
# 退出码：0 成功/满足；1 失败；2 参数错误

set -uo pipefail

PREFIX="/opt/frampp"
ARCH=""
PACKAGE=""
SHA256=""
CHECK=0

usage() { sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --arch) ARCH="${2:-}"; shift 2 ;;
    --package) PACKAGE="${2:-}"; shift 2 ;;
    --sha256) SHA256="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

if [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ]; then
  echo "ERROR: 需要 root 执行（--check 可用非 root）" >&2
  exit 1
fi

if [ -z "$ARCH" ]; then
  case "$(uname -m)" in
    x86_64) ARCH="x86_64" ;;
    aarch64|arm64) ARCH="aarch64" ;;
    *) echo "ERROR: 不支持的架构 $(uname -m)" >&2; exit 1 ;;
  esac
fi
case "$ARCH" in
  x86_64|aarch64) : ;;
  *) echo "ERROR: --arch 只能是 x86_64 或 aarch64" >&2; exit 2 ;;
esac

PHP="$PREFIX/bin/php"
FPHP="$PREFIX/modules/frankenphp/frankenphp"
FAIL=0
note() { printf '  [%-4s] %-16s %s\n' "$1" "$2" "$3"; [ "$1" = "FAIL" ] && FAIL=1; }

verify() {
  echo "== 校验 frampp 运行时：$PREFIX（$ARCH）=="
  if [ ! -d "$PREFIX" ]; then
    note FAIL prefix "目录不存在"
    return
  fi
  note PASS prefix "目录存在"

  vfile=""
  for cand in "$PREFIX/VERSION" "$PREFIX/etc/VERSION"; do
    [ -f "$cand" ] && vfile="$cand" && break
  done
  if [ -n "$vfile" ]; then
    note PASS version "frampp $(head -1 "$vfile" 2>/dev/null)"
  else
    note WARN version "缺少 VERSION 文件（VERSION 或 etc/VERSION）"
  fi

  if [ -x "$PHP" ]; then
    v="$("$PHP" -r 'echo PHP_VERSION;' 2>/dev/null || true)"
    if [ -n "$v" ]; then
      major="${v%%.*}"; minor="$(echo "$v" | cut -d. -f2)"
      if [ "$major" -gt 8 ] || { [ "$major" -eq 8 ] && [ "$minor" -ge 5 ]; }; then
        note PASS php "PHP $v"
      else
        note FAIL php "PHP $v < 8.5"
      fi
    else
      note FAIL php "无法执行 $PHP"
    fi
  else
    note FAIL php "缺少可执行 $PHP"
  fi

  if [ -x "$FPHP" ]; then
    note PASS frankenphp "可执行"
  else
    note FAIL frankenphp "缺少 $FPHP"
  fi

  for mod in mysql redis; do
    if [ -d "$PREFIX/modules/$mod" ]; then note PASS "module:$mod" "已安装"; else note WARN "module:$mod" "缺失（子系统不依赖时可忽略）"; fi
  done
}

if [ "$CHECK" -eq 1 ]; then
  verify
  echo
  [ "$FAIL" -eq 0 ] && { echo "结论：运行时满足"; exit 0; } || { echo "结论：不满足"; exit 1; }
fi

# ---------- 安装 ----------
if [ ! -d "$PREFIX" ] || [ ! -x "$PHP" ] || [ ! -x "$FPHP" ]; then
  if [ -z "$PACKAGE" ]; then
    echo "ERROR: 运行时未就绪且未提供 --package（离线条线：请提供随包安装器或改用 --check 校验）" >&2
    exit 1
  fi
  if [ ! -f "$PACKAGE" ]; then
    echo "ERROR: 安装包不存在: $PACKAGE" >&2
    exit 1
  fi
  case "$PACKAGE" in
    *"linux-${ARCH}.run") : ;;
    *) echo "WARN: 包名与架构 $ARCH 不匹配，请确认未混装" >&2 ;;
  esac
  if [ -n "$SHA256" ]; then
    actual="$(sha256sum "$PACKAGE" | awk '{print $1}')"
    if [ "$actual" != "$SHA256" ]; then
      echo "ERROR: 哈希不匹配（期望 $SHA256，实际 $actual）" >&2
      exit 1
    fi
    note PASS sha256 "校验通过"
  else
    note WARN sha256 "未提供 --sha256，跳过哈希校验（生产环境应提供）"
  fi

  chmod +x "$PACKAGE"
  echo "== 执行安装器 =="
  "$PACKAGE" --prefix "$PREFIX" --skip-start || { echo "ERROR: 安装器执行失败" >&2; exit 1; }
else
  echo "== 已安装，跳过安装步骤（幂等）=="
fi

echo
verify
echo
[ "$FAIL" -eq 0 ] && { echo "结论：运行时就绪"; exit 0; } || { echo "结论：仍不满足"; exit 1; }
