#!/bin/bash
# streaming2026 共享基础环境检查（T4-08）
#
# 契约见 ../README.md 第 5 节：
#   - 幂等：只读检查，不修改系统
#   - 支持 --check：返回非 0 表示环境不满足
#   - 支持 --json：输出结构化结果
#   - 不越权：不修改防火墙、不装包
#
# 用法：
#   ./check-env.sh --subsystem live-transcoder
#   ./check-env.sh --subsystem live-transcoder --json
#   ./check-env.sh --subsystem live-transcoder --php /opt/frampp/bin/php
#   ./check-env.sh --check          # 等价于默认行为（只检查）
#
# PHP 解析顺序：--php > TVA_PHP > $FRAMPP_HOME/bin/php > /opt/frampp/bin/php > PATH php
#
# 退出码：0 全部通过（可含 WARN）；1 存在 FAIL；2 参数错误

set -uo pipefail

SUBSYSTEM="live-transcoder"
JSON=0
PHP_ARG=""
PORT_BASE=18100
PORT_END=18199
PORT_BASE_SET=0
PORT_END_SET=0

usage() {
  awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"
  exit 2
}

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --json) JSON=1; shift ;;
    --php) PHP_ARG="${2:-}"; shift 2 ;;
    --check) shift ;;            # 默认即只检查，接受该参数以符合契约
    --port-base) PORT_BASE="${2:-}"; PORT_BASE_SET=1; shift 2 ;;
    --port-end) PORT_END="${2:-}"; PORT_END_SET=1; shift 2 ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

# 子系统端口段（契约第 4 节）；显式 --port-base/--port-end 优先，不被子系统默认值覆盖
case "$SUBSYSTEM" in
  live-transcoder)
    [ "$PORT_BASE_SET" -eq 1 ] || PORT_BASE=18100
    [ "$PORT_END_SET" -eq 1 ] || PORT_END=18199 ;;
  live-distributor)
    [ "$PORT_BASE_SET" -eq 1 ] || PORT_BASE=18200
    [ "$PORT_END_SET" -eq 1 ] || PORT_END=18299 ;;
  live-recorder|recorder)
    [ "$PORT_BASE_SET" -eq 1 ] || PORT_BASE=18300
    [ "$PORT_END_SET" -eq 1 ] || PORT_END=18399 ;;
  vod)
    [ "$PORT_BASE_SET" -eq 1 ] || PORT_BASE=18400
    [ "$PORT_END_SET" -eq 1 ] || PORT_END=18499 ;;
esac

# 子系统布局与默认双端口（供环境检查/安装文档使用；未知子系统保持空值）
STATE_DB=""
CFG_DIR=""
START_BIN=""
CLI_BIN=""
HTTP_PORT=""
HTTPS_PORT=""
case "$SUBSYSTEM" in
  live-transcoder)
    STATE_DB="transcoder.sqlite"; CFG_DIR="config/tvlist"; START_BIN="bin/transcoderd"; CLI_BIN="bin/tvatask"
    HTTP_PORT=18100; HTTPS_PORT=18443 ;;
  live-recorder|recorder)
    STATE_DB="recorder.sqlite"; CFG_DIR="config/rec"; START_BIN="bin/recorderd"; CLI_BIN="bin/tvarec"
    HTTP_PORT=18300; HTTPS_PORT=18343 ;;
  live-distributor)
    HTTP_PORT=18200 ;;
  vod)
    HTTP_PORT=18400 ;;
esac

PASS=0; WARN=0; FAIL=0
declare -a RESULTS=()
add() { # $1=level $2=key $3=message
  case "$1" in
    PASS) PASS=$((PASS+1)) ;;
    WARN) WARN=$((WARN+1)) ;;
    FAIL) FAIL=$((FAIL+1)) ;;
  esac
  RESULTS+=("$1|$2|$3")
  if [ "$JSON" -eq 0 ]; then printf '  [%-4s] %-22s %s\n' "$1" "$2" "$3"; fi
  return 0   # 必须返回 0：调用方有 `A && add PASS || add FAIL`，非 0 会误触发 FAIL
}

echo "== streaming2026 环境检查（subsystem=$SUBSYSTEM）==" >&2

# ---------- 1. OS / 架构 ----------
os="$(uname -s 2>/dev/null || echo unknown)"
case "$os" in
  Linux) add PASS os "Linux" ;;
  *) add FAIL os "需要 Linux，当前: $os" ;;
