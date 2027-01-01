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
#   ./verify.sh --subsystem live-recorder --prefix ... --port 18300 --https-port 18343 --strict-health
#   --strict-health：子系统健康接口（transcoder /api/v1/health；recorder /health）不可达或非 200 判 FAIL（安装验收用；升级冒烟默认仍为 WARN）
#   --no-site：跳过站点/管理面/证书检查（无站点安装时使用）
#
# 退出码：0 全部通过（WARN 不影响）；1 存在 FAIL；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
PORT=""
HTTPS_PORT=""
CLI_REL="bin/tvatask"
PHP_BIN="${TVA_PHP:-}"
JSON=0
STRICT_HEALTH=0
CLI_REL_SET=0
NO_SITE=0

usage() { awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --cli) CLI_REL="${2:-}"; CLI_REL_SET=1; shift 2 ;;
    --port) PORT="${2:-}"; shift 2 ;;
    --https-port) HTTPS_PORT="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    --strict-health) STRICT_HEALTH=1; shift ;;
    --no-site) NO_SITE=1; shift ;;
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
IS_RECORDER=0
case "$SUBSYSTEM" in
  live-recorder|recorder) IS_RECORDER=1; HEALTH_PATH="/health"; [ -n "$HTTPS_PORT" ] || HTTPS_PORT=18343 ;;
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

