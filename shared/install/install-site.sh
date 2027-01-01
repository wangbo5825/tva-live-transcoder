#!/bin/bash
# streaming2026 共享基础环境：Web 站点安装（frampp / FrankenPHP）
#
# 契约见 ../README.md 第 5 节：端口与访问控制由 frampp 站点配置完成，
# 安装脚本不越权改防火墙。本脚本只生成一个 caddy 片段：
#   root → <prefix>/public，端口默认按子系统端口段（live-transcoder=18100）
# 生成后重载站点才生效：$FRAMPP_HOME/bin/frampp stop frankenphp && $FRAMPP_HOME/bin/frampp start frankenphp
#
# 用法：
#   ./install-site.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#   ./install-site.sh --subsystem live-transcoder --prefix ... --port 18100
#   ./install-site.sh --subsystem live-transcoder --prefix ... --caddy-dir /opt/frampp/etc/caddy.d
#   ./install-site.sh --subsystem live-transcoder --prefix ... --check
#   ./install-site.sh --subsystem live-transcoder --prefix ... --uninstall
#   ./install-site.sh ... --manage-allow "10.0.0.0/8,192.168.1.0/24"   # 仅放行这些来源访问 /admin*
#   ./install-site.sh ... --access-rules-file /path/manage-allow.txt   # 每行一个 IP/CIDR
#   ./install-site.sh --subsystem live-recorder --prefix ... --port 18300 --https-port 18343
#   ./install-site.sh --subsystem live-recorder --prefix ... --cert <pem> --key <pem>
#   ./install-site.sh --subsystem live-recorder --prefix ... --host <域名> --san <额外SAN>
#   ./install-site.sh --subsystem live-recorder --prefix ... --public-host <对外域名> [--allowed-hosts a,b] [--trusted-proxies 127.0.0.1] [--php <php>]
#   （recorder 会把 public_host/allowed_hosts/trusted_proxies 写入 <prefix>/config/deploy.json；不提供访问参数时不注入访问控制）
#
# 退出码：0 成功/满足；1 失败或不满足；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
PORT=""
CADDY_DIR=""
CHECK=0
UNINSTALL=0
PORT_SET=0
MANAGE_ALLOW=""
ACCESS_RULES_FILE=""
HTTPS_PORT=""
HTTPS_PORT_SET=0
CERT=""
KEY=""
CERT_SET=0
KEY_SET=0
HOST=""
HOST_SET=0
SAN_EXTRA=""
PUBLIC_HOST=""
ALLOWED_HOSTS=""
TRUSTED_PROXIES=""
TRUSTED_PROXIES_SET=0
PHP_BIN="${TVA_PHP:-}"

usage() { awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --port) PORT="${2:-}"; PORT_SET=1; shift 2 ;;
    --https-port) HTTPS_PORT="${2:-}"; HTTPS_PORT_SET=1; shift 2 ;;
    --cert) CERT="${2:-}"; CERT_SET=1; shift 2 ;;
    --key) KEY="${2:-}"; KEY_SET=1; shift 2 ;;
    --host) HOST="${2:-}"; HOST_SET=1; shift 2 ;;
    --san) SAN_EXTRA="${2:-}"; shift 2 ;;
    --public-host) PUBLIC_HOST="${2:-}"; shift 2 ;;
    --allowed-hosts) ALLOWED_HOSTS="${2:-}"; shift 2 ;;
    --trusted-proxies) TRUSTED_PROXIES="${2:-}"; shift 2 ;;
    --php) PHP_BIN="${2:-}"; shift 2 ;;
    --caddy-dir) CADDY_DIR="${2:-}"; shift 2 ;;
    --manage-allow) MANAGE_ALLOW="${2:-}"; shift 2 ;;
    --access-rules-file) ACCESS_RULES_FILE="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    --uninstall) UNINSTALL=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }

