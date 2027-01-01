#!/bin/bash
# streaming2026 共享基础环境：子系统升级与回滚（T4-09）
#
# 契约见 ../README.md 第 5 节（升级/回滚为补充项）：
#   upgrade.sh：备份 → 停服务 → 换代码 → 迁移 → 冒烟 → 起服务 → （失败自动回滚）
#   备份内容：SQLite 状态库（VACUUM INTO 快照）、config/ 全量、旧代码、manifest.json
#   只替换代码目录，config/ 与 var/ 原地不动；dist 里 config/ 只补新增文件，但应用默认配置
#   （config/recorder.php、config/edition.php）随包刷新（升级前 config/ 全量备份，回滚可恢复）
#   幂等：重复执行只多一份备份，不叠加其它副作用；备份按 --keep 保留最近 N 份
#   只检查：--check 只读，不触碰服务与文件
#   单频道回滚：--restore-channel <name> [--backup <id>] 从备份恢复单个频道配置
#     （目录/扩展名按子系统：live-transcoder=config/tvlist/*.tvlist，live-recorder=config/rec/*.rclist）
#   状态库：默认按子系统（live-transcoder=transcoder.sqlite，live-recorder=recorder.sqlite），
#     可用 --state-db <文件名> 显式指定；未知子系统必须显式指定或在 var/state 下唯一可推断。
#
# 用法：
#   ./upgrade.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder --from /tmp/pkg-1.2.0
#   ./upgrade.sh --subsystem live-transcoder --prefix ... --from pkg.tar.gz --check
#   ./upgrade.sh --subsystem live-transcoder --prefix ... --rollback upgrade-20261208-231500
#   ./upgrade.sh --subsystem live-transcoder --prefix ... --restore-channel demo
#   ./upgrade.sh --subsystem live-transcoder --prefix ... --list-backups
#   ./upgrade.sh ... --from ... --port 18100 --health-timeout 20   # 健康检查等待秒数（默认 15）
#   ./upgrade.sh ... --from ... --skip-health                     # 显式跳过健康检查
#   ./upgrade.sh ... --from ... --caddy-dir /opt/frampp/etc/caddy.d   # 站点片段目录（可用 TVA_CADDY_DIR）
#
# 健康检查：无站点安装（install.sh --no-site）自动降级为 SKIP/WARN，不计 FAIL、不自动回滚
#   （服务进程状态已由启动步骤单独校验）；站点已配置时必须健康 200，否则判 FAIL 并回滚。
#   站点判定依据：站点片段内容引用了该前缀，或 --port 指定端口正在监听；两者都不成立才算无站点。
#
# 退出码：0 升级成功（或回滚成功）；1 升级失败（已回滚到原状）；2 参数错误；
#         3 回滚失败（需要人工介入）；4 前置条件不满足（未做任何改动）

set -uo pipefail

# 自拷贝到 /tmp 后重执行：升级会替换本脚本所在的 install/，避免边读边写。
if [ "${TVA_UPGRADE_SELF:-}" != "1" ]; then
  self_copy="$(mktemp /tmp/tva-upgrade-self-XXXXXX.sh)" || exit 1
  cp -f "$0" "$self_copy" || { rm -f "$self_copy"; exit 1; }
  chmod 0700 "$self_copy"
  TVA_UPGRADE_SELF=1 exec bash "$self_copy" "$@"
fi

SUBSYSTEM=""
PREFIX=""
DATA_DIR=""
FROM=""
PHP_BIN="${TVA_PHP:-}"
JSON=0
CHECK=0
FORCE=0
NO_SERVICE=0
NO_ROLLBACK=0
KEEP=5
PORT=""
STOP_CMD=""
START_CMD=""
MIGRATE_CMD=""
SMOKE_CMD=""
ROLLBACK_ID=""
RESTORE_CHANNEL=""
BACKUP_ID=""
LIST_BACKUPS=0
HEALTH_WAIT=15
LEASE_WAIT=10
SKIP_HEALTH=0
CADDY_DIR_ARG=""
STATE_DB_ARG=""

usage() { sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --data-dir) DATA_DIR="${2:-}"; shift 2 ;;
    --from) FROM="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    --state-db) STATE_DB_ARG="${2:-}"; shift 2 ;;
    --port) PORT="${2:-}"; shift 2 ;;
    --health-timeout) HEALTH_WAIT="${2:-}"; shift 2 ;;
    --skip-health) SKIP_HEALTH=1; shift ;;
    --caddy-dir) CADDY_DIR_ARG="${2:-}"; shift 2 ;;
    --keep) KEEP="${2:-5}"; shift 2 ;;
    --stop-cmd) STOP_CMD="${2:-}"; shift 2 ;;
    --start-cmd) START_CMD="${2:-}"; shift 2 ;;
    --migrate-cmd) MIGRATE_CMD="${2:-}"; shift 2 ;;
    --smoke-cmd) SMOKE_CMD="${2:-}"; shift 2 ;;
    --rollback) ROLLBACK_ID="${2:-}"; shift 2 ;;
    --restore-channel) RESTORE_CHANNEL="${2:-}"; shift 2 ;;
    --backup) BACKUP_ID="${2:-}"; shift 2 ;;
    --json) JSON=1; shift ;;
    --check) CHECK=1; shift ;;
    --force) FORCE=1; shift ;;
    --no-service) NO_SERVICE=1; shift ;;
    --no-rollback) NO_ROLLBACK=1; shift ;;
    --list-backups) LIST_BACKUPS=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

case "$HEALTH_WAIT" in
  ''|*[!0-9]*) echo "ERROR: --health-timeout 必须是正整数（秒）" >&2; exit 2 ;;
esac
[ "$HEALTH_WAIT" -ge 1 ] && [ "$HEALTH_WAIT" -le 600 ] \
  || { echo "ERROR: --health-timeout 超出范围（1-600 秒）" >&2; exit 2; }

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }
[ -d "$PREFIX" ] || { echo "prefix 不存在: $PREFIX" >&2; exit 2; }
PREFIX="$(cd "$PREFIX" && pwd)"
[ -n "$DATA_DIR" ] || DATA_DIR="$PREFIX"
[ -d "$DATA_DIR" ] || { echo "data-dir 不存在: $DATA_DIR" >&2; exit 2; }
DATA_DIR="$(cd "$DATA_DIR" && pwd)"

