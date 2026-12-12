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
#   （不提供访问参数时行为与旧版一致，不注入访问控制）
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

usage() { awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --port) PORT="${2:-}"; PORT_SET=1; shift 2 ;;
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
}

if [ "$CHECK" -eq 1 ] && [ "$PORT_SET" -eq 0 ] && [ -f "$FILE" ]; then
  # --check 未显式给端口时，以已安装片段里的端口为准
  installed_port="$(sed -n 's/^http:\/\/:\([0-9][0-9]*\) {$/\1/p' "$FILE" | head -1)"
  if [ -n "$installed_port" ]; then
    PORT="$installed_port"
  fi
fi

want="$(render)"

if [ "$UNINSTALL" -eq 1 ]; then
  if [ -f "$FILE" ]; then
    rm -f "$FILE" && echo "已移除 $FILE"
  else
    echo "站点片段不存在：$FILE（幂等，无需处理）"
  fi
  echo "重载站点后生效：\$FRAMPP_HOME/bin/frampp stop frankenphp && \$FRAMPP_HOME/bin/frampp start frankenphp"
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
  [ "$FAIL" -eq 0 ] && { echo "结论：站点安装满足"; exit 0; } || { echo "结论：不满足"; exit 1; }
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
echo "  [WRITE] $FILE（端口 $PORT）"
echo "  [OK]   站点片段已生成"
echo
echo "让站点生效（重载 FrankenPHP）："
echo "  \$FRAMPP_HOME/bin/frampp stop frankenphp"
echo "  \$FRAMPP_HOME/bin/frampp start frankenphp"
echo "然后：curl -s -o /dev/null -w '%{http_code}\\n' http://127.0.0.1:$PORT/admin/license"