# 部署配置：命令行 > 环境变量（TVA_RECORDER_*）。
[ -z "$PUBLIC_HOST" ] && PUBLIC_HOST="${TVA_RECORDER_PUBLIC_HOST:-}"
[ -z "$ALLOWED_HOSTS" ] && ALLOWED_HOSTS="${TVA_RECORDER_ALLOWED_HOSTS:-}"
[ -z "$TRUSTED_PROXIES" ] && TRUSTED_PROXIES="${TVA_RECORDER_TRUSTED_PROXIES:-}"
[ -n "$TRUSTED_PROXIES" ] && TRUSTED_PROXIES_SET=1

# PHP（写 recorder config/deploy.json、校验部署配置用）
if [ -z "$PHP_BIN" ]; then
  if [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
    PHP_BIN="$FRAMPP_HOME/bin/php"
  elif [ -x /opt/frampp/bin/php ]; then
    PHP_BIN="/opt/frampp/bin/php"
  else
    PHP_BIN="$(command -v php 2>/dev/null || true)"
  fi
fi

# 端口段与 check-env 契约一致
if [ -z "$PORT" ]; then
  case "$SUBSYSTEM" in
    live-transcoder) PORT=18100 ;;
    live-distributor) PORT=18200 ;;
    live-recorder|recorder) PORT=18300 ;;
    vod) PORT=18400 ;;
    *) PORT=18100 ;;
  esac
fi
case "$PORT" in
  ''|*[!0-9]*) echo "ERROR: --port 必须是数字" >&2; exit 2 ;;
esac
[ "$PORT" -ge 1 ] && [ "$PORT" -le 65535 ] || { echo "ERROR: --port 越界" >&2; exit 2; }

# live-recorder 双端口：HTTP 18300 + HTTPS 18343（同一站点）；其它子系统维持单 HTTP 行为。
IS_RECORDER=0
HEALTH_PATH="/api/v1/health"
case "$SUBSYSTEM" in
  live-recorder|recorder) IS_RECORDER=1; HEALTH_PATH="/health" ;;
esac
DEPLOY_JSON="$PREFIX/config/deploy.json"
if [ "$IS_RECORDER" -eq 1 ]; then
  [ -n "$HTTPS_PORT" ] || HTTPS_PORT=18343
  case "$HTTPS_PORT" in
    ''|*[!0-9]*) echo "ERROR: --https-port 必须是数字" >&2; exit 2 ;;
  esac
  [ "$HTTPS_PORT" -ge 1 ] && [ "$HTTPS_PORT" -le 65535 ] || { echo "ERROR: --https-port 越界" >&2; exit 2; }
  [ "$HTTPS_PORT" -ne "$PORT" ] || { echo "ERROR: HTTP 与 HTTPS 端口不能相同" >&2; exit 2; }
  if [ "$CERT_SET" -ne "$KEY_SET" ]; then
    echo "ERROR: 必须同时提供 --cert 与 --key" >&2; exit 2
  fi
  if [ "$CERT_SET" -eq 1 ] && { [ -z "$CERT" ] || [ -z "$KEY" ]; }; then
    echo "ERROR: --cert/--key 路径不能为空" >&2; exit 2
  fi
  [ -n "$CERT" ] || CERT="$PREFIX/var/state/tls/internal-cert.pem"
  [ -n "$KEY" ] || KEY="$PREFIX/var/state/tls/internal-key.pem"
  if [ -z "$HOST" ]; then
    if [ -n "$PUBLIC_HOST" ]; then HOST="$PUBLIC_HOST"; else HOST="$(hostname -f 2>/dev/null || hostname 2>/dev/null || echo localhost)"; fi
  fi
  if [ -z "$PUBLIC_HOST" ] && [ "$HOST_SET" -eq 1 ]; then PUBLIC_HOST="$HOST"; fi
  # 同机 Caddy/FrankenPHP 通过 127.0.0.1 反代到 PHP；已有 deploy.json 且未显式指定时保留原值。
  if [ "$TRUSTED_PROXIES_SET" -eq 0 ] && [ ! -f "$DEPLOY_JSON" ]; then
    TRUSTED_PROXIES="127.0.0.1"
  fi
  if [ -n "$PUBLIC_HOST" ] && ! printf '%s' "$PUBLIC_HOST" | grep -Eq '^[A-Za-z0-9._:-]+$'; then
    echo "ERROR: 无效的 --public-host: $PUBLIC_HOST" >&2; exit 2
  fi
  if [ -n "$ALLOWED_HOSTS" ]; then
    for h in $(printf '%s' "$ALLOWED_HOSTS" | tr ',' ' '); do
      if ! printf '%s' "$h" | grep -Eq '^[A-Za-z0-9._:-]+$'; then
        echo "ERROR: 无效的 --allowed-hosts 项: $h" >&2; exit 2
      fi
    done
  fi
  if [ -n "$TRUSTED_PROXIES" ]; then
    for p in $(printf '%s' "$TRUSTED_PROXIES" | tr ',' ' '); do
      if ! printf '%s' "$p" | grep -Eq '^[0-9a-fA-F:.]+(/[0-9]{1,3})?$'; then
        echo "ERROR: 无效的 --trusted-proxies 项: $p" >&2; exit 2
      fi
    done
  fi
