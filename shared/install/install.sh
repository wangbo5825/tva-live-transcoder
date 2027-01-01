#!/bin/bash
# streaming2026 一键安装（T6-16）：零参数即可标准安装，也可按需覆盖。
#
# 用法（在解包后的安装包目录内执行）：
#   sudo ./install/install.sh
#   sudo ./install/install.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#        [--port 18100] [--php /opt/frampp/bin/php] [--run-as <用户>]
#        [--supervisor none|systemd|systemd-user|auto]   （默认 none：不装系统服务，用 bin/start.sh 启停）
#        [--runtime-package /path/frampp-*.run --runtime-sha256 <hex> | --skip-runtime]
#        [--public-host <域名>] [--allowed-hosts a,b] [--trusted-proxies 127.0.0.1]
#        [--no-site] [--check | --dry-run]
#
# 默认流程：环境检查 → 目录/代码 → 运行时 → 站点 → 冒烟；安装后执行 <prefix>/bin/start.sh 启动。
# --dry-run 只打印将执行的操作，不执行检查、不写入文件，也不代表安装成功。
# systemd 服务是可选的最后一步：安装时显式 --supervisor systemd（或事后执行
#   install/install-service.sh --subsystem <子系统> --prefix <prefix> --supervisor systemd）。
#
# 退出码：0 成功；1 失败（fail-fast，打印失败步骤与单步复现命令）。

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
PORT=""
PHP_BIN=""
RUNTIME_PACKAGE=""
RUNTIME_SHA256=""
SKIP_RUNTIME=0
NO_SITE=0
CHECK=0
DRY=0
SUPERVISOR="none"
RUN_AS="root"
PUBLIC_HOST="${TVA_RECORDER_PUBLIC_HOST:-}"
ALLOWED_HOSTS="${TVA_RECORDER_ALLOWED_HOSTS:-}"
TRUSTED_PROXIES="${TVA_RECORDER_TRUSTED_PROXIES:-}"

HERE="$(cd "$(dirname "$0")" && pwd)"
PKG_ROOT="$(cd "$HERE/.." && pwd)"

usage() { sed -n '2,16p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --port) PORT="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    --runtime-package) RUNTIME_PACKAGE="${2:-}"; shift 2 ;;
    --runtime-sha256) RUNTIME_SHA256="${2:-}"; shift 2 ;;
    --skip-runtime) SKIP_RUNTIME=1; shift ;;
    --no-site) NO_SITE=1; shift ;;
    --supervisor) SUPERVISOR="${2:-}"; shift 2 ;;
    --run-as) RUN_AS="${2:-}"; shift 2 ;;
    --public-host) PUBLIC_HOST="${2:-}"; shift 2 ;;
    --allowed-hosts) ALLOWED_HOSTS="${2:-}"; shift 2 ;;
    --trusted-proxies) TRUSTED_PROXIES="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    --dry-run) DRY=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

# 零参数：按优先级推断子系统
#   ① --subsystem（已在上面解析）
#   ② 包内 MANIFEST 的 subsystem: 字段（build-package.sh 生成）
#   ③ 目录名剥掉 -<semver>-linux-<arch>[-<edition>] 后缀
#   ④ 都不行就报错并提示 --subsystem（绝不静默回落 live-transcoder）
infer_from_manifest() {
  [ -f "$PKG_ROOT/MANIFEST" ] || return 1
  sed -n 's/^subsystem:[[:space:]]*\([a-z0-9][a-z0-9-]*\)[[:space:]]*$/\1/p' "$PKG_ROOT/MANIFEST" | head -1
}

infer_from_dirname() {
  basename "$PKG_ROOT" \
    | sed -nE 's/^(.+)-[0-9]+\.[0-9]+\.[0-9]+-linux-[A-Za-z0-9_]+(-[a-z0-9]+)?$/\1/p' \
    | head -1
}

if [ -z "$SUBSYSTEM" ]; then
  base="$(basename "$PKG_ROOT")"
  SUBSYSTEM="$(infer_from_manifest)"
  if [ -n "$SUBSYSTEM" ]; then
    echo "  子系统来源: MANIFEST（$SUBSYSTEM）"
  else
    SUBSYSTEM="$(infer_from_dirname)"
    [ -n "$SUBSYSTEM" ] && echo "  子系统来源: 包目录名（$SUBSYSTEM）"
  fi
  if [ -z "$SUBSYSTEM" ]; then
    echo "ERROR: 无法推断子系统（包目录: $base，MANIFEST 缺失或无 subsystem 字段）" >&2
    echo "请显式指定：sudo ./install/install.sh --subsystem <子系统名> [--prefix /opt/streaming2026/<子系统名>]" >&2
    echo "已知子系统端口段：live-transcoder=18100 live-distributor=18200 live-recorder/recorder=18300 vod=18400" >&2
    exit 2
  fi
