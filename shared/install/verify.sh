#!/bin/bash
# streaming2026 共享基础环境：子系统冒烟验证（T4-08）
#
# 契约见 ../README.md 第 5 节：
#   - verify.sh：冒烟：CLI 可执行、SQLite 可写、ffmpeg 可调用、端口可监听
#   - 幂等：只读/只写入临时数据，不改变生产状态
#   - 支持 --check：默认即检查语义，接受该参数以符合契约
#
# 用法：
#   ./verify.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#   ./verify.sh --subsystem live-transcoder --prefix ... --port 18100 --json
#   ./verify.sh --subsystem live-transcoder --prefix ... --port 18100 --strict-health
#   --strict-health：子系统健康接口（transcoder /api/v1/health；recorder /health）不可达或非 200 判 FAIL（安装验收用；升级冒烟默认仍为 WARN）
#
# 退出码：0 全部通过（WARN 不影响）；1 存在 FAIL；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
PORT=""
CLI_REL="bin/tvatask"
PHP_BIN="${TVA_PHP:-}"
JSON=0
STRICT_HEALTH=0
CLI_REL_SET=0

usage() { awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --cli) CLI_REL="${2:-}"; CLI_REL_SET=1; shift 2 ;;
    --port) PORT="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    --strict-health) STRICT_HEALTH=1; shift ;;
    --json) JSON=1; shift ;;
    --check) shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }

# 子系统的运维 CLI 与健康路径不同：recorder 用 bin/tvarec、/health；转码用 bin/tvatask、/api/v1/health。
if [ "$CLI_REL_SET" -eq 0 ]; then
  case "$SUBSYSTEM" in
    live-recorder|recorder) CLI_REL="bin/tvarec" ;;
    *) CLI_REL="bin/tvatask" ;;
  esac
fi
case "$SUBSYSTEM" in
  live-recorder|recorder) HEALTH_PATH="/health" ;;
  *) HEALTH_PATH="/api/v1/health" ;;
esac

# 未显式给 --cli 且默认 CLI 不存在时，按实际文件探测候选。
if [ "$CLI_REL_SET" -eq 0 ] && [ ! -f "$PREFIX/$CLI_REL" ]; then
  for candidate in bin/tvatask bin/tvarec bin/recordertask bin/recorderctl bin/recorder bin/live-recorder; do
    if [ -f "$PREFIX/$candidate" ]; then
      CLI_REL="$candidate"
      break
    fi
  done
fi

PASS=0; WARN=0; FAIL=0
RES=()
IS_ROOT=0
[ "$(id -u)" -eq 0 ] && IS_ROOT=1
add() { # level key message
  case "$1" in PASS) PASS=$((PASS+1));; WARN) WARN=$((WARN+1));; FAIL) FAIL=$((FAIL+1));; esac
  RES+=("$1|$2|$3")
  if [ "$JSON" -eq 0 ]; then printf '  [%-4s] %-20s %s\n' "$1" "$2" "$3"; fi
  return 0   # 必须返回 0：调用方有 `A && add PASS || add FAIL`，非 0 会误触发 FAIL
}

echo "== 冒烟验证：$SUBSYSTEM（$PREFIX）==" >&2