else
  if [ "$HTTPS_PORT_SET" -eq 1 ] || [ "$CERT_SET" -eq 1 ] || [ "$KEY_SET" -eq 1 ] \
     || [ -n "$PUBLIC_HOST" ] || [ -n "$ALLOWED_HOSTS" ] || [ -n "$TRUSTED_PROXIES" ]; then
    echo "ERROR: --https-port/--cert/--key/--public-host/--allowed-hosts/--trusted-proxies 目前仅支持 live-recorder 子系统" >&2; exit 2
  fi
fi

if [ -z "$CADDY_DIR" ]; then
  if [ -n "${FRAMPP_HOME:-}" ]; then
    CADDY_DIR="$FRAMPP_HOME/etc/caddy.d"
  else
    CADDY_DIR="/opt/frampp/etc/caddy.d"
  fi
fi

# 管理面访问控制（可选）：--manage-allow "10.0.0.0/8,192.168.0.0/16"
# 或 --access-rules-file <文件>（每行一个 IP/CIDR）。不提供时行为与旧版一致（不注入）。
if [ -n "$ACCESS_RULES_FILE" ]; then
  if [ ! -f "$ACCESS_RULES_FILE" ]; then
    echo "ERROR: 访问规则文件不存在: $ACCESS_RULES_FILE" >&2
    exit 2
  fi
  MANAGE_ALLOW="$(tr '\n' ',' < "$ACCESS_RULES_FILE" | tr -d ' ')"
fi
ADMIN_BLOCK=""
if [ -n "$MANAGE_ALLOW" ]; then
  MANAGE_ALLOW="$(printf '%s' "$MANAGE_ALLOW" | tr ',' ' ' | tr -s ' ' | sed 's/^ //; s/ $//')"
  for cidr in $MANAGE_ALLOW; do
    if ! printf '%s' "$cidr" | grep -Eq '^[0-9a-fA-F:.]+(/[0-9]{1,3})?$'; then
      echo "ERROR: 无效的 CIDR/IP: $cidr" >&2
      exit 2
    fi
  done
  ADMIN_BLOCK="$(printf '\n\t\t# 管理面访问控制（install-site.sh --manage-allow 生成，勿手改）\n\t\t@adminPath path /admin*\n\t\t@adminDenied {\n\t\t\tpath /admin*\n\t\t\tnot remote_ip %s\n\t\t}\n\t\trespond @adminDenied 403\n' "$MANAGE_ALLOW")"
fi
# HTTPS 站点块需要独立的命名 matcher（Caddy 同进程内命名实例避免重名）。
ADMIN_BLOCK_TLS=""
if [ -n "$ADMIN_BLOCK" ]; then
  ADMIN_BLOCK_TLS="$(printf '%s' "$ADMIN_BLOCK" | sed 's/@adminPath/@adminPathTls/g; s/@adminDenied/@adminDeniedTls/g')"
fi