esac

arch="$(uname -m 2>/dev/null || echo unknown)"
case "$arch" in
  x86_64|aarch64|arm64) add PASS arch "$arch" ;;
  *) add FAIL arch "需要 x86_64 或 aarch64，当前: $arch" ;;
esac

# ---------- 2. PHP ----------
PHP_BIN="${PHP_ARG:-${TVA_PHP:-}}"
if [ -z "$PHP_BIN" ]; then
  if [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
    PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then
    PHP_BIN="/opt/frampp/bin/php"
  elif command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
  fi
fi

if [ -z "$PHP_BIN" ] || [ ! -x "$PHP_BIN" ]; then
  add FAIL php "未找到 php（可用 --php / TVA_PHP / FRAMPP_HOME 指定；frampp 默认 /opt/frampp/bin/php）"
else
  ver="$("$PHP_BIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo '')"
  # 兼容 frankenphp php-cli：-v 不支持，用 -r 取版本
  if [ -z "$ver" ]; then
    add FAIL php "无法获取 PHP 版本: $PHP_BIN"
  else
    major="${ver%%.*}"
    minor="$(echo "$ver" | cut -d. -f2)"
    if [ "$major" -gt 8 ] || { [ "$major" -eq 8 ] && [ "$minor" -ge 5 ]; }; then
      add PASS php "PHP $ver（$PHP_BIN）"
    else
      add FAIL php "需要 PHP >= 8.5，当前 $ver"
    fi
    need="pdo_sqlite sqlite3 mbstring json openssl pcntl posix"
    have="$("$PHP_BIN" -r 'echo implode(" ", get_loaded_extensions());' 2>/dev/null || echo '')"
    missing=""
    for e in $need; do
      echo " $have " | grep -qi " $e " || missing="$missing $e"
    done
    if [ -z "$missing" ]; then
      add PASS php-ext "扩展齐全（pdo_sqlite/sqlite3/mbstring/json/openssl/pcntl/posix）"
    else
      add FAIL php-ext "缺少扩展:$missing"
    fi
  fi
fi

# ---------- 3. ffmpeg / ffprobe ----------
for tool in ffmpeg ffprobe; do
  bin="$(command -v "$tool" 2>/dev/null || true)"
  if [ -z "$bin" ]; then
    add FAIL "$tool" "未安装或不在 PATH"
    continue
  fi
  line="$("$tool" -version 2>/dev/null | head -1)"
  if [ -z "$line" ]; then
    add FAIL "$tool" "无法执行 -version（$bin）"
    continue
  fi
  # 提取主版本，要求 >= 6
  v="$(echo "$line" | grep -oE 'version n?[0-9]+\.[0-9]+' | grep -oE '[0-9]+\.[0-9]+' | head -1)"
  major="${v%%.*}"
  if [ -n "$major" ] && [ "$major" -ge 6 ]; then
    add PASS "$tool" "$tool $v（$bin）"
  else
    add WARN "$tool" "$tool 版本偏低或无法识别：${v:-unknown}"
  fi
done

# ---------- 4. SQLite 可用性（通过 PHP 实际打开一个临时库）----------
if [ -n "${PHP_BIN:-}" ] && [ -x "$PHP_BIN" ]; then
  tmpdb="$(mktemp -u /tmp/tva-check-XXXXXX.sqlite)"
  # 兼容 frankenphp php-cli：register_argc_argv=Off 时 -r 没有 $argv，改用环境变量传参
  out="$(TVA_PROBE_DB="$tmpdb" "$PHP_BIN" -r '
    try {
      $p = new PDO("sqlite:" . getenv("TVA_PROBE_DB"));
      $p->exec("PRAGMA journal_mode=WAL");
      $p->exec("CREATE TABLE t(x)");
      echo "ok";
    } catch (Throwable $e) { echo "ERR:" . $e->getMessage(); }
  ' 2>&1)"
  rm -f "$tmpdb" "$tmpdb-wal" "$tmpdb-shm" 2>/dev/null
  case "$out" in
    ok) add PASS sqlite "SQLite 可打开并启用 WAL" ;;
    *) add FAIL sqlite "SQLite 不可用: ${out:-未知}" ;;
  esac
fi