STATE_DIR="$DATA_DIR/var/state"
LOG_DIR="$DATA_DIR/var/log"
DB=""
BACKUP_ROOT="$DATA_DIR/var/backup"
SERVICE="streaming2026-${SUBSYSTEM}.service"
VERSION_FILE="$PREFIX/VERSION"
CODE_DIRS="bin src public shared templates plugins install"

PASS=0; WARN=0; FAIL=0; ROLLBACK_FAIL=0
RES=()
add() {
  case "$1" in PASS) PASS=$((PASS+1));; WARN) WARN=$((WARN+1));; FAIL) FAIL=$((FAIL+1));; esac
  RES+=("$1|$2|$3")
  if [ "$JSON" -eq 0 ]; then printf '  [%-4s] %-22s %s\n' "$1" "$2" "$3"; fi
  return 0
}
die() { echo "错误: $1" >&2; exit "${2:-1}"; }

# W64：该子系统是否装有 systemd 单元（system 或 user）；没有时用 prefix 内的 start.sh/stop.sh 直接启停。
has_systemd_unit() {
  command -v systemctl >/dev/null 2>&1 || return 1
  systemctl list-unit-files "$SERVICE" 2>/dev/null | grep -q "$SERVICE"
}

# ---------- 站点检测（W52）：健康检查是否适用 ----------
SITE_MODE=""       # configured | listening | none
SITE_REASON=""
SITE_FRAGMENT=""
SITE_PORT=""

# 端口是否有进程在监听（ss 优先，退回 /dev/tcp）。
port_listening() {
  local p="${1:-}"
  [ -n "$p" ] || return 1
  if command -v ss >/dev/null 2>&1; then
    ss -ltn 2>/dev/null | grep -Eq "[:.]${p}[[:space:]]" && return 0
  fi
  if command -v timeout >/dev/null 2>&1; then
    timeout 1 bash -c "exec 3<>/dev/tcp/127.0.0.1/${p}" >/dev/null 2>&1 && return 0
  else
    (exec 3<>/dev/tcp/127.0.0.1/"${p}") >/dev/null 2>&1 && return 0
  fi
  return 1
}

# 只读判断该前缀是否配置了站点。依据（任一成立即算“有站点”，不做猜测）：
#   1) 站点片段（<caddy-dir>/<subsystem>.caddy）内容引用了该前缀；
#   2) --port 指定的端口正在监听。
# 两者都不成立才判定为“无站点”，此时健康检查降级为 SKIP，绝不因此回滚。
site_detect() {
  local d frag real_prefix
  SITE_MODE="none"; SITE_REASON=""; SITE_FRAGMENT=""; SITE_PORT=""
  real_prefix="$(cd "$PREFIX" 2>/dev/null && pwd -P || printf '%s' "$PREFIX")"
  local dirs=()
  if [ -n "$CADDY_DIR_ARG" ]; then
    dirs+=("$CADDY_DIR_ARG")
  else
    [ -n "${TVA_CADDY_DIR:-}" ] && dirs+=("$TVA_CADDY_DIR")
    [ -n "${TVA_FRAMPP_HOME:-}" ] && dirs+=("$TVA_FRAMPP_HOME/etc/caddy.d")
    [ -n "${FRAMPP_HOME:-}" ] && dirs+=("$FRAMPP_HOME/etc/caddy.d")
    dirs+=("/opt/frampp/etc/caddy.d")
  fi
  for d in "${dirs[@]}"; do
    frag="${d%/}/$SUBSYSTEM.caddy"
    [ -f "$frag" ] || continue
    if grep -Fq "$PREFIX" "$frag" 2>/dev/null || grep -Fq "$real_prefix" "$frag" 2>/dev/null; then
      SITE_MODE="configured"
      SITE_FRAGMENT="$frag"
      SITE_PORT="$(sed -n 's/^http:\/\/:\([0-9][0-9]*\)[[:space:]]*{.*/\1/p' "$frag" | head -1)"
      SITE_REASON="站点片段 $frag 引用该前缀${SITE_PORT:+（端口 $SITE_PORT）}"
      return 0
    fi
  done
  if [ -n "$PORT" ] && port_listening "$PORT"; then
    SITE_MODE="listening"
    SITE_PORT="$PORT"
    SITE_REASON="端口 $PORT 正在监听"
    return 0
  fi
  SITE_REASON="未找到引用该前缀的站点片段（查找目录: ${dirs[*]:-无}），端口 ${PORT:-未指定} 未监听"
  return 1
}

# 返回 0 表示本次不做健康检查，并输出原因；--check 与启动后的健康步骤共用同一判定。
# 只有「完全没有站点」或显式 --skip-health 才跳过：站点已配置却没起来属于升级异常，仍要判 FAIL 并回滚。
health_will_skip() {
  if [ "$SKIP_HEALTH" -eq 1 ]; then echo "--skip-health（显式跳过）"; return 0; fi
  if [ "$SITE_MODE" = "none" ]; then echo "$SITE_REASON"; return 0; fi
  return 1
}

# ---------- 子系统布局（W45）：状态库 / 配置目录与扩展名 / 运维 CLI ----------
STATE_DB_NAME=""
CFG_DIR=""
CFG_EXT=""
CLI_REL=""
HEALTH_PATH="/api/v1/health"
case "$SUBSYSTEM" in
  live-transcoder)
    STATE_DB_NAME="transcoder.sqlite"; CFG_DIR="config/tvlist"; CFG_EXT=".tvlist"; CLI_REL="bin/tvatask"; HEALTH_PATH="/api/v1/health" ;;
  live-recorder|recorder)
    STATE_DB_NAME="recorder.sqlite"; CFG_DIR="config/rec"; CFG_EXT=".rclist"; CLI_REL="bin/tvarec"; HEALTH_PATH="/health" ;;