if [ -n "$ADMIN_BLOCK" ]; then
  ACCESS_NOTE="已启用（--manage-allow/--access-rules-file；非白名单访问 /admin* 返回 403）"
else
  ACCESS_NOTE="未启用（默认不注入；可用 --manage-allow 启用）"
fi

FILE="$CADDY_DIR/$SUBSYSTEM.caddy"

if [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ] && [ "$UNINSTALL" -eq 0 ]; then
  echo "ERROR: 需要 root 执行" >&2
  exit 1
fi

# recorder 缺省证书生成：未显式 --cert/--key 时在 var/state/tls 生成自签 SAN 证书。
ensure_cert() {
  if [ -f "$CERT" ] && [ -f "$KEY" ]; then
    echo "  [OK]   证书/私钥已存在：$CERT"
    return 0
  fi
  if [ "$CERT_SET" -eq 1 ]; then
    echo "ERROR: 指定的证书或私钥不存在: $CERT / $KEY" >&2
    return 1
  fi
  if [ -e "$CERT" ] || [ -e "$KEY" ]; then
    echo "ERROR: 默认证书/私钥不完整（$CERT / $KEY），请删除后重试或显式指定 --cert/--key" >&2
    return 1
  fi
  command -v openssl >/dev/null 2>&1 || {
    echo "ERROR: openssl 不存在，无法生成自签证书；请用 --cert/--key 指定" >&2
    return 1
  }
  local certdir keydir san own
  certdir="$(dirname "$CERT")"
  keydir="$(dirname "$KEY")"
  mkdir -p "$certdir" "$keydir" || return 1
  chmod 700 "$certdir" "$keydir" 2>/dev/null || true
  san="DNS:$HOST,DNS:localhost,IP:127.0.0.1"
  [ -n "$SAN_EXTRA" ] && san="$san,$SAN_EXTRA"
  ( umask 077; openssl req -x509 -newkey rsa:2048 -nodes -days 365 \
      -keyout "$KEY" -out "$CERT" -subj "/CN=$HOST" \
      -addext "subjectAltName=$san" >/dev/null 2>&1 ) \
    || { echo "ERROR: 自签证书生成失败" >&2; return 1; }
  chmod 644 "$CERT"
  chmod 600 "$KEY"
  if [ -d "$PREFIX/var/state" ]; then
    own="$(stat -c '%u:%g' "$PREFIX/var/state" 2>/dev/null || true)"
    [ -n "$own" ] && chown "$own" "$CERT" "$KEY" 2>/dev/null || true
  fi
  echo "  [CERT] 已生成自签证书：$CERT / $KEY（SAN: $san）"
  return 0
}

# recorder 部署配置：写入/合并 config/deploy.json（app 的 config/recorder.php 读取；env 变量仍优先）。
write_deploy_config() {
  [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] || {
    echo "ERROR: 写 $DEPLOY_JSON 需要 PHP（用 --php 指定，或安装 /opt/frampp/bin/php）" >&2
    return 1
  }
  mkdir -p "$PREFIX/config" || return 1
  TVA_DEPLOY_FILE="$DEPLOY_JSON" \
  TVA_DEPLOY_PUBLIC_HOST="$PUBLIC_HOST" \
  TVA_DEPLOY_ALLOWED_HOSTS="$ALLOWED_HOSTS" \
  TVA_DEPLOY_TRUSTED_PROXIES="$TRUSTED_PROXIES" \
  "$PHP_BIN" -r '
    $file = (string)getenv("TVA_DEPLOY_FILE");
    $old = [];
    if (is_file($file)) {
      $decoded = json_decode((string)@file_get_contents($file), true);
      if (is_array($decoded)) { $old = $decoded; }
    }
    $split = static fn (string $s): array => array_values(array_filter(
      array_map("trim", explode(",", $s)),
      static fn ($v): bool => $v !== ""
    ));
    $pub = trim((string)getenv("TVA_DEPLOY_PUBLIC_HOST"));
    if ($pub === "") { $pub = trim((string)($old["public_host"] ?? "")); }
    $allowed = $split((string)getenv("TVA_DEPLOY_ALLOWED_HOSTS"));
    if ($allowed === []) { $allowed = array_values(array_map("strval", (array)($old["allowed_hosts"] ?? []))); }
    $proxies = $split((string)getenv("TVA_DEPLOY_TRUSTED_PROXIES"));
    if ($proxies === []) { $proxies = array_values(array_map("strval", (array)($old["trusted_proxies"] ?? []))); }
    if ($proxies === []) { $proxies = ["127.0.0.1"]; }
    $out = [
      "public_host" => $pub,
      "allowed_hosts" => array_values($allowed),
      "trusted_proxies" => array_values($proxies),
    ];
    $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($file, $json . "\n") === false) {
      fwrite(STDERR, "写入 $file 失败\n");
      exit(1);
    }
    @chmod($file, 0600);
  ' || return 1
  if [ -d "$PREFIX/config" ]; then
    own="$(stat -c '%u:%g' "$PREFIX/config" 2>/dev/null || true)"
    [ -n "$own" ] && chown "$own" "$DEPLOY_JSON" 2>/dev/null || true
  fi
}