# ---------- 5. 端口段占用情况 ----------
# 已运行的系统占用端口属正常，记 WARN；只有非法占用（非本子系统进程）才需要人工看
if command -v ss >/dev/null 2>&1; then
  used="$(ss -H -lnt 2>/dev/null | awk '{print $4}' | sed 's/.*://' \
        | awk -v a="$PORT_BASE" -v b="$PORT_END" '$1+0>=a && $1+0<=b {print $1}' | sort -n | uniq | tr '\n' ' ')"
  if [ -z "$used" ]; then
    add PASS ports "端口段 $PORT_BASE-$PORT_END 空闲（默认 HTTP/HTTPS: ${HTTP_PORT:-未定义}/${HTTPS_PORT:-未定义}）"
  else
    add WARN ports "端口段内已监听: $used（默认 HTTP/HTTPS: ${HTTP_PORT:-未定义}/${HTTPS_PORT:-未定义}；若为本系统运行中则正常）"
  fi
else
  add WARN ports "缺少 ss 命令，跳过端口检查"
fi

# ---------- 6. 磁盘空间 ----------
if [ -n "${TVA_DATA_DIR:-}" ] && [ -d "$TVA_DATA_DIR" ]; then
  free="$(df -Pk "$TVA_DATA_DIR" 2>/dev/null | awk 'NR==2 {printf "%.1f", $4/1048576}')"
  if [ -n "$free" ] && awk "BEGIN{exit !($free > 5)}"; then
    add PASS disk "数据目录剩余 ${free}GB"
  else
    add WARN disk "数据目录剩余空间偏低：${free:-未知}GB"
  fi
else
  add WARN disk "未设置 TVA_DATA_DIR，跳过数据盘空间检查"
fi

# ---------- 7. 目录布局（契约第 3 节）----------
if [ -n "${TVA_PREFIX:-}" ]; then
  ok=1
  missing=""
  if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
    layout_dirs="public config src bin var"
    layout_subs="var/state var/log var/run var/recordings var/recordings/loop var/recordings/archive"
  else
    layout_dirs="htdocs config src bin var"
    layout_subs="var/state var/log var/media var/run"
  fi
  for d in $layout_dirs; do
    [ -d "$TVA_PREFIX/$d" ] || { ok=0; missing="$missing $d"; }
  done
  for d in $layout_subs; do
    [ -d "$TVA_PREFIX/$d" ] || { ok=0; missing="$missing $d"; }
  done
  for f in "$CFG_DIR" "$START_BIN" "$CLI_BIN"; do
    [ -z "$f" ] && continue
    [ -e "$TVA_PREFIX/$f" ] || { ok=0; missing="$missing $f"; }
  done
  layout_meta="状态库 ${STATE_DB:-未定义}、配置 ${CFG_DIR:-未定义}、启动 ${START_BIN:-未定义}、CLI ${CLI_BIN:-未定义}、HTTP/HTTPS ${HTTP_PORT:-未定义}/${HTTPS_PORT:-未定义}"
  [ "$ok" -eq 1 ] && add PASS layout "安装目录结构完整（$TVA_PREFIX；$layout_meta）" \
                  || add WARN layout "安装目录不完整（$TVA_PREFIX；缺少:$missing；$layout_meta），首次安装时可忽略"
else
  add WARN layout "未设置 TVA_PREFIX，跳过目录结构检查"
fi

# ---------- 输出 ----------
if [ "$JSON" -eq 1 ]; then
  printf '{"subsystem":"%s","os":"%s","arch":"%s","pass":%d,"warn":%d,"fail":%d,"results":[' \
    "$SUBSYSTEM" "$os" "$arch" "$PASS" "$WARN" "$FAIL"
  first=1
  for r in "${RESULTS[@]}"; do
    IFS='|' read -r lvl key msg <<<"$r"
    [ "$first" -eq 0 ] && printf ','
    first=0
    printf '{"level":"%s","key":"%s","message":"%s"}' "$lvl" "$key" "$(printf '%s' "$msg" | sed 's/"/\\"/g')"
  done
  printf ']}\n'
else
  echo
  echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"
  [ "$FAIL" -eq 0 ] && echo "结论：环境满足（WARN 需人工确认）" || echo "结论：环境不满足"
fi

[ "$FAIL" -eq 0 ] && exit 0 || exit 1