# 7) recorder 验收补充（B4/B5）：管理台可达性/访问配置/初始凭据/证书 SAN/同机端口
if [ "$IS_RECORDER" -eq 1 ]; then
  PUBLIC_HOST=""
  ALLOWED_HOSTS=""
  TRUSTED_PROXIES=""
  METRICS_MODE=""
  if [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] && [ -f "$PREFIX/src/bootstrap.php" ]; then
    info="$(TVA_VERIFY_PREFIX="$PREFIX" "$PHP_BIN" -r '
      require getenv("TVA_VERIFY_PREFIX") . "/src/bootstrap.php";
      $c = \Tva\Recorder\Support\Config::load(getenv("TVA_VERIFY_PREFIX"));
      echo "PUBLIC_HOST=" . str_replace(["\r", "\n"], "", (string)($c["server"]["public_host"] ?? "")) . "\n";
      echo "ALLOWED_HOSTS=" . implode(",", array_map("strval", (array)($c["server"]["allowed_hosts"] ?? []))) . "\n";
      echo "TRUSTED_PROXIES=" . implode(",", array_map("strval", (array)($c["access"]["trusted_proxies"] ?? []))) . "\n";
      echo "METRICS_MODE=" . (string)($c["access"]["metrics"] ?? "") . "\n";
    ' 2>/dev/null || true)"
    PUBLIC_HOST="$(printf '%s\n' "$info" | sed -n 's/^PUBLIC_HOST=//p' | head -1)"
    ALLOWED_HOSTS="$(printf '%s\n' "$info" | sed -n 's/^ALLOWED_HOSTS=//p' | head -1)"
    TRUSTED_PROXIES="$(printf '%s\n' "$info" | sed -n 's/^TRUSTED_PROXIES=//p' | head -1)"
    METRICS_MODE="$(printf '%s\n' "$info" | sed -n 's/^METRICS_MODE=//p' | head -1)"
  else
    add WARN recorder-config "无法读取 recorder 配置（PHP 或 src/bootstrap.php 缺失）"
  fi

  if [ -n "$PORT" ] && command -v curl >/dev/null 2>&1; then
    hbody="$(curl -s -m 3 "http://127.0.0.1:$PORT$HEALTH_PATH" 2>/dev/null || true)"
    if printf '%s' "$hbody" | grep -q '"service":"live-recorder"' \
       && printf '%s' "$hbody" | grep -q '"status":"ok"' \
       && printf '%s' "$hbody" | grep -q '"ok":true' \
       && ! printf '%s' "$hbody" | grep -Eqi '"(lease|owner|fencing|pid|running_pid|run_path|output_dir)"'; then
      add PASS health-dto "新 /health DTO（service/version/status，无内部字段）"
    else
      add FAIL health-dto "健康响应不符合新 DTO 或含内部字段"
    fi
    if [ -n "$METRICS_MODE" ]; then
      mcode="$(curl -s -o /dev/null -w '%{http_code}' --max-redirs 0 -m 3 "http://127.0.0.1:$PORT/metrics" 2>/dev/null || true)"
      [ -n "$mcode" ] || mcode="000"
      case "$METRICS_MODE" in
        token) if [ "$mcode" = "401" ]; then add PASS metrics-policy "/metrics 匿名 401（策略 token）"; else add FAIL metrics-policy "/metrics 匿名返回 $mcode（策略 token 应 401）"; fi ;;
        public) if [ "$mcode" = "200" ]; then add PASS metrics-policy "/metrics 匿名 200（策略 public）"; else add FAIL metrics-policy "/metrics 匿名返回 $mcode（策略 public 应 200）"; fi ;;
        local) if [ "$mcode" = "200" ]; then add PASS metrics-policy "/metrics 本机 200（策略 local）"; else add FAIL metrics-policy "/metrics 本机返回 $mcode（策略 local 应 200）"; fi ;;
        *) add WARN metrics-policy "未知 access.metrics 策略：$METRICS_MODE" ;;
      esac
    fi
  fi

  if [ -n "$TRUSTED_PROXIES" ]; then
    add PASS trusted-proxies "access.trusted_proxies=$TRUSTED_PROXIES"
  else
    add WARN trusted-proxies "access.trusted_proxies 未配置（Caddy/FrankenPHP 反代下管理面可能 308 循环）"
  fi
  if [ -n "$PUBLIC_HOST" ] || [ -n "$ALLOWED_HOSTS" ]; then
    add PASS public-host "public_host=${PUBLIC_HOST:-（空）} allowed_hosts=${ALLOWED_HOSTS:-（空）}"
  else
    add WARN public-host "public_host/allowed_hosts 未配置（HTTP→HTTPS 308 将回退 localhost）"
  fi

  if [ "$NO_SITE" -eq 1 ]; then
    add WARN site-checks "已跳过（--no-site：未安装站点）"
  elif [ -n "$HTTPS_PORT" ] && command -v curl >/dev/null 2>&1; then
    scode="$(curl -sk -o /dev/null -w '%{http_code}' --max-redirs 0 -m 5 "https://127.0.0.1:$HTTPS_PORT/admin/signin" 2>/dev/null || true)"
    [ -n "$scode" ] || scode="000"
    if [ "$scode" = "200" ]; then
      add PASS admin-signin "HTTPS /admin/signin 200（无 308 循环）"
    else
      add FAIL admin-signin "HTTPS /admin/signin 返回 $scode（期望 200；检查 trusted_proxies/public_host 与站点）"
    fi

    acode="$(curl -sk -o /dev/null -w '%{http_code}' --max-redirs 0 -m 5 "https://127.0.0.1:$HTTPS_PORT/api/v1/tasks" 2>/dev/null || true)"
    [ -n "$acode" ] || acode="000"
    if [ "$acode" = "401" ]; then
      add PASS api-anon "HTTPS /api/v1/tasks 匿名 401"
    else
      add FAIL api-anon "HTTPS /api/v1/tasks 匿名返回 $acode（期望 401）"
    fi

    check_host="$PUBLIC_HOST"
    if [ -z "$check_host" ] && [ -n "$ALLOWED_HOSTS" ]; then
      check_host="$(printf '%s' "$ALLOWED_HOSTS" | cut -d, -f1)"
    fi
    if [ -n "$check_host" ]; then
      hdr="/tmp/tva-verify-h.$$"
      hcode="$(curl -s -o /dev/null -D "$hdr" -w '%{http_code}' --max-redirs 0 -m 5 -H "Host: $check_host" "http://127.0.0.1:$PORT/admin" 2>/dev/null || true)"
      [ -n "$hcode" ] || hcode="000"
      loc="$(awk 'BEGIN{IGNORECASE=1} /^location:/{sub(/^[^:]*:[[:space:]]*/,""); print; exit}' "$hdr" 2>/dev/null | tr -d '\r')"
      rm -f "$hdr"
      if [ "$hcode" = "308" ] && printf '%s' "$loc" | grep -q "^https://$check_host"; then
        add PASS admin-http-308 "HTTP /admin 308 -> $loc"
      else
        add FAIL admin-http-308 "HTTP /admin 返回 $hcode，Location=$loc（期望 308 且指向 https://$check_host）"
      fi
    else
      add WARN admin-http-308 "未配置 public_host/allowed_hosts，跳过 308 目标校验"
    fi

    admin_init="$PREFIX/var/state/admin-init.txt"
    if [ -f "$admin_init" ]; then
      amode="$(stat -c '%a' "$admin_init" 2>/dev/null || echo '?')"
      aowner="$(stat -c '%u:%g' "$admin_init" 2>/dev/null || echo '?')"
      downer="$(stat -c '%u:%g' "$PREFIX/var/state" 2>/dev/null || echo '?')"
      if { [ "$amode" = "600" ] || [ "$amode" = "0600" ]; } && [ "$aowner" = "$downer" ]; then
        add PASS admin-init "初始管理员凭据 0600 且属主与状态目录一致"
      else
        add FAIL admin-init "初始管理员凭据权限/属主不符（mode=$amode owner=$aowner state_owner=$downer）"
      fi
    else
      add WARN admin-init "尚未生成（daemon 首次启动后生成；确认 daemon 已启动）"
    fi

    caddy_dir="${FRAMPP_HOME:-/opt/frampp}/etc/caddy.d"
    frag=""
    for cand in "$caddy_dir/live-recorder.caddy" "$caddy_dir/$SUBSYSTEM.caddy" "$caddy_dir/recorder.caddy"; do
      if [ -f "$cand" ]; then frag="$cand"; break; fi
    done
    cert=""
    if [ -n "$frag" ]; then cert="$(awk '/^[[:space:]]*tls[[:space:]]/{print $2; exit}' "$frag" 2>/dev/null)"; fi
    [ -n "$cert" ] || cert="$PREFIX/var/state/tls/internal-cert.pem"
    if [ -f "$cert" ] && command -v openssl >/dev/null 2>&1; then
      ctext="$(openssl x509 -in "$cert" -noout -text 2>/dev/null || true)"
      san_host="$PUBLIC_HOST"
      if [ -z "$san_host" ] && [ -n "$ALLOWED_HOSTS" ]; then san_host="$(printf '%s' "$ALLOWED_HOSTS" | cut -d, -f1)"; fi
      if [ -n "$san_host" ]; then
        case "$san_host" in
          \[*\]:*) san_host="${san_host%]:*}"; san_host="${san_host#\[}" ;;
          *:*) if [ "$(printf '%s' "$san_host" | awk -F: '{print NF}')" -eq 2 ] && printf '%s' "${san_host##*:}" | grep -Eq '^[0-9]+$'; then san_host="${san_host%:*}"; fi ;;
        esac
        if printf '%s' "$ctext" | grep -q "DNS:${san_host}" || printf '%s' "$ctext" | grep -q "IP Address:${san_host}"; then
          add PASS cert-san "HTTPS 证书 SAN 包含 $san_host"
        else
          add FAIL cert-san "HTTPS 证书 SAN 不含 $san_host（cert=$cert）"
        fi
      else
        add WARN cert-san "未配置 public_host/allowed_hosts，无法校验 SAN 主机名"
      fi
    else
      add WARN cert-san "证书文件或 openssl 不可用：$cert"
    fi

    for p in 8080 8081; do
      pcode="$(curl -s -o /dev/null -w '%{http_code}' -m 2 "http://127.0.0.1:$p/" 2>/dev/null || true)"
      [ -n "$pcode" ] || pcode="000"
      if [ "$pcode" != "000" ]; then
        add PASS "port-$p" "$p 可达（$pcode；未受本次站点安装影响）"
      else
        add WARN "port-$p" "$p 未监听或不可达（非 frampp 环境可忽略）"
      fi
    done
  else
    add WARN site-checks "跳过（缺少 HTTPS 端口或 curl）"
  fi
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