# 读取 deploy.json 到 key=value（供 --check 校验）。
read_deploy_config() {
  [ -f "$DEPLOY_JSON" ] && [ -n "$PHP_BIN" ] && [ -x "$PHP_BIN" ] || return 1
  TVA_DEPLOY_FILE="$DEPLOY_JSON" "$PHP_BIN" -r '
    $d = json_decode((string)@file_get_contents((string)getenv("TVA_DEPLOY_FILE")), true);
    if (!is_array($d)) { exit(2); }
    echo "public_host=" . trim((string)($d["public_host"] ?? "")) . "\n";
    echo "allowed_hosts=" . implode(",", array_values(array_map("strval", (array)($d["allowed_hosts"] ?? [])))) . "\n";
    echo "trusted_proxies=" . implode(",", array_values(array_map("strval", (array)($d["trusted_proxies"] ?? [])))) . "\n";
  ' 2>/dev/null
}

render() {
  cat <<EOF
# streaming2026 $SUBSYSTEM 站点（由 install-site.sh 生成，勿手改结构）
# 路由顺序：真实 .php → PHP；真实静态文件 → file_server；其余 → /index.php
# 管理面访问控制（IP/CIDR）：$ACCESS_NOTE
http://:$PORT {
	header -Server -X-Powered-By
	root * $PREFIX/public
	encode zstd gzip

	route {$ADMIN_BLOCK
		# 1) public/ 下真实存在的 .php 文件
		@phpFiles {
			path *.php
			file {
				try_files {path}
			}
		}
		php @phpFiles

		# 2) 已存在的静态文件；目录交给前端控制器
		@staticFiles {
			file {
				try_files {path}
			}
			not path */
		}
		file_server @staticFiles

		# 3) 兜底：前端控制器
		rewrite * /index.php
		php
	}

	log {
		output file $PREFIX/var/log/caddy-access.log
	}
}
EOF
  if [ "$IS_RECORDER" -eq 1 ]; then
    cat <<EOF

https://:$HTTPS_PORT {
	tls $CERT $KEY
	header -Server -X-Powered-By
	root * $PREFIX/public
	encode zstd gzip

	route {$ADMIN_BLOCK_TLS
		# 1) public/ 下真实存在的 .php 文件
		@phpFilesTls {
			path *.php
			file {
				try_files {path}
			}
		}
		php @phpFilesTls

		# 2) 已存在的静态文件；目录交给前端控制器
		@staticFilesTls {
			file {
				try_files {path}
			}
			not path */
		}
		file_server @staticFilesTls

		# 3) 兜底：前端控制器
		rewrite * /index.php
		php
	}

	log {
		output file $PREFIX/var/log/caddy-access-https.log
	}
}
EOF
  fi
}