esac

if [ -n "$STATE_DB_ARG" ]; then
  case "$STATE_DB_ARG" in
    */*|*\\*|.*) die "--state-db 只接受文件名（不含路径）: $STATE_DB_ARG" 2 ;;
  esac
  case "$STATE_DB_ARG" in
    *.sqlite) ;;
    *) die "--state-db 需以 .sqlite 结尾: $STATE_DB_ARG" 2 ;;
  esac
  STATE_DB_NAME="$STATE_DB_ARG"
elif [ -z "$STATE_DB_NAME" ]; then
  # 未知子系统：绝不默认当 transcoder，按 var/state 下唯一 sqlite 推断
  db_candidates=()
  while IFS= read -r f; do
    [ -n "$f" ] && db_candidates[${#db_candidates[@]}]="$f"
  done < <(ls -1 "$STATE_DIR"/*.sqlite 2>/dev/null)
  if [ "${#db_candidates[@]}" -eq 1 ]; then
    STATE_DB_NAME="$(basename "${db_candidates[0]}")"
    add WARN state-db "未知子系统 $SUBSYSTEM，采用 $STATE_DIR 下唯一状态库 $STATE_DB_NAME"
  elif [ "${#db_candidates[@]}" -eq 0 ]; then
    die "未知子系统 $SUBSYSTEM：无法确定状态库（$STATE_DIR 下没有 *.sqlite），请用 --state-db <文件名> 指定" 2
  else
    names="$(for f in "${db_candidates[@]}"; do basename "$f"; done | paste -sd, -)"
    die "未知子系统 $SUBSYSTEM：$STATE_DIR 下有多个 *.sqlite（$names），请用 --state-db <文件名> 指定" 2
  fi
fi
DB="$STATE_DIR/$STATE_DB_NAME"

# 运维 CLI 由子系统决定；找不到就显式 SKIP（不假装通过）。
if [ -z "$CLI_REL" ]; then
  for cand in bin/tvatask bin/tvarec bin/recordertask bin/recorderctl bin/recorder; do
    if [ -f "$PREFIX/$cand" ]; then CLI_REL="$cand"; break; fi
  done
fi

# 自动发现 PHP：--php > TVA_PHP > FRAMPP_HOME/bin/php > /opt/frampp/bin/php > PATH php
if [ -z "$PHP_BIN" ]; then
  if [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
    PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then
    PHP_BIN="/opt/frampp/bin/php"
  else
    PHP_BIN="$(command -v php 2>/dev/null || true)"
  fi
fi
php_run() { [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] && "$PHP_BIN" "$@"; }

backup_dirs() { ls -1d "$BACKUP_ROOT"/upgrade-* 2>/dev/null | sort; }
json_escape() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }

emit_json() { # status
  printf '{"subsystem":"%s","status":"%s","prefix":"%s","pass":%d,"warn":%d,"fail":%d,"results":[' \
    "$SUBSYSTEM" "$1" "$(json_escape "$PREFIX")" "$PASS" "$WARN" "$FAIL"
  local first=1 r lvl key msg
  for r in "${RES[@]}"; do
    IFS='|' read -r lvl key msg <<<"$r"
    [ "$first" -eq 0 ] && printf ','
    first=0
    printf '{"level":"%s","key":"%s","message":"%s"}' "$lvl" "$(json_escape "$key")" "$(json_escape "$msg")"
  done
  printf ']}\n'
}

# ---------- 只读：列出备份 ----------
if [ "$LIST_BACKUPS" -eq 1 ]; then
  [ -d "$BACKUP_ROOT" ] || { echo "（无备份目录：$BACKUP_ROOT）"; exit 0; }
  echo "备份目录: $BACKUP_ROOT"
  for d in $(backup_dirs); do
    v="$(cat "$d/VERSION" 2>/dev/null || echo '-')"
    sz="$(du -sh "$d" 2>/dev/null | awk '{print $1}')"
    db="有"; [ -s "$d/state/$STATE_DB_NAME" ] || db="无"
    printf '  %-28s 版本=%-10s 状态库=%s 大小=%s\n' "$(basename "$d")" "$v" "$db" "${sz:-?}"
  done
  exit 0
fi

[ "$(id -u)" -eq 0 ] || die "必须以 root 执行（安装/升级脚本约定）" 1

# ---------- 前置检查（--check 与正式升级共用，只读）----------
echo "== 升级检查：$SUBSYSTEM（$PREFIX）==" >&2

if [ -f "$VERSION_FILE" ]; then add PASS version-current "当前版本 $(cat "$VERSION_FILE")"; else add FAIL version-current "缺少 $VERSION_FILE"; fi
[ -d "$STATE_DIR" ] && add PASS state-dir "状态目录存在" || add FAIL state-dir "缺少 $STATE_DIR"
[ -d "$LOG_DIR" ] && add PASS log-dir "日志目录存在" || add WARN log-dir "缺少 $LOG_DIR（将创建）"

DIST_DIR=""
TMP_DIST=""
if [ -n "$FROM" ]; then
  case "$FROM" in
    *.tar.gz|*.tgz|*.tar)
      TMP_DIST="$(mktemp -d /tmp/tva-upgrade-dist-XXXXXX)"
      if tar -xzf "$FROM" -C "$TMP_DIST" 2>/dev/null || tar -xf "$FROM" -C "$TMP_DIST" 2>/dev/null; then
        if [ -f "$TMP_DIST/VERSION" ]; then DIST_DIR="$TMP_DIST"
        else first="$(find "$TMP_DIST" -maxdepth 1 -mindepth 1 -type d | head -1)"; DIST_DIR="$first"; fi
      else
        add FAIL dist "无法解包: $FROM"
      fi
      ;;
    *)
      [ -d "$FROM" ] && DIST_DIR="$FROM" || add FAIL dist "新版本路径不存在: $FROM"
      ;;
  esac
else
  if [ -z "$ROLLBACK_ID" ] && [ -z "$RESTORE_CHANNEL" ]; then add FAIL dist "缺少 --from（新版本目录或 tar.gz）"; fi
fi

if [ -n "$DIST_DIR" ] && [ -d "$DIST_DIR" ]; then
  [ -f "$DIST_DIR/VERSION" ] && add PASS dist-version "新版本 $(cat "$DIST_DIR/VERSION")" || add FAIL dist-version "新版本缺少 VERSION 文件"
  for d in $CODE_DIRS; do
    [ -d "$DIST_DIR/$d" ] && add PASS "dist:$d" "包含 $d/" || add WARN "dist:$d" "不包含 $d/（保留旧目录）"
  done
fi

if [ -f "$DB" ]; then
  dbsz=$(stat -c %s "$DB" 2>/dev/null || echo 0)
  need=$((dbsz * 2 / 1048576 + 256))
  avail=$(df -Pm "$DATA_DIR" | awk 'NR==2{print $4}')
  if [ "${avail:-0}" -ge "$need" ]; then add PASS disk "可用 ${avail}MB（需要约 ${need}MB）"
  else add FAIL disk "可用 ${avail:-0}MB，不足（需要约 ${need}MB）"; fi
else
  add WARN disk "状态库不存在，跳过空间估算"
fi

if [ -n "$PHP_BIN" ] && [ -f "$DB" ]; then
  # 兼容 frankenphp php-cli：register_argc_argv=Off 时 -r 没有 $argv，改用环境变量传参
  r="$(TVA_PROBE_DB="$DB" php_run -r '$p=new PDO("sqlite:".getenv("TVA_PROBE_DB")); echo $p->query("PRAGMA quick_check")->fetchColumn();' 2>&1)"
  [ "$r" = "ok" ] && add PASS db-integrity "状态库 quick_check=ok" || add FAIL db-integrity "状态库检查异常: $r"
else
  [ -f "$DB" ] && add WARN db-integrity "无 PHP，跳过完整性检查" || add WARN db-integrity "状态库不存在（首次安装？）"
fi

if [ "$NO_SERVICE" -eq 1 ]; then
  add WARN service "跳过服务停止/启动（--no-service）"
elif [ -n "$STOP_CMD" ] && [ -n "$START_CMD" ]; then
  add PASS service "使用自定义停止/启动命令"
elif has_systemd_unit; then
  add PASS service "使用 systemd: $SERVICE"
elif [ -x "$PREFIX/bin/stop.sh" ] && [ -x "$PREFIX/bin/start.sh" ]; then
  # W64：默认安装不再装 systemd 服务，用 bin/start.sh|stop.sh 直接启停。
  add PASS service "使用直接启停脚本: bin/start.sh / bin/stop.sh（未安装 systemd 服务）"
else
  add FAIL service "未安装 $SERVICE，也未提供 --stop-cmd/--start-cmd（可用 --no-service 手工管理）"
fi

# W52：升级前只读判断“有没有站点”，决定启动后的健康检查是否适用（无站点不再误判为不健康）。
site_detect || true
if [ "$CHECK" -eq 1 ]; then
  if check_skip_reason="$(health_will_skip)"; then
    add WARN health-plan "本次升级不会做健康检查：${check_skip_reason}"
  fi
fi

if [ "$FAIL" -gt 0 ] && [ "$FORCE" -eq 0 ]; then
  [ "$JSON" -eq 1 ] && emit_json "precondition-failed" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; echo "结论：前置条件不满足，未做任何改动"; }
  [ -n "$TMP_DIST" ] && rm -rf "$TMP_DIST"
  exit 4
fi

if [ "$CHECK" -eq 1 ]; then
  [ "$JSON" -eq 1 ] && emit_json "ready" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; echo "结论：可以升级"; }
  [ -n "$TMP_DIST" ] && rm -rf "$TMP_DIST"
  exit 0
fi

# ---------- 服务控制 ----------
# R1：以 root 执行升级/回滚时，若 prefix 运行用户（var/state 属主，空则回退 prefix 属主）是非 root，
# 直接启停脚本按该用户降权执行；--start-cmd/--stop-cmd 与 systemd 分支保持原语义。
svc_run_user() {
  local owner=""
  [ "$(id -u)" -eq 0 ] || return 0
  owner="$(stat -c '%U' "$PREFIX/var/state" 2>/dev/null || true)"
  if [ -z "$owner" ] || [ "$owner" = "UNKNOWN" ]; then
    owner="$(stat -c '%U' "$PREFIX" 2>/dev/null || true)"
  fi
  case "$owner" in ''|UNKNOWN|root) return 0 ;; esac
  printf '%s' "$owner"
}
run_as_owner() {
  local owner="$1"; shift
  if command -v runuser >/dev/null 2>&1; then
    runuser -u "$owner" -- "$@"
  else
    su -s /bin/sh -c 'exec "$0" "$@"' "$owner" "$@"
  fi
}
svc_stop() {
  [ "$NO_SERVICE" -eq 1 ] && return 0
  if [ -n "$STOP_CMD" ]; then bash -c "$STOP_CMD" || return 1; return 0; fi
  if has_systemd_unit; then systemctl stop "$SERVICE" >/dev/null 2>&1; return $?; fi
  if [ -x "$PREFIX/bin/stop.sh" ]; then
    local owner
    owner="$(svc_run_user)"
    if [ -n "$owner" ]; then
      run_as_owner "$owner" "$PREFIX/bin/stop.sh" >/dev/null 2>&1 || return 1
    else
      "$PREFIX/bin/stop.sh" >/dev/null 2>&1 || return 1
    fi
    return 0
  fi
  return 1
}
svc_start() {
  [ "$NO_SERVICE" -eq 1 ] && return 0
  if [ -n "$START_CMD" ]; then bash -c "$START_CMD" || return 1; return 0; fi
  if has_systemd_unit; then systemctl start "$SERVICE" >/dev/null 2>&1; return $?; fi
  if [ -x "$PREFIX/bin/start.sh" ]; then
    local owner
    owner="$(svc_run_user)"
    if [ -n "$owner" ]; then
      run_as_owner "$owner" "$PREFIX/bin/start.sh" >/dev/null 2>&1 || return 1
    else
      "$PREFIX/bin/start.sh" >/dev/null 2>&1 || return 1
    fi
    return 0
  fi
  return 1
}

# ---------- 备份 ----------
make_backup() { # 成功 stdout 输出备份目录；失败返回 1
  local ts bk err
  ts="$(date +%Y%m%d-%H%M%S)"
  bk="$BACKUP_ROOT/upgrade-$ts"
  mkdir -p "$bk/state" || return 1

  if [ -f "$DB" ]; then
    err=""
    if [ -n "$PHP_BIN" ]; then
      # 兼容 frankenphp php-cli：register_argc_argv=Off 时 -r 没有 $argv，改用环境变量传参
      err="$(TVA_PROBE_DB="$DB" TVA_PROBE_DST="$bk/state/$STATE_DB_NAME" php_run -r '
        $p = new PDO("sqlite:" . getenv("TVA_PROBE_DB"));
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->exec("PRAGMA wal_checkpoint(TRUNCATE)");
        $dst = (string)getenv("TVA_PROBE_DST");
        @unlink($dst);
        $p->exec("VACUUM INTO " . $p->quote($dst));
      ' 2>&1)"
    fi
    if [ ! -s "$bk/state/$STATE_DB_NAME" ]; then
      # VACUUM 不可用时退化为文件拷贝（WAL 已在上一步 checkpoint）
      cp -f "$DB" "$bk/state/$STATE_DB_NAME" 2>/dev/null || true
      [ -s "$bk/state/$STATE_DB_NAME" ] || { echo "状态库备份失败: $err" >&2; return 1; }
      err="VACUUM 失败，已退化为文件拷贝"
    fi
    if [ -n "$PHP_BIN" ]; then
      err="$(TVA_PROBE_DB="$bk/state/$STATE_DB_NAME" php_run -r '$p=new PDO("sqlite:".getenv("TVA_PROBE_DB")); if($p->query("PRAGMA quick_check")->fetchColumn()!=="ok"){echo "BAD";exit(1);}' 2>&1)"
      [ -s "$bk/state/$STATE_DB_NAME" ] || return 1
      [ -z "$err" ] || { echo "备份副本校验失败: $err" >&2; return 1; }
    fi
  fi

  if [ -d "$PREFIX/config" ]; then
    tar -czf "$bk/config.tar.gz" -C "$PREFIX" config 2>/dev/null || return 1
  fi

  local code_list="" d
  for d in $CODE_DIRS; do [ -d "$PREFIX/$d" ] && code_list="$code_list $d"; done
  tar -czf "$bk/code.tar.gz" -C "$PREFIX" $code_list VERSION 2>/dev/null || return 1

  cat "$VERSION_FILE" 2>/dev/null > "$bk/VERSION"
  { git -C "$PREFIX" rev-parse HEAD 2>/dev/null || true; } > "$bk/GIT_REV"

  local dbsha cfgsha codesha
  dbsha="$(sha256sum "$bk/state/$STATE_DB_NAME" 2>/dev/null | awk '{print $1}')"
  cfgsha="$(sha256sum "$bk/config.tar.gz" 2>/dev/null | awk '{print $1}')"
  codesha="$(sha256sum "$bk/code.tar.gz" 2>/dev/null | awk '{print $1}')"
  cat > "$bk/manifest.json" <<EOF
{
  "subsystem": "$SUBSYSTEM",
  "created_at": "$(date -Is)",
  "prefix": "$PREFIX",
  "version": "$(cat "$bk/VERSION" 2>/dev/null)",
  "db_bytes": $(stat -c %s "$bk/state/$STATE_DB_NAME" 2>/dev/null || echo 0),
  "db_sha256": "$dbsha",
  "config_sha256": "$cfgsha",
  "code_sha256": "$codesha",
  "tool": "upgrade.sh"
}
EOF
  echo "$bk"
  return 0
}

# ---------- 换代码 ----------
# 只替换代码目录，config/ 与 var/ 原地不动；旧代码暂存 .upgrade-old-<ts>
swap_code() { # $1=dist dir
  local dist="$1" ts stage old
  OLD_CODE_DIR=""
  ts="$(date +%Y%m%d-%H%M%S)"
  stage="$PREFIX/.upgrade-staging-$ts"
  old="$PREFIX/.upgrade-old-$ts"
  mkdir -p "$stage" "$old" || return 1

  local d
  for d in $CODE_DIRS; do
    [ -d "$dist/$d" ] && { cp -a "$dist/$d" "$stage/$d" || { rm -rf "$stage" "$old"; return 1; }; }
  done
  if [ ! -d "$stage/bin" ] && [ ! -d "$stage/src" ]; then
    rm -rf "$stage" "$old"
    return 1
  fi

  if [ -d "$dist/config" ]; then
    (cd "$dist" && find config -type f 2>/dev/null) | while read -r f; do
      if [ ! -e "$PREFIX/$f" ]; then
        mkdir -p "$PREFIX/$(dirname "$f")"
        cp -a "$dist/$f" "$PREFIX/$f"
      fi
    done
    # 应用默认配置随包刷新（部署数据 config/rec、config/deploy.json、runtime.json 等不受影响；
    # 升级前 config/ 已全量备份到 config.tar.gz，回滚可恢复旧版）。
    for f in config/recorder.php config/edition.php; do
      if [ -f "$dist/$f" ]; then
        mkdir -p "$PREFIX/$(dirname "$f")"
        cp -a "$dist/$f" "$PREFIX/$f" || { rm -rf "$stage" "$old"; return 1; }
      fi
    done
  fi

  local x
  for d in $CODE_DIRS; do
    [ "$d" = "install" ] && continue
    [ -d "$stage/$d" ] || continue
    if [ -d "$PREFIX/$d" ] && ! mv "$PREFIX/$d" "$old/$d"; then
      for x in $CODE_DIRS; do [ -d "$old/$x" ] && mv "$old/$x" "$PREFIX/$x"; done
      rm -rf "$stage" "$old"
      return 1
    fi
    if ! mv "$stage/$d" "$PREFIX/$d"; then
      for x in $CODE_DIRS; do [ -d "$old/$x" ] && { rm -rf "$PREFIX/$x"; mv "$old/$x" "$PREFIX/$x"; }; done
      rm -rf "$stage" "$old"
      return 1
    fi
  done

  # install/ 最后替换：升级脚本自身可能正运行在旧 install/ 下（启动时已自拷贝到 /tmp）。
  if [ -d "$stage/install" ]; then
    if [ -d "$PREFIX/install" ] && ! mv "$PREFIX/install" "$old/install"; then
      for x in $CODE_DIRS; do [ -d "$old/$x" ] && mv "$old/$x" "$PREFIX/$x"; done
      rm -rf "$stage" "$old"
      return 1
    fi
    if ! mv "$stage/install" "$PREFIX/install"; then
      for x in $CODE_DIRS; do [ -d "$old/$x" ] && { rm -rf "$PREFIX/$x"; mv "$old/$x" "$PREFIX/$x"; }; done
      rm -rf "$stage" "$old"
      return 1
    fi
  fi

  [ -f "$PREFIX/VERSION" ] && cp -f "$PREFIX/VERSION" "$old/VERSION"
  [ -f "$dist/VERSION" ] && cp -f "$dist/VERSION" "$PREFIX/VERSION"
  # 许可与归属文件随包更新（Apache 2.0 §4(a)/§4(d)：分发物必须带许可证副本与 NOTICE）。
  local f
  for f in LICENSE NOTICE; do
    if [ -f "$PREFIX/$f" ]; then cp -f "$PREFIX/$f" "$old/$f" 2>/dev/null || true; fi
    if [ -f "$dist/$f" ]; then cp -f "$dist/$f" "$PREFIX/$f"; fi
  done
  rm -rf "$stage"
  OLD_CODE_DIR="$old"
  return 0
}

# ---------- 迁移 / 冒烟 / 健康 ----------
run_migrate() {
  if [ -n "$MIGRATE_CMD" ]; then bash -c "$MIGRATE_CMD"; return $?; fi
  if [ -z "$CLI_REL" ] || [ ! -f "$PREFIX/$CLI_REL" ]; then
    add WARN migrate-skip "SKIP 迁移：子系统 $SUBSYSTEM 没有可用的运维 CLI（可用 --migrate-cmd 指定）"
    return 0
  fi
  local cli="$PREFIX/$CLI_REL"
  [ -n "$PHP_BIN" ] || return 1
  if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
    if ! grep -q "init-db" "$cli" 2>/dev/null; then
      add WARN migrate-skip "recorder CLI 暂无 init-db，跳过（状态库由 recorderd 启动/首启自动迁移）"
      return 0
    fi
  fi
  php_run "$cli" init-db >/dev/null 2>&1
}

run_smoke() {
  if [ -n "$SMOKE_CMD" ]; then bash -c "$SMOKE_CMD"; return $?; fi
  local ok=0 here v
  here="$(cd "$(dirname "$0")" && pwd)"
  for v in "$here/verify.sh" "$PREFIX/install/verify.sh"; do
    if [ -x "$v" ]; then
      "$v" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" ${PORT:+--port "$PORT"} ${PHP_BIN:+--php "$PHP_BIN"} >/dev/null 2>&1 || ok=1
      break
    fi
  done
  if [ -z "$CLI_REL" ] || [ ! -f "$PREFIX/$CLI_REL" ]; then
    add WARN smoke-skip "SKIP doctor：子系统 $SUBSYSTEM 没有可用的运维 CLI（可用 --smoke-cmd 指定）"
  elif [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
    # tvarec 是控制面客户端；升级中途 daemon 已停，doctor 会因无 socket 失败，启动后的 /health 检查覆盖
    add WARN smoke-skip "SKIP doctor：recorder CLI 依赖运行中的 daemon，启动后由健康检查覆盖"
  elif [ -n "$PHP_BIN" ]; then
    php_run "$PREFIX/$CLI_REL" doctor >/dev/null 2>&1 || ok=1
  fi
  return $ok
}

run_health() {
  [ -n "$PORT" ] && command -v curl >/dev/null 2>&1 || return 0
  local i code
  for i in $(seq 1 "$HEALTH_WAIT"); do
    code="$(curl -s -o /dev/null -w '%{http_code}' -m 3 "http://127.0.0.1:$PORT$HEALTH_PATH" 2>/dev/null || echo 000)"
    [ "$code" = "200" ] && return 0
    sleep 1
  done
  return 1
}

prune_backups() {
  local list n
  list="$(backup_dirs)"
  [ -z "$list" ] && return 0
  n="$(echo "$list" | wc -l)"
  [ "$n" -le "$KEEP" ] && return 0
  echo "$list" | head -n "$((n - KEEP))" | while read -r old; do
    rm -rf "$old"
    [ "$JSON" -eq 0 ] && echo "  清理旧备份: $(basename "$old")"
  done
  return 0
}

cleanup_old_code() {
  local d
  for d in $(ls -1d "$PREFIX"/.upgrade-old-* 2>/dev/null); do
    rm -rf "$d"
  done
  return 0
}

# ---------- 回滚 ----------
do_rollback() { # $1=备份目录
  local bk="$1" tmp="" d
  echo "== 回滚到备份 $(basename "$bk") ==" >&2
  ROLLBACK_FAIL=0
  svc_stop || echo "  （停止服务失败，继续）" >&2

  # 1) 代码：优先用备份里的 code.tar.gz（版本精确），否则退回 .upgrade-old-*
  if [ -s "$bk/code.tar.gz" ]; then
    tmp="$(mktemp -d /tmp/tva-rollback-code-XXXXXX)"
    if tar -xzf "$bk/code.tar.gz" -C "$tmp" 2>/dev/null; then
      local okc=1
      for d in $CODE_DIRS; do
        if [ -d "$tmp/$d" ]; then
          rm -rf "$PREFIX/$d" && cp -a "$tmp/$d" "$PREFIX/$d" || okc=0
        fi
      done
      [ -f "$tmp/VERSION" ] && cp -f "$tmp/VERSION" "$PREFIX/VERSION"
      # 备份里没有 plugins（旧版无插件包）时移除升级装入的插件，避免回滚后残留不匹配插件；
      # var/ 与 license.lic 不在此范围，始终保留。
      if [ ! -d "$tmp/plugins" ] && [ -d "$PREFIX/plugins" ]; then
        rm -rf "$PREFIX/plugins" && add PASS rollback-code "已移除升级装入的 plugins（备份中不存在）" \
          || { add FAIL rollback-code "plugins 移除失败"; ROLLBACK_FAIL=1; }
      fi
      [ "$okc" -eq 1 ] && add PASS rollback-code "代码已恢复为 $(cat "$PREFIX/VERSION" 2>/dev/null || echo '?')" \
                       || { add FAIL rollback-code "代码恢复不完整"; ROLLBACK_FAIL=1; }
    else
      add FAIL rollback-code "解包代码备份失败"
      ROLLBACK_FAIL=1
    fi
    rm -rf "$tmp"
  else
    local old
    old="$(ls -1d "$PREFIX"/.upgrade-old-* 2>/dev/null | sort | tail -1)"
    if [ -n "$old" ] && [ -d "$old" ]; then
      local okc=1
      for d in $CODE_DIRS; do
        [ -d "$old/$d" ] || continue
        rm -rf "$PREFIX/$d" && mv "$old/$d" "$PREFIX/$d" || okc=0
      done
      [ -f "$old/VERSION" ] && cp -f "$old/VERSION" "$PREFIX/VERSION"
      if [ ! -d "$old/plugins" ] && [ -d "$PREFIX/plugins" ]; then
        rm -rf "$PREFIX/plugins" && add PASS rollback-code "已移除升级装入的 plugins（旧代码目录中不存在）" \
          || { add FAIL rollback-code "plugins 移除失败"; ROLLBACK_FAIL=1; }
      fi
      [ "$okc" -eq 1 ] && add PASS rollback-code "代码已恢复为 $(cat "$PREFIX/VERSION" 2>/dev/null || echo '?')" \
                       || { add FAIL rollback-code "代码回滚不完整"; ROLLBACK_FAIL=1; }
    else
      add FAIL rollback-code "备份里没有代码归档，也没有旧代码目录"
      ROLLBACK_FAIL=1
    fi
  fi

  # 2) 状态库（旧备份可能仍叫 transcoder.sqlite，按 legacy 兼容）
  local bk_db="$bk/state/$STATE_DB_NAME"
  if [ ! -s "$bk_db" ] && [ -s "$bk/state/transcoder.sqlite" ]; then
    bk_db="$bk/state/transcoder.sqlite"
    add WARN rollback-db-legacy "备份状态库为旧命名 transcoder.sqlite，按兼容方式恢复"
  fi
  if [ -s "$bk_db" ]; then
    mkdir -p "$STATE_DIR"
    rm -f "$DB-wal" "$DB-shm"
    cp -f "$bk_db" "$DB" && add PASS rollback-db "状态库已恢复（$(stat -c %s "$DB") 字节）" \
      || { add FAIL rollback-db "状态库恢复失败"; ROLLBACK_FAIL=1; }
  else
    add WARN rollback-db "备份里没有状态库（仅恢复代码与配置）"
  fi

  # 3) 配置
  if [ -s "$bk/config.tar.gz" ]; then
    tmp="$(mktemp -d /tmp/tva-rollback-cfg-XXXXXX)"
    if tar -xzf "$bk/config.tar.gz" -C "$tmp" 2>/dev/null && [ -d "$tmp/config" ]; then
      mkdir -p "$PREFIX/config"
      cp -a "$tmp/config/." "$PREFIX/config/" \
        && add PASS rollback-config "配置已恢复" \
        || { add FAIL rollback-config "配置恢复失败"; ROLLBACK_FAIL=1; }
    else
      add FAIL rollback-config "解包配置备份失败"
      ROLLBACK_FAIL=1
    fi
    rm -rf "$tmp"
  else
    add WARN rollback-config "备份里没有配置"
  fi

  svc_start || echo "  （启动服务失败，请人工检查）" >&2
  return "$ROLLBACK_FAIL"
}

# ---------- 分支：回滚 / 单频道恢复 ----------
if [ -n "$ROLLBACK_ID" ]; then
  BK="$ROLLBACK_ID"
  [ -d "$BK" ] || BK="$BACKUP_ROOT/$ROLLBACK_ID"
  [ -d "$BK" ] || die "备份不存在: $ROLLBACK_ID" 2
  do_rollback "$BK" || { [ "$JSON" -eq 1 ] && emit_json "rollback-failed"; exit 3; }
  if run_smoke; then add PASS smoke "回滚后冒烟通过"; else add FAIL smoke "回滚后冒烟失败"; fi
  if [ "$JSON" -eq 1 ]; then emit_json "rolled-back"; else
    echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"
    echo "结论：已回滚到 $(cat "$PREFIX/VERSION" 2>/dev/null)（备份 $(basename "$BK")）"
  fi
  [ "$FAIL" -eq 0 ] && exit 0 || exit 1
fi

if [ -n "$RESTORE_CHANNEL" ]; then
  BK="${BACKUP_ID:-$(backup_dirs | tail -1)}"
  [ -d "$BK" ] || BK="$BACKUP_ROOT/$BK"
  [ -d "$BK" ] || die "备份不存在: ${BACKUP_ID:-无可用备份}" 2
  [ -s "$BK/config.tar.gz" ] || die "备份里没有 config.tar.gz" 2
  tmp="$(mktemp -d /tmp/tva-restore-ch-XXXXXX)"
  tar -xzf "$BK/config.tar.gz" -C "$tmp" || die "解包配置失败" 1
  src="$tmp/$CFG_DIR/$RESTORE_CHANNEL$CFG_EXT"
  [ -f "$src" ] || { rm -rf "$tmp"; die "备份里没有频道 $RESTORE_CHANNEL" 1; }
  echo "== 单频道回滚：$RESTORE_CHANNEL（备份 $(basename "$BK")）==" >&2
  svc_stop || add WARN stop "停止服务失败（继续）"
  mkdir -p "$PREFIX/$CFG_DIR"
  cp -f "$src" "$PREFIX/$CFG_DIR/$RESTORE_CHANNEL$CFG_EXT" \
    && add PASS channel-file "${CFG_EXT#.} 已恢复为备份内容" || add FAIL channel-file "写入失败"
  rm -rf "$tmp"
  if [ -n "$CLI_REL" ] && [ -f "$PREFIX/$CLI_REL" ] && [ -n "$PHP_BIN" ]; then
    if php_run "$PREFIX/$CLI_REL" plan "$RESTORE_CHANNEL" --skip-preflight >/dev/null 2>&1; then
      add PASS channel-plan "恢复后的配置能通过预检"
    else
      add FAIL channel-plan "恢复后的配置预检失败"
    fi
  fi
  svc_start || add WARN start "启动服务失败"
  if [ "$JSON" -eq 1 ]; then emit_json "channel-restored"; else
    echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"
  fi
  [ "$FAIL" -eq 0 ] && exit 0 || exit 1
fi

# ---------- 正式升级 ----------
echo "== 停止服务 ==" >&2
if svc_stop; then
  [ "$NO_SERVICE" -eq 1 ] && add WARN stop "未停止服务（--no-service）" || add PASS stop "服务已停止"
else
  add WARN stop "停止失败（继续）"
fi
sock="$(find "$DATA_DIR/var/run" -maxdepth 1 -name '*.sock' 2>/dev/null | head -1)"
if [ -n "$sock" ]; then
  for i in $(seq 1 "$LEASE_WAIT"); do [ -S "$sock" ] || break; sleep 1; done
  [ -S "$sock" ] && add WARN lease "控制面 socket 仍存在（继续，启动时会重试）" || add PASS lease "控制面 socket 已释放"
fi

echo "== 备份 ==" >&2
BK="$(make_backup)"
if [ -z "$BK" ] || [ ! -d "$BK" ]; then
  add FAIL backup "备份失败，已中止（未改动任何代码与数据）"
  svc_start || true
  [ "$JSON" -eq 1 ] && emit_json "aborted" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; }
  exit 1
fi
add PASS backup "备份 $(basename "$BK")（状态库 $([ -s "$BK/state/$STATE_DB_NAME" ] && echo 有 || echo 无)，代码 $([ -s "$BK/code.tar.gz" ] && echo 有 || echo 无)，配置 $([ -s "$BK/config.tar.gz" ] && echo 有 || echo 无)）"

echo "== 替换代码 ==" >&2
if ! swap_code "$DIST_DIR"; then
  add FAIL swap "代码替换失败，尝试回滚"
  do_rollback "$BK" || true
  [ "$JSON" -eq 1 ] && emit_json "rolled-back" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; }
  exit 1
fi
NEWV="$(cat "$PREFIX/VERSION" 2>/dev/null || echo '?')"
add PASS swap "代码已替换为新版本 $NEWV"

echo "== 迁移 ==" >&2
if run_migrate; then add PASS migrate "迁移/初始化完成"; else add FAIL migrate "迁移失败"; fi

echo "== 冒烟 ==" >&2
if [ "$FAIL" -eq 0 ] && run_smoke; then add PASS smoke "冒烟通过"; else add FAIL smoke "冒烟失败"; fi

echo "== 启动服务 ==" >&2
if [ "$NO_SERVICE" -eq 1 ]; then
  add WARN start "未启动服务（--no-service），请手工启动"
elif [ "$FAIL" -eq 0 ] && svc_start; then
  add PASS start "服务已启动"
  if health_skip_reason="$(health_will_skip)"; then
    # 无站点 / 未监听 / 显式跳过：健康检查不适用，记 SKIP 且不计 FAIL（不会触发自动回滚）。
    add WARN health "SKIP 健康检查：${health_skip_reason}；服务进程状态已单独校验"
  elif [ -n "$PORT" ]; then
    run_health && add PASS health "健康接口 200" || add FAIL health "健康接口未在时限内返回 200"
  fi
else
  [ "$FAIL" -eq 0 ] && add FAIL start "启动失败"
fi

if [ "$FAIL" -gt 0 ]; then
  if [ "$NO_ROLLBACK" -eq 1 ]; then
    add WARN rollback "已要求不回滚；请人工处理"
    [ "$JSON" -eq 1 ] && emit_json "failed" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; }
    exit 1
  fi
  echo "== 自动回滚 ==" >&2
  if ! do_rollback "$BK"; then
    [ "$JSON" -eq 1 ] && emit_json "rollback-failed" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; echo "结论：回滚失败，需要人工介入"; }
    exit 3
  fi
  if run_smoke; then add PASS smoke-after-rollback "回滚后冒烟通过"; else add WARN smoke-after-rollback "回滚后冒烟仍失败（原状态问题或备份不完整）"; fi
  [ "$JSON" -eq 1 ] && emit_json "rolled-back" || { echo; echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"; echo "结论：升级失败，已回滚到 $(cat "$PREFIX/VERSION" 2>/dev/null)"; }
  exit 1
fi

cleanup_old_code
prune_backups
[ -n "$TMP_DIST" ] && rm -rf "$TMP_DIST"

if [ "$JSON" -eq 1 ]; then
  emit_json "upgraded"
else
  echo
  echo "汇总：PASS=$PASS WARN=$WARN FAIL=$FAIL"
  echo "结论：升级完成，新版本 $(cat "$PREFIX/VERSION" 2>/dev/null)（备份 $(basename "$BK")）"
fi
exit 0