# 自动发现 PHP：TVA_PHP > FRAMPP_HOME/bin/php > /opt/frampp/bin/php > PATH php
if [ -z "$PHP_BIN" ]; then
  if [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
    PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then
    PHP_BIN="/opt/frampp/bin/php"
  else
    PHP_BIN="$(command -v php 2>/dev/null || true)"
  fi
fi

# 1) 目录可写（var/state、var/log）
for d in var/state var/log; do
  p="$PREFIX/$d"
  if [ "$IS_ROOT" -eq 0 ]; then
    add WARN "dir:$d" "非 root 跳过（建议用 root 执行 verify）"
    continue
  fi
  if [ ! -d "$p" ]; then
    add FAIL "dir:$d" "目录不存在: $p"
    continue
  fi
  probe="$p/.verify-$$"
  if ( : > "$probe" ) 2>/dev/null; then
    rm -f "$probe"
    add PASS "dir:$d" "可写"
  else
    add FAIL "dir:$d" "不可写（权限或只读挂载）"
  fi
done

# 2) CLI 可执行且能响应（用不产生副作用的方式：无参调用应打印用法/帮助并以非 0 退出）
CLI="$PREFIX/$CLI_REL"
if [ ! -f "$CLI" ]; then
  add FAIL cli "不存在: $CLI（子系统 $SUBSYSTEM 的运维 CLI；可用 --cli <相对路径> 指定）"
else
  [ -x "$CLI" ] && add PASS cli "$CLI_REL 可执行" || add FAIL cli "$CLI_REL 缺少执行权限"
  if [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ]; then
    out="$("$PHP_BIN" "$CLI" 2>&1 | head -3)"
    if echo "$out" | grep -qiE "usage|用法|command|命令"; then
      add PASS cli-help "CLI 能输出用法"
    else
      add WARN cli-help "CLI 无参输出未识别为用法：$(echo "$out" | head -1)"
    fi
  else
    add WARN cli-help "无 PHP，跳过 CLI 调用测试"
  fi
fi

# 3) SQLite 可写（在 var/state 下建临时库；非 root 且目录不可写时降级为跳过）
if [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] && [ "$IS_ROOT" -eq 0 ] && [ ! -w "$PREFIX/var/state" ]; then
  add WARN sqlite "非 root 跳过（建议用 root 执行 verify）"
elif [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ]; then
  db="$PREFIX/var/state/.verify-$$.sqlite"
  # 兼容 frankenphp php-cli：register_argc_argv=Off 时 -r 没有 $argv，改用环境变量传参
  msg="$(TVA_PROBE_DB="$db" "$PHP_BIN" -r '
    try {
      $p = new PDO("sqlite:" . getenv("TVA_PROBE_DB"));
      $p->exec("PRAGMA journal_mode=WAL");
      $p->exec("CREATE TABLE t(a)");
      $p->exec("INSERT INTO t VALUES (1)");
      $n = (int)$p->query("SELECT COUNT(*) FROM t")->fetchColumn();
      echo $n === 1 ? "ok" : "bad-count";
    } catch (Throwable $e) { echo "ERR:" . $e->getMessage(); }
  ' 2>&1)"
  rm -f "$db" "$db-wal" "$db-shm" 2>/dev/null
  [ "$msg" = "ok" ] && add PASS sqlite "建库/WAL/写入/读回 均正常" || add FAIL sqlite "SQLite 冒烟失败: $msg"
else
  add WARN sqlite "无 PHP，跳过"
fi

# 4) ffmpeg 可调用（真实执行一次空转，不产生文件）
if command -v ffmpeg >/dev/null 2>&1; then
  if ffmpeg -hide_banner -loglevel error -f lavfi -i color=c=black:s=64x64:d=0.1 -f null - >/dev/null 2>&1; then
    add PASS ffmpeg "可执行并完成一次编码"
  else
    add FAIL ffmpeg "执行失败（检查编码器/依赖）"
  fi
else
  add FAIL ffmpeg "未安装"
fi

# 5) 端口可监听（用 PHP 尝试绑定，不占用已有端口）
if [ -n "$PORT" ]; then
  if [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ]; then
    # 兼容 frankenphp php-cli：register_argc_argv=Off 时 -r 没有 $argv，改用环境变量传参
    r="$(TVA_PROBE_PORT="$PORT" "$PHP_BIN" -r '
      $p = (int)getenv("TVA_PROBE_PORT");
      $s = @stream_socket_server("tcp://127.0.0.1:" . $p, $e, $m);
      if ($s) { fclose($s); echo "free"; } else { echo "busy:" . $m; }
    ' 2>&1)"
    case "$r" in
      free) add PASS port "端口 $PORT 可监听" ;;
      busy:*) add WARN port "端口 $PORT 已被占用（$r）；若服务运行中则正常" ;;
      *) add WARN port "端口检测异常: $r" ;;
    esac
  else
    add WARN port "无 PHP，跳过端口检测"
  fi
else
  add WARN port "未提供 --port，跳过"
fi

# 6) 健康接口（可选：服务已在跑时）
if [ -n "$PORT" ] && command -v curl >/dev/null 2>&1; then
  # curl 连不上时仍会打印 000 且退出非 0；用 || true 避免再拼一个 000（历史上出现 000000）
  code="$(curl -s -o /dev/null -w '%{http_code}' -m 3 "http://127.0.0.1:$PORT$HEALTH_PATH" 2>/dev/null || true)"
  [ -n "$code" ] || code="000"
  if [ "$code" = "200" ]; then
    add PASS health "GET $HEALTH_PATH 200"
  elif [ "$STRICT_HEALTH" -eq 1 ]; then
    add FAIL health "健康接口返回 $code（安装验收要求 200；先完成 install-site 并重载站点）"
  elif [ "$code" = "000" ]; then
    add WARN health "健康接口未响应（服务可能未启动）"
  else
    add WARN health "健康接口返回 $code"
  fi
else
  add WARN health "跳过（需要 --port 与 curl）"
fi

if [ "$JSON" -eq 1 ]; then
  printf '{"subsystem":"%s","pass":%d,"warn":%d,"fail":%d,"results":[' "$SUBSYSTEM" "$PASS" "$WARN" "$FAIL"
  first=1
  for r in "${RES[@]}"; do
    IFS='|' read -r lvl key msg <<<"$r"
    [ "$first" -eq 0 ] && printf ','
    first=0
    printf '{"level":"%s","key":"%s","message":"%s"}' "$lvl" "$key" "$(printf '%s' "$msg" | sed 's/"/\\"/g')"
  done
  printf ']}\n'
else
  echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"
  [ "$FAIL" -eq 0 ] && echo "结论：冒烟通过" || echo "结论：存在失败项"
fi

[ "$FAIL" -eq 0 ] && exit 0 || exit 1