if [ "$CHECK" -eq 1 ] && [ "$PORT_SET" -eq 0 ] && [ -f "$FILE" ]; then
  # --check 未显式给端口时，以已安装片段里的端口为准
  installed_port="$(sed -n 's/^http:\/\/:\([0-9][0-9]*\) {$/\1/p' "$FILE" | head -1)"
  if [ -n "$installed_port" ]; then
    PORT="$installed_port"
  fi
fi
if [ "$IS_RECORDER" -eq 1 ] && [ "$CHECK" -eq 1 ] && [ -f "$FILE" ]; then
  if [ "$HTTPS_PORT_SET" -eq 0 ]; then
    installed_https="$(sed -n 's/^https:\/\/:\([0-9][0-9]*\) {$/\1/p' "$FILE" | head -1)"
    [ -n "$installed_https" ] && HTTPS_PORT="$installed_https"
  fi
  if [ "$CERT_SET" -eq 0 ]; then
    installed_cert="$(awk '/^[[:space:]]*tls[[:space:]]/ {print $2; exit}' "$FILE" 2>/dev/null)"
    [ -n "$installed_cert" ] && CERT="$installed_cert"
  fi
  if [ "$KEY_SET" -eq 0 ]; then
    installed_key="$(awk '/^[[:space:]]*tls[[:space:]]/ {print $3; exit}' "$FILE" 2>/dev/null)"
    [ -n "$installed_key" ] && KEY="$installed_key"
  fi
fi

want="$(render)"

if [ "$UNINSTALL" -eq 1 ]; then
  if [ -f "$FILE" ]; then
    rm -f "$FILE" && echo "已移除 $FILE"
  else
    echo "站点片段不存在：$FILE（幂等，无需处理）"
  fi
  echo "重载站点后生效：\$FRAMPP_HOME/bin/frampp restart frankenphp（Caddy 热重载可能因既有 access_filter 实例名重复失败）"
  exit 0
fi

if [ "$CHECK" -eq 1 ]; then
  FAIL=0
  if [ ! -d "$CADDY_DIR" ]; then
    echo "  [FAIL] caddy 目录不存在: $CADDY_DIR"
    FAIL=1
  else
    echo "  [OK]   caddy 目录: $CADDY_DIR"
  fi
  if [ ! -f "$FILE" ]; then
    echo "  [FAIL] 站点片段不存在: $FILE"
    FAIL=1
  elif [ "$(cat "$FILE")" = "$want" ]; then
    echo "  [OK]   站点片段内容与期望一致"
  else
    echo "  [FAIL] 站点片段内容不一致（请重新执行安装）"
    FAIL=1
  fi
  if grep -q "root \* $PREFIX/public" "$FILE" 2>/dev/null; then
    echo "  [OK]   root 指向 $PREFIX/public"
  else
    echo "  [FAIL] root 未指向安装目录 public/"
    FAIL=1
  fi
  if [ -d "$PREFIX/public" ]; then
    echo "  [OK]   public/ 存在"
  else
    echo "  [FAIL] $PREFIX/public 不存在"
    FAIL=1
  fi
  if [ "$IS_RECORDER" -eq 1 ]; then
    if grep -q "^https://:$HTTPS_PORT {" "$FILE" 2>/dev/null; then
      echo "  [OK]   HTTPS 端口 $HTTPS_PORT 已配置"
    else
      echo "  [FAIL] HTTPS 端口 $HTTPS_PORT 未配置"
      FAIL=1
    fi
    if [ -f "$CERT" ] && [ -f "$KEY" ]; then
      echo "  [OK]   证书/私钥存在"
    else
      echo "  [FAIL] 证书/私钥不存在: $CERT / $KEY"
      FAIL=1
    fi
    if [ -f "$DEPLOY_JSON" ]; then
      dep_vals="$(read_deploy_config || true)"
      if [ -z "$dep_vals" ]; then
        echo "  [FAIL] 部署配置无法解析: $DEPLOY_JSON"
        FAIL=1
      else
        dep_pub="$(printf '%s\n' "$dep_vals" | sed -n 's/^public_host=//p')"
        dep_allowed="$(printf '%s\n' "$dep_vals" | sed -n 's/^allowed_hosts=//p')"
        dep_proxy="$(printf '%s\n' "$dep_vals" | sed -n 's/^trusted_proxies=//p')"
        echo "  [OK]   deploy.json 存在（public_host=${dep_pub:-空}，trusted_proxies=${dep_proxy:-空}）"
        if [ -z "$dep_proxy" ]; then
          echo "  [FAIL] deploy.json trusted_proxies 为空（Caddy/FrankenPHP 反代下管理面会 308 循环）"
          FAIL=1
        fi
        if [ -z "$dep_pub" ] && [ -z "$dep_allowed" ]; then
          echo "  [WARN] deploy.json public_host/allowed_hosts 为空（HTTP→HTTPS 将回退 localhost）"
        fi
        if [ -n "$PUBLIC_HOST" ] && [ "$dep_pub" != "$PUBLIC_HOST" ]; then
          echo "  [FAIL] deploy.json public_host=$dep_pub 与期望 $PUBLIC_HOST 不一致"
          FAIL=1
        fi
        if [ -n "$TRUSTED_PROXIES" ]; then
          want_p="$(printf '%s' "$TRUSTED_PROXIES" | tr -d ' ')"
          have_p="$(printf '%s' "$dep_proxy" | tr -d ' ')"
          if [ "$want_p" != "$have_p" ]; then
            echo "  [FAIL] deploy.json trusted_proxies=$dep_proxy 与期望 $TRUSTED_PROXIES 不一致"
            FAIL=1
          fi
        fi
      fi
    else
      echo "  [FAIL] 部署配置不存在: $DEPLOY_JSON（请重新执行 install-site.sh 或安装）"
      FAIL=1
    fi
  fi
  [ "$FAIL" -eq 0 ] && { echo "结论：站点安装满足"; exit 0; } || { echo "结论：不满足"; exit 1; }