fi

case "$SUBSYSTEM" in
  live-transcoder) default_port=18100 ;;
  live-distributor) default_port=18200 ;;
  live-recorder|recorder) default_port=18300 ;;
  vod) default_port=18400 ;;
  *) default_port=18100 ;;
esac
IS_RECORDER=0
case "$SUBSYSTEM" in
  live-recorder|recorder) IS_RECORDER=1; HEALTH_PATH="/health" ;;
  *) HEALTH_PATH="/api/v1/health" ;;
esac
if [ "$IS_RECORDER" -eq 1 ] && [ -z "$TRUSTED_PROXIES" ]; then
  # 同机 Caddy/FrankenPHP 反代到 PHP 的来源（与 install-site.sh 默认一致）；可在命令行/环境显式覆盖。
  TRUSTED_PROXIES="127.0.0.1"
fi
[ -n "$PREFIX" ] || PREFIX="/opt/streaming2026/$SUBSYSTEM"
[ -n "$PORT" ] || PORT="$default_port"

case "$SUPERVISOR" in
  auto|systemd|systemd-user|none) ;;
  *) echo "未知 --supervisor: $SUPERVISOR（auto|systemd|systemd-user|none）" >&2; exit 2 ;;
esac

if [ -z "$PHP_BIN" ]; then
  if [ -n "${TVA_PHP:-}" ]; then
    PHP_BIN="$TVA_PHP"
  elif [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
    PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then
    PHP_BIN=/opt/frampp/bin/php
  elif command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
  fi
fi

is_root() { [ "$(id -u)" -eq 0 ]; }

if [ "$CHECK" -eq 0 ] && [ "$DRY" -eq 0 ] && ! is_root; then
  echo "需要 root，请执行: sudo $0 $*" >&2
  exit 1
fi

if [ "$SUPERVISOR" = "auto" ]; then
  if is_root && command -v systemctl >/dev/null 2>&1; then
    SUPERVISOR=systemd
  else
    SUPERVISOR=none
  fi
fi

if [ "$RUN_AS" != "root" ] && ! id -u "$RUN_AS" >/dev/null 2>&1; then
  echo "ERROR: 运行用户不存在: $RUN_AS（先创建用户，或改用 --run-as root）" >&2
  exit 2
fi

echo "== 一键安装 $SUBSYSTEM =="
echo "  包目录: $PKG_ROOT"
echo "  prefix: $PREFIX"
echo "  port  : $PORT"
echo "  php   : ${PHP_BIN:-（未找到，运行时步骤会提示）}"
echo "  监管  : $SUPERVISOR"
if [ "$DRY" -eq 1 ]; then
  echo "  [DRY-RUN] 试运行：只打印将执行的操作，不执行任何检查、不写入任何文件；本次输出不代表安装成功。"
fi

step() { echo; echo "[$1/6] $2"; }
run() {
  if [ "$DRY" -eq 1 ]; then echo "  + $*"; return 0; fi
  "$@"
}
php_flag() { [ -n "$PHP_BIN" ] && printf '%s' "--php $PHP_BIN"; }

fail() {
  echo >&2; echo "失败于：$1" >&2; echo "复现：$2" >&2; exit 1
}

if [ "$CHECK" -eq 1 ]; then
  step 1 "环境检查（--check）"
  run bash "$HERE/check-env.sh" --subsystem "$SUBSYSTEM" --check $(php_flag) || fail "环境检查" "bash install/check-env.sh --subsystem $SUBSYSTEM --check $(php_flag)"
  step 2 "目录结构（--check）"
  if [ -d "$PREFIX" ]; then
    if ! run bash "$HERE/init-dirs.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" --check; then
      if [ "$(id -u)" -ne 0 ]; then
        echo "  [WARN] 目录属主/权限检查需要 root（非 root 跳过；完整验收请用 sudo）"
      else
        fail "目录检查" "bash install/init-dirs.sh --subsystem $SUBSYSTEM --prefix $PREFIX --check"
      fi
    fi
  else
    echo "  （prefix 尚不存在，跳过目录检查）"
  fi
  step 3 "运行时（--check）"
  run bash "$HERE/install-runtime.sh" --check || fail "运行时检查" "bash install/install-runtime.sh --check"
  if [ "$DRY" -eq 1 ]; then
    echo; echo "试运行结束（--check --dry-run）：未执行任何检查，未验证环境。"
    exit 0
  fi
  echo; echo "检查完成：PASS（未做任何写入）"
  exit 0
fi

step 1 "环境检查"
run bash "$HERE/check-env.sh" --subsystem "$SUBSYSTEM" --check $(php_flag) || fail "环境检查" "bash install/check-env.sh --subsystem $SUBSYSTEM --check $(php_flag)"

step 2 "目录初始化与代码部署"
run bash "$HERE/init-dirs.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" || fail "目录初始化" "sudo bash install/init-dirs.sh --subsystem $SUBSYSTEM --prefix $PREFIX"
if [ "$DRY" -eq 0 ] && [ "$PKG_ROOT" != "$(cd "$PREFIX" 2>/dev/null && pwd)" ]; then
  for d in bin src public config templates install; do
    if [ -d "$PKG_ROOT/$d" ]; then
      mkdir -p "$PREFIX/$d" || fail "创建目录 $PREFIX/$d 失败" "mkdir -p $PREFIX/$d"
      cp -a "$PKG_ROOT/$d/." "$PREFIX/$d/" || fail "复制 $d 失败" "cp -a \"$PKG_ROOT/$d/.\" \"$PREFIX/$d/\""
    fi
  done
  [ -f "$PKG_ROOT/VERSION" ] && cp -f "$PKG_ROOT/VERSION" "$PREFIX/VERSION"
  # 许可与归属文件随安装部署（Apache 2.0 §4(a)/§4(d)）
  for f in LICENSE NOTICE; do
    [ -f "$PKG_ROOT/$f" ] && cp -f "$PKG_ROOT/$f" "$PREFIX/$f"
  done
  echo "  代码已部署到 $PREFIX"
fi
# cp -a 可能把源 config/ 的 0755 带到目标，安装后重新收紧；var/ 始终 0700
if [ "$DRY" -eq 0 ]; then
  chmod 0700 "$PREFIX/config" "$PREFIX/var" 2>/dev/null || true
fi

# --run-as 非 root：代码与数据目录交给运行用户（配置目录 0700，别的用户读不了）
if [ "$RUN_AS" != "root" ] && [ "$DRY" -eq 0 ]; then
  for d in bin src public config templates var; do
    if [ -e "$PREFIX/$d" ]; then
      chown -R "$RUN_AS" "$PREFIX/$d" || fail "运行用户" "chown -R $RUN_AS $PREFIX/$d"
    fi
  done
  echo "  运行用户：$RUN_AS（代码与数据目录已移交）"
fi

# 记录解析到的 PHP 绝对路径：bin/start.sh（无 systemd 直接启停）优先读它，避免依赖 PATH。
if [ "$DRY" -eq 0 ] && [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ]; then
  mkdir -p "$PREFIX/var/state" 2>/dev/null || true
  if printf '%s\n' "$PHP_BIN" > "$PREFIX/var/state/php-path" 2>/dev/null; then
    chmod 0644 "$PREFIX/var/state/php-path" 2>/dev/null || true
    if [ "$RUN_AS" != "root" ]; then chown "$RUN_AS" "$PREFIX/var/state/php-path" 2>/dev/null || true; fi
    echo "  PHP 路径已记录：$PREFIX/var/state/php-path → $PHP_BIN"
  fi
fi

step 3 "运行时"
if [ "$SKIP_RUNTIME" -eq 1 ]; then
  echo "  （--skip-runtime：跳过运行时安装/检查，使用系统 PHP）"
elif [ -n "$RUNTIME_PACKAGE" ]; then
  [ -n "$RUNTIME_SHA256" ] || fail "运行时安装" "需要 --runtime-sha256 <hex> 校验安装包"
  run bash "$HERE/install-runtime.sh" --package "$RUNTIME_PACKAGE" --sha256 "$RUNTIME_SHA256" || fail "运行时安装" "sudo bash install/install-runtime.sh --package $RUNTIME_PACKAGE --sha256 $RUNTIME_SHA256"
else
  if ! run bash "$HERE/install-runtime.sh" --check; then
    echo "  [HINT] 未检测到可用运行时：请加 --runtime-package <frampp-*.run> --runtime-sha256 <hex> 安装，或先手工安装 FRAMPP 后重试。" >&2
    fail "运行时检查" "bash install/install-runtime.sh --check"
  fi
fi

step 4 "系统服务"
if [ "$SUPERVISOR" = "none" ]; then
  # 默认：不安装、不启动任何系统服务，用 bin/start.sh 手动启停。
  echo "  未安装系统服务（默认）。启动：$PREFIX/bin/start.sh；停止：$PREFIX/bin/stop.sh；状态：$PREFIX/bin/status.sh；要装 systemd 服务请执行 install/install-service.sh --subsystem $SUBSYSTEM --prefix $PREFIX --supervisor systemd"
  # 该前缀之前用系统服务装过（旧版默认）时只提示、不擅自改动：旧 unit 可能仍会自动拉起守护进程。
  for unitfile in "/etc/systemd/system/streaming2026-${SUBSYSTEM}.service" "${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user/streaming2026-${SUBSYSTEM}.service"; do
    if [ -f "$unitfile" ]; then
      echo "  [WARN] 检测到已存在的 systemd 单元：$unitfile"
      echo "         （它可能仍会开机自启；不想用请执行 $PREFIX/install/uninstall-service.sh --subsystem $SUBSYSTEM）"
    fi
  done
else
  run bash "$HERE/install-service.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" --run-as "$RUN_AS" --supervisor "$SUPERVISOR" || fail "服务安装" "sudo bash install/install-service.sh --subsystem $SUBSYSTEM --prefix $PREFIX --run-as $RUN_AS --supervisor $SUPERVISOR"
fi

step 5 "站点与端口"
if [ "$NO_SITE" -eq 1 ]; then
  echo "  （--no-site：跳过站点配置）"
else
  site_args=(--subsystem "$SUBSYSTEM" --prefix "$PREFIX" --port "$PORT")
  if [ "$IS_RECORDER" -eq 1 ]; then
    [ -n "$PUBLIC_HOST" ] && site_args+=(--public-host "$PUBLIC_HOST")
    [ -n "$ALLOWED_HOSTS" ] && site_args+=(--allowed-hosts "$ALLOWED_HOSTS")
    [ -n "$TRUSTED_PROXIES" ] && site_args+=(--trusted-proxies "$TRUSTED_PROXIES")
    [ -n "$PHP_BIN" ] && site_args+=(--php "$PHP_BIN")
    if [ -z "$PUBLIC_HOST" ] && [ -z "$ALLOWED_HOSTS" ]; then
      echo "  [WARN] 未指定 --public-host/--allowed-hosts：公网 HTTP→HTTPS 308 可能回退到 localhost；请用 --public-host <域名> 或 TVA_RECORDER_PUBLIC_HOST 指定"
    fi
  fi
  run bash "$HERE/install-site.sh" "${site_args[@]}" || fail "站点安装" "sudo bash install/install-site.sh --subsystem $SUBSYSTEM --prefix $PREFIX --port $PORT"
  echo "  重载 FrankenPHP（Caddy 热重载可能因既有 access_filter 实例名重复而失败，使用 frampp restart 完整重启）"
  run bash -c "FRAMPP_HOME=\${FRAMPP_HOME:-/opt/frampp}; \$FRAMPP_HOME/bin/frampp restart frankenphp >/dev/null 2>&1 || true"
  if [ "$IS_RECORDER" -eq 1 ]; then
    if [ "$DRY" -eq 1 ]; then
      echo "  + 应用 access.trusted_proxies=$TRUSTED_PROXIES（$HERE/recorder-apply-proxies.php）"
    elif [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] && [ -f "$HERE/recorder-apply-proxies.php" ]; then
      applied=0
      if [ "$(id -u)" -eq 0 ] && [ "$RUN_AS" != "root" ] && command -v runuser >/dev/null 2>&1; then
        runuser -u "$RUN_AS" -- env TVA_RECORDER_PREFIX="$PREFIX" TVA_RECORDER_TRUSTED_PROXIES="$TRUSTED_PROXIES" "$PHP_BIN" "$HERE/recorder-apply-proxies.php" && applied=1 || true
      else
        TVA_RECORDER_PREFIX="$PREFIX" TVA_RECORDER_TRUSTED_PROXIES="$TRUSTED_PROXIES" "$PHP_BIN" "$HERE/recorder-apply-proxies.php" && applied=1 || true
      fi
      [ "$applied" -eq 1 ] || echo "  [WARN] access.trusted_proxies 未自动应用；daemon 启动后执行：TVA_RECORDER_PREFIX=$PREFIX TVA_RECORDER_TRUSTED_PROXIES=$TRUSTED_PROXIES $PHP_BIN $HERE/recorder-apply-proxies.php"
    else
      echo "  [WARN] 未找到 PHP 或 recorder-apply-proxies.php，未应用 access.trusted_proxies（deploy.json 默认值在首次启动生效）"
    fi
  fi
fi

step 6 "冒烟验证"
STRICT_HEALTH=1
if [ "$NO_SITE" -eq 1 ]; then
  # 未安装站点时没有可访问的 HTTP 入口，健康检查不参与判定（避免 --no-site 假 FAIL）
  STRICT_HEALTH=0
elif [ "$SUPERVISOR" = "none" ]; then
  # 默认无托管：安装过程不会启动守护进程，健康检查不参与判定（避免假 FAIL）；
  # 提示用 start.sh 启动后再验证。
  STRICT_HEALTH=0
  echo "  （未安装系统服务：安装过程不启动守护进程。执行 $PREFIX/bin/start.sh 启动后，用 bin/status.sh 与 curl http://127.0.0.1:$PORT$HEALTH_PATH 验证）"
fi
if [ "$DRY" -eq 0 ] && [ "$STRICT_HEALTH" -eq 1 ] && command -v curl >/dev/null 2>&1; then
  # 服务刚启动时守护进程尚未写入租约，短暂等待健康接口 200（最多 60s），避免安装假失败
  waited=0
  code=""
  while [ "$waited" -lt 60 ]; do
    code="$(curl -s -o /dev/null -w '%{http_code}' -m 2 "http://127.0.0.1:$PORT$HEALTH_PATH" 2>/dev/null || true)"
    [ -n "$code" ] || code="000"
    [ "$code" = "200" ] && break
    sleep 2; waited=$((waited + 2))
  done
  echo "  （健康检查等待 ${waited}s，HTTP ${code}）"
fi
if [ "$STRICT_HEALTH" -eq 1 ]; then
  run bash "$HERE/verify.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" --port "$PORT" --strict-health $(php_flag) $( [ "$NO_SITE" -eq 1 ] && echo --no-site ) || fail "冒烟验证" "sudo bash install/verify.sh --subsystem $SUBSYSTEM --prefix $PREFIX --port $PORT --strict-health $(php_flag)"
else
  run bash "$HERE/verify.sh" --subsystem "$SUBSYSTEM" --prefix "$PREFIX" --port "$PORT" $(php_flag) $( [ "$NO_SITE" -eq 1 ] && echo --no-site ) || fail "冒烟验证" "sudo bash install/verify.sh --subsystem $SUBSYSTEM --prefix $PREFIX --port $PORT $(php_flag)"
fi

echo
if [ "$DRY" -eq 1 ]; then
  echo "试运行结束（--dry-run）：未执行任何检查、未写入任何文件，未验证安装；请去掉 --dry-run 正式安装。"
  exit 0
fi
echo "安装完成：PASS，FAIL=0"
if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
  echo "站点：http://127.0.0.1:$PORT$HEALTH_PATH"
  echo "管理台：https://${PUBLIC_HOST:-127.0.0.1}:18343/admin （登录页 /admin/signin）"
  echo "初始管理员凭据：$PREFIX/var/state/admin-init.txt（daemon 首次启动生成，0600，仅首次交接；首次登录强制改密，文件随即删除；不要打印/写日志）"
  echo "API 令牌：$PREFIX/var/state/api-token.txt（守护进程首次启动生成，0600）"
  echo "访问控制配置：$PREFIX/config/deploy.json（public_host/trusted_proxies；HTTP→HTTPS 308 与管理面反代依赖）"
else
  echo "管理台：http://127.0.0.1:$PORT/admin"
fi
if [ "$SUPERVISOR" = "none" ]; then
  echo "启动：$PREFIX/bin/start.sh   （停止：$PREFIX/bin/stop.sh；状态：$PREFIX/bin/status.sh）"
  if [ "$RUN_AS" != "root" ]; then
    echo "  运行用户为 $RUN_AS：请以该用户执行，例如 sudo -u $RUN_AS $PREFIX/bin/start.sh"
  fi
fi
exit 0