fi

if [ "$IS_RECORDER" -eq 1 ]; then
  ensure_cert || exit 1
  write_deploy_config || exit 1
fi

mkdir -p "$CADDY_DIR" || { echo "ERROR: 无法创建 $CADDY_DIR" >&2; exit 1; }
if [ -f "$FILE" ] && [ "$(cat "$FILE")" != "$want" ]; then
  bak="$FILE.bak.$(date +%Y%m%d%H%M%S)"
  cp -a "$FILE" "$bak" && echo "  [BAK]  $bak"
fi
if [ -n "$MANAGE_ALLOW" ]; then
  rule_dir="$PREFIX/var/state/caddy"
  mkdir -p "$rule_dir" || { echo "ERROR: 无法创建规则目录 $rule_dir" >&2; exit 1; }
  rule_id="$(printf '%s' "$MANAGE_ALLOW" | sha256sum | cut -c1-12)"
  rule_file="$rule_dir/manage-$rule_id.rules"
  {
    echo "# 管理面放行来源（install-site.sh 生成，勿手改）"
    for c in $MANAGE_ALLOW; do echo "$c allow"; done
  } > "$rule_file"
  chmod 0600 "$rule_file"
  echo "  [WRITE] $rule_file"
fi

printf '%s' "$want" > "$FILE" || { echo "ERROR: 写入 $FILE 失败" >&2; exit 1; }
chmod 0644 "$FILE"
if [ "$IS_RECORDER" -eq 1 ]; then
  echo "  [WRITE] $FILE（HTTP $PORT / HTTPS $HTTPS_PORT）"
else
  echo "  [WRITE] $FILE（端口 $PORT）"
fi
echo "  [OK]   站点片段已生成"
echo
echo "让站点生效（完整重启 FrankenPHP；Caddy 热重载可能因既有 access_filter 实例名重复失败）："
echo "  \$FRAMPP_HOME/bin/frampp restart frankenphp"
echo "然后：curl -s -o /dev/null -w '%{http_code}\\n' http://127.0.0.1:$PORT$HEALTH_PATH"
