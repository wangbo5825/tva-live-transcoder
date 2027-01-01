#!/bin/bash
# streaming2026 共享基础环境：子系统发布包构建（T4-08 补充）
#
# 产物：<subsystem>-<version>-linux-<arch>.tar.gz + .sha256
# 内容：bin/ src/ public/ config/ VERSION + install/（本目录安装脚本副本）+ MANIFEST
# 不打包：var/、config/publish.json、config/runtime.json、config/tvlist/.archive、tests 之外的本地产物
#
# 用法：
#   ./build-package.sh --subsystem live-transcoder --src /path/to/live-transcoder --out /tmp/dist
#   ./build-package.sh ... --arch aarch64 --no-tests
#
# 退出码：0 成功；1 失败；2 参数错误

set -uo pipefail

SUBSYSTEM=""
SRC=""
OUT="."
ARCH="$(uname -m)"
WITH_TESTS=1
EDITION="community"

usage() { sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//'; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --src) SRC="${2:-}"; shift 2 ;;
    --out) OUT="${2:-}"; shift 2 ;;
    --arch) ARCH="${2:-}"; shift 2 ;;
    --no-tests) WITH_TESTS=0; shift ;;
    --edition) EDITION="${2:-}"; shift 2 ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$SRC" ] || { echo "缺少 --src" >&2; exit 2; }
[ -d "$SRC" ] || { echo "源码目录不存在: $SRC" >&2; exit 2; }
SRC="$(cd "$SRC" && pwd)"

PLUGIN_DIR="$SRC/plugins/premium"
case "$EDITION" in
  community)
    if [ -n "${TVA_LICENSE_SECRET:-}" ]; then
      echo "error: community build must not receive the license secret" >&2
      exit 1
    fi
    ;;
  enterprise)
    if [ ! -d "$PLUGIN_DIR" ]; then
      echo "error: enterprise build requires plugins/premium: $PLUGIN_DIR" >&2
      exit 1
    fi
    if [ -z "${TVA_LICENSE_SECRET:-}" ]; then
      echo "error: enterprise build requires the license secret (64 hex)" >&2
      exit 1
    fi
    ;;
esac
[ -f "$SRC/VERSION" ] || { echo "缺少 VERSION 文件: $SRC/VERSION" >&2; exit 1; }
VERSION="$(tr -d ' \r\n' < "$SRC/VERSION")"
[ -n "$VERSION" ] || { echo "VERSION 为空" >&2; exit 1; }
# 子系统默认端口与健康路径（写入 MANIFEST，供安装/升级/验证/文档统一读取）
case "$SUBSYSTEM" in
  live-transcoder) PORT=18100; HTTPS_PORT=18443; HEALTH_PATH="/api/v1/health" ;;
  live-distributor) PORT=18200; HTTPS_PORT=""; HEALTH_PATH="/api/v1/health" ;;
  live-recorder|recorder) PORT=18300; HTTPS_PORT=18343; HEALTH_PATH="/health" ;;
  vod) PORT=18400; HTTPS_PORT=""; HEALTH_PATH="/api/v1/health" ;;
  *) echo "error: 未知子系统 $SUBSYSTEM（无法确定 MANIFEST 端口）" >&2; exit 2 ;;
esac
# 授权功能自 0.3.0 起：INSTALL 授权节与密钥注入仅在该版本及以上启用
LICENSE_SECTION=""
if [ "$EDITION" = "enterprise" ] && [ "$(printf '%s\n%s\n' "0.3.0" "$VERSION" | sort -V | head -1)" = "0.3.0" ]; then
  LICENSE_SECTION=1
fi
mkdir -p "$OUT" || exit 1
OUT="$(cd "$OUT" && pwd)"

if [ "$EDITION" = "standard" ]; then
  NAME="${SUBSYSTEM}-${VERSION}-linux-${ARCH}"
else
  NAME="${SUBSYSTEM}-${VERSION}-linux-${ARCH}-${EDITION}"
fi
STAGE="$(mktemp -d /tmp/tva-pkg-XXXXXX)"
trap 'rm -rf "$STAGE"' EXIT
PKG="$STAGE/$NAME"
mkdir -p "$PKG"

echo "== 打包 $SUBSYSTEM $VERSION ($ARCH) =="
for d in bin src public config; do
  if [ -d "$SRC/$d" ]; then
    cp -a "$SRC/$d" "$PKG/$d" || { echo "复制 $d 失败" >&2; exit 1; }
    echo "  + $d/"
  fi
done
# 管理台模板：存在则打包，不存在不报错（recorder templates/admin 预留）
if [ -d "$SRC/templates/admin" ]; then
  mkdir -p "$PKG/templates"
  cp -a "$SRC/templates/admin" "$PKG/templates/admin" || { echo "复制 templates/admin 失败" >&2; exit 1; }
  echo "  + templates/admin/"
fi
[ -d "$SRC/public/admin" ] && echo "  + public/admin/（随 public/）"
cp -a "$SRC/VERSION" "$PKG/VERSION"
# 可执行入口必须可执行（start/stop/status/tvarec/recorderd 等）
if [ -d "$PKG/bin" ]; then
  find "$PKG/bin" -type d -exec chmod 0755 {} + 2>/dev/null || true
  find "$PKG/bin" -type f -exec chmod 0755 {} + 2>/dev/null || true
fi
# 许可文件随包分发（Apache 2.0 §4(a) 要求随分发提供许可证副本；NOTICE 按 §4(d) 一并提供）。
# 仓库根与本子系统目录都可能有，优先仓库根。
for f in LICENSE NOTICE; do
  for base in "$SRC/.." "$SRC"; do
    if [ -f "$base/$f" ]; then
      cp -a "$base/$f" "$PKG/$f" && echo "  + $f"
      break
    fi
  done
done
if [ "$EDITION" = "enterprise" ]; then
  mkdir -p "$PKG/plugins"
  cp -a "$PLUGIN_DIR" "$PKG/plugins/premium" || { echo "copy plugins failed" >&2; exit 1; }
  echo "  + plugins/premium/"
fi
# 固化发行形态（运行时不依赖环境变量）
mkdir -p "$PKG/config"
STAMP_EDITION="$EDITION"
if [ "$EDITION" = "standard" ]; then STAMP_EDITION=community; fi
sed "s/__EDITION__/$STAMP_EDITION/" "$(cd "$(dirname "$0")" && pwd)/edition.php.tmpl" > "$PKG/config/edition.php"

# 运行态/本地数据不透传播（即使源目录里误放了也不入包）
rm -rf "$PKG/var" "$PKG/.git" "$PKG/config/secrets.json" \
       "$PKG/config/publish.json" "$PKG/config/runtime.json" "$PKG/config/deploy.json" \
       "$PKG/config/tvlist/.archive" "$PKG/config/tvlist"/.staging-* 2>/dev/null
# 数据库/令牌/pepper/初始密码/证书私钥不入包（按文件名统一剔除并打印）
find "$PKG" -type f \( \
    -name '*.sqlite' -o -name '*.sqlite-wal' -o -name '*.sqlite-shm' \
    -o -name 'api-token.txt' -o -name 'api_token.txt' -o -name 'admin-init.txt' \
    -o -name '*pepper*' -o -name '*initial*pass*' -o -name '*initial-password*' \
    -o -name '*.pem' -o -name '*.key' -o -name '*.p12' -o -name '*.pfx' \
  \) -print -delete 2>/dev/null || true
if [ "$WITH_TESTS" -eq 0 ]; then rm -rf "$PKG/tests"; fi

# 安装脚本随包（安装时不需要再找 shared/）
HERE="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "$PKG/install"
for f in check-env.sh install-runtime.sh init-dirs.sh install-service.sh install-site.sh install.sh uninstall-service.sh verify.sh uninstall.sh upgrade.sh recorder-apply-proxies.php; do
  [ -f "$HERE/$f" ] && cp -a "$HERE/$f" "$PKG/install/$f" && chmod +x "$PKG/install/$f"
done
cp -a "$HERE/../README.md" "$PKG/install/README.md" 2>/dev/null || true

# 授权相关：发布包内不得含签发工具或任何密钥素材（只允许程序内置的混淆常量）
if find "$PKG" \( -path '*/maintain/*' -o -name 'license.pub' -o -name '*.pem' -o -name '*.key' \) | grep -q .; then
  echo "错误：发布包内出现 maintain/ 或密钥文件：" >&2
  find "$PKG" \( -path '*/maintain/*' -o -name 'license.pub' -o -name '*.pem' -o -name '*.key' \) >&2
  exit 1
fi

# 授权密钥注入（仅 0.3.0+）：仓库只放占位，发布包内由 TVA_LICENSE_SECRET 现场生成
LICENSE_SECRET_FILE="$PKG/plugins/premium/src/License/LicenseSecret.php"
if [ -n "$LICENSE_SECTION" ]; then
  secret="${TVA_LICENSE_SECRET:-}"
  if [ -z "$secret" ]; then
    echo "错误：构建 $VERSION 需要设置 TVA_LICENSE_SECRET（64 位十六进制），否则发布包无授权密钥。" >&2
    echo "      请在打包环境临时 export TVA_LICENSE_SECRET=<hex> 后重试；该值不得写入仓库或文档。" >&2
    exit 1
  fi
  if [ "${#secret}" -ne 64 ] || ! printf '%s' "$secret" | grep -Eq '^[0-9a-fA-F]{64}$'; then
    echo "错误：TVA_LICENSE_SECRET 必须是 64 位十六进制（32 字节）" >&2
    exit 1
  fi
  mkdir -p "$(dirname "$LICENSE_SECRET_FILE")"
  cat > "$LICENSE_SECRET_FILE" <<PHPSECRET
<?php

declare(strict_types=1);

namespace Streaming\\Premium\\License;

/** 发布包内置授权密钥（构建时由 TVA_LICENSE_SECRET 注入，勿提交仓库）。 */
final class LicenseSecret
{
    public const HEX = '${secret}';
}
PHPSECRET
fi

# 清单
FILE_COUNT="$(find "$PKG" -type f | wc -l)"
cat > "$PKG/MANIFEST" <<EOF
subsystem: $SUBSYSTEM
version: $VERSION
arch: $ARCH
built_at: $(date -Is)
builder: shared/install/build-package.sh
edition: $EDITION
port: $PORT
https_port: $HTTPS_PORT
health_path: $HEALTH_PATH
files: $FILE_COUNT
EOF

# 安装手册（随包）
cat > "$PKG/INSTALL.md" <<EOF
# $SUBSYSTEM $VERSION 安装手册

## 1. 环境要求
- Linux x86_64/aarch64；root 执行
- **FRAMPP 运行时**（PHP 8.5+ / FrankenPHP），默认 \`/opt/frampp\`；没有时先安装：
  \`./install/install-runtime.sh --prefix /opt/frampp --package <frampp-*.run> --sha256 <校验值>\`
- ffmpeg / ffprobe；数据盘可用空间 ≥ 2GB；端口 18100（默认，可用 \`--port\` 改）
- 安装包内**不含**运行时。PHP 用 frampp 的 \`/opt/frampp/bin/php\`；启停脚本与站点都按这个路径启动，不依赖 PATH。

## 2. 解包与安装
\`\`\`bash
tar -xzf $NAME.tar.gz
cd $NAME
INSTALL_DIR=/opt/streaming2026/$SUBSYSTEM

# 推荐：一条命令完成（环境检查 → 目录与代码 → 运行时 → 站点 → 冒烟）；默认不装系统服务，装完用 bin/start.sh 启动
sudo ./install/install.sh --subsystem $SUBSYSTEM --port 18100 \\
  --runtime-package /path/frampp-*.run --runtime-sha256 <hex>
# 已装 FRAMPP 可加 --skip-runtime；只配服务不改站点加 --no-site；
# 预演加 --dry-run（只打印命令，不执行检查、不写入文件，也不代表安装成功）；只读检查加 --check（允许非 root）。
# 非 root 前缀安装：--run-as <用户> --no-site（站点交管理员）。

# 默认**不安装 systemd 服务**（--supervisor none）。安装结束后自己启动：
sudo "\$INSTALL_DIR/bin/start.sh"        # 启动（bin/status.sh 看状态，bin/stop.sh 停止）
# 想开机自启/失败自动重启，再显式装系统服务（可选最后一步）：
sudo ./install/install-service.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --supervisor systemd
# 或安装时直接：sudo ./install/install.sh --supervisor systemd ...

手动分步（排障/自定义时使用）：
./install/check-env.sh --subsystem $SUBSYSTEM              # 环境检查（只读；PHP 自动找 /opt/frampp/bin/php）
mkdir -p "\$INSTALL_DIR" && cp -a . "\$INSTALL_DIR"/        # 代码就位
./install/init-dirs.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --data-dir "\$INSTALL_DIR"
./install/install-runtime.sh --check --prefix /opt/frampp  # 校验 frampp 运行时
./install/install-site.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port 18100
# 可选：限制管理面来源（/admin* 仅允许这些 IP/CIDR，其余 403；/health 与媒体路径不受影响）
# ./install/install-site.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port 18100 \\
#   --manage-allow "10.0.0.0/8,192.168.1.0/24"
# 或把来源写到文件（每行一个 IP/CIDR）后传 --access-rules-file <文件>
# 重载站点，让 18100 生效（必须；Caddy 热重载可能因既有 access_filter 实例名重复失败）
/opt/frampp/bin/frampp restart frankenphp
"\$INSTALL_DIR/bin/start.sh"                               # 启动守护进程（默认无 systemd）
./install/verify.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port 18100 --strict-health
\`\`\`
- 默认不装系统服务；\`bin/start.sh\`/\`stop.sh\`/\`status.sh\` 用 pid 文件直接启停，非 root 也可用（要求 prefix 与 \`var/\` 对运行用户可写）。
- PHP 不在 \`/opt/frampp/bin/php\` 时，给 \`check-env/install-service/verify\` 加 \`--php <路径>\` 或设 \`TVA_PHP\`；\`install.sh\` 会把解析到的 PHP 绝对路径写入 \`var/state/php-path\` 供 \`start.sh\` 使用。
- \`verify.sh --strict-health\` 要求子系统健康接口（transcoder \`/api/v1/health\`；recorder \`/health\`）返回 200；站点没起会 FAIL，不会“冒烟通过”。默认无服务模式下装完先 \`start.sh\` 再 verify。
- 非 root 执行 \`verify.sh\` 时目录/SQLite 检查降级为 WARN 并提示用 root；验收请用 root。
- 可选的 systemd 服务（开机自启/自动拉起）：\`./install/install-service.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --supervisor systemd\`（root）；非 root 用 \`--supervisor systemd-user\`。移除：\`./install/uninstall-service.sh --subsystem $SUBSYSTEM\`（保留数据）。systemd 托管时用 \`systemctl\` 启停，不要混用 \`start.sh/stop.sh\`。

## 3. 首次配置
- API 令牌：安装脚本已生成 \`var/state/api-token.txt\`（0600）；也可用环境变量 \`TVA_API_TOKEN\`。
- 管理员账号：\`bin/tvatask user:init admin '<口令>' --force\`（口令不要写进 shell 历史，可用 \`--stdin\`）。
- 频道配置：\`config/tvlist/*.tvlist\`；改完由控制面保存，不要手改运行中的库。
- 开发/联调环境可设 \`TVA_ENV=dev\` 才会启用 \`dev-token\`，生产不要设。

### 3.1 发布入口（/live/<频道ID>/）
**默认不会自动发布**：装完/新建频道后，\`/live/<频道ID>/playlist.m3u8\` 返回 404 是预期行为
（站点片段里还没有发布映射）。在管理台「服务访问」页给频道建入口，或对推导出的入口点「发布」；
保存后控制面会写入站点映射并重载站点，几秒后生效。也可以用接口直接发布：
\`\`\`bash
curl -s -X POST -H "X-API-Token: \$(cat var/state/api-token.txt)" -H 'Content-Type: application/json' \\
  -d '{"channel":"<频道名>","kind":"HLS","mode":"frampp-subpath","access":"intranet"}' \\
  http://127.0.0.1:18100/api/v1/publish
# 验证（<频道ID> 在频道详情页可见）
curl -s -o /dev/null -w '%{http_code}\\n' http://127.0.0.1:18100/live/<频道ID>/playlist.m3u8   # 期望 200
\`\`\`
- 未发布时的 404 不是安装故障；发布后仍是 404 再按第 4 节排查站点与输出目录。
- 访问策略：\`intranet\`（默认，仅私网）/\`public\`/\`custom\`（allow/deny 列表）。

## 4. 冒烟与验收
先启动守护进程（默认无 systemd：\`bin/start.sh\`；systemd 托管时用 \`systemctl start streaming2026-live-transcoder\`），等几秒再查健康：
\`\`\`bash
bin/status.sh                      # 期望 running pid=...
bin/tvatask doctor                 # 依赖与状态库检查
curl -s -H "X-API-Token: \$(cat var/state/api-token.txt)" http://127.0.0.1:18100/api/v1/health
curl -s -H "X-API-Token: \$(cat var/state/api-token.txt)" http://127.0.0.1:18100/api/v1/metrics
curl -s -o /dev/null -w '%{http_code}\\n' -H "X-API-Token: \$(cat var/state/api-token.txt)" http://127.0.0.1:18100/api/v1/alert/check
\`\`\`
- \`/health\`：正常 200，daemon 停止或完整性异常 503。
- \`/alert/check\`：无告警 200、critical 503、warning 200（body 标记）。
- 具体接入方式见仓库 \`09-operations.md\`（spug 配置、排错）。

## 5. 升级与回滚
升级用**新包里的** \`install/upgrade.sh\` 执行（旧版安装目录内的脚本可能找不到 frampp 的 PHP）：
\`\`\`bash
./install/upgrade.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --from <新版本包目录或 tar.gz>
./install/upgrade.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --rollback <备份名>
\`\`\`
升级只替换 \`bin/src/public/shared\`，**不替换 \`install/\` 脚本**；需要新的安装脚本时，从新包重跑第 2 节步骤（幂等）。
升级前自动备份状态库/配置/旧代码；失败自动回滚。

## 6. 卸载
\`\`\`bash
./install/uninstall.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR"          # 保留数据
./install/uninstall.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --purge  # 连数据一起删
\`\`\`
EOF

if [ -n "$LICENSE_SECTION" ]; then
cat >> "$PKG/INSTALL.md" <<EOF

## 7. 授权激活
本版本需要授权码才能使用管理面与新建任务（已运行频道不受影响）。前提：第 2 节的站点已重载、\`/admin/license\` 可打开。

1. 打开 \`http://<主机>:18100/admin/license\`，页面显示本机设备码（8 字符，2 组×4，可一键复制）。
2. 把设备码报给供应商，供应商用签发工具生成 **授权码**（32 个有效字符，显示为 8 组×4，含连字符共 39 字符，便于手抄）。
3. 把授权码粘贴到激活页（大小写、连字符、空格可不计较，\`O/0\`、\`I/1/L\` 会自动归一），点「激活」。
4. 激活后授权保存在 \`var/state/license.lic\`（0600）；升级自动保留，卸载默认不删。
5. 状态查看：\`bin/tvatask doctor\` 输出授权状态；激活页同时显示客户与到期日。
6. 未授权表现：Web 除激活页/登录页/静态资源外 302 到激活页；API 返回 403 \`license.required\`；新建任务被拒；已运行频道继续出流。

> 授权码采用对称校验，用于防止未授权拷贝部署，不是密码学意义上的不可伪造；如密钥泄漏需更换密钥并重签全部在用授权。
EOF
fi

cat >> "$PKG/INSTALL.md" <<EOF

## $([ -n "$LICENSE_SECTION" ] && echo 8 || echo 7). 环境限制（本版本）
- 无 GPU 时 GPU 厂商在 UI 中置灰不可选（设备级探测，\`absent\`）。
- 无 tcpdump/tshark 时抓包功能明确报错/降级，抓包主路径需在具备工具的机器验证。
- 完整待验证项见仓库 \`02-tasks.md\` 的「待验证清单」。
EOF

if [ "$SUBSYSTEM" = "live-recorder" ] || [ "$SUBSYSTEM" = "recorder" ]; then
cat > "$PKG/INSTALL.md" <<EOF
# $SUBSYSTEM $VERSION 安装手册

## 1. 环境要求
- Linux x86_64/aarch64；root 执行安装；建议独立数据盘。
- **FRAMPP 运行时**（PHP 8.5+ / FrankenPHP），默认 \`/opt/frampp\`；已安装可加 \`--skip-runtime\`。
- ffmpeg / ffprobe（PATH 中可用）；数据盘可用空间 ≥ 2GB。
- **双端口**：HTTP $PORT（管理/API/公开播放）与 HTTPS $HTTPS_PORT（同一站点，默认自签证书）。
- 安装包不含运行时、\`var/\`、数据库、令牌、证书私钥。

## 2. 解包与安装
\`\`\`bash
tar -xzf $NAME.tar.gz
cd $NAME
INSTALL_DIR=/opt/streaming2026/$SUBSYSTEM

# 推荐：一键安装（环境检查 → 目录/代码 → 站点 → 冒烟）；默认不装 systemd
sudo ./install/install.sh --subsystem $SUBSYSTEM --port $PORT --public-host <对外域名> --skip-runtime
# 运行时未装：改用 --runtime-package /path/frampp-*.run --runtime-sha256 <hex>
# 部署配置（必配）：--public-host <域名>（或并配 --allowed-hosts a,b）与 --trusted-proxies 127.0.0.1
# （默认 --trusted-proxies 127.0.0.1；同机 Caddy/FrankenPHP 反代到 PHP 必须配置，否则管理面 308 循环）
# 也可用环境变量：TVA_RECORDER_PUBLIC_HOST / TVA_RECORDER_ALLOWED_HOSTS / TVA_RECORDER_TRUSTED_PROXIES
# 只读检查：./install/install.sh --subsystem $SUBSYSTEM --check
# 预演：    ./install/install.sh --subsystem $SUBSYSTEM --dry-run

# 非 root 运行用户（可选；站点安装仍需 root）：
# sudo ./install/install.sh --subsystem $SUBSYSTEM --port $PORT --run-as stream
\`\`\`

手动分步（排障/自定义时使用）：
\`\`\`bash
./install/check-env.sh --subsystem $SUBSYSTEM
./install/init-dirs.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR"
./install/install-runtime.sh --check --prefix /opt/frampp
./install/install-site.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port $PORT --public-host <对外域名>
"\$INSTALL_DIR/bin/start.sh"
./install/verify.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port $PORT --https-port $HTTPS_PORT --strict-health
\`\`\`

### 2.1 站点与证书
- \`install-site.sh\` 生成 \`/opt/frampp/etc/caddy.d/$SUBSYSTEM.caddy\`：\`http://:$PORT\` 与 \`https://:$HTTPS_PORT\` 同一站点。
- 默认自签证书：\`\$INSTALL_DIR/var/state/tls/internal-cert.pem\` / \`internal-key.pem\`（\`0644/0600\`）。
- 证书参数（可选）：\`--cert <pem> --key <pem>\` 使用已有证书；\`--host <域名> --san <额外SAN>\` 控制自签 SAN；\`--https-port <端口>\`。
- 站点生效必须**完整重启** FrankenPHP：
  \`\`\`bash
  /opt/frampp/bin/frampp restart frankenphp
  \`\`\`
  注意：不要用 \`frankenphp reload\`；现有 transcoder 片段中的命名 \`access_filter\` 实例在热重载时会报实例名重复，完整 restart 才能加载新配置。
- 安装脚本不修改系统防火墙；请按现场放行 **$PORT/tcp、$HTTPS_PORT/tcp**（firewalld/ufw/云安全组），并限制来源。

\`\`\`bash
# firewalld 示例
sudo firewall-cmd --permanent --add-port=$PORT/tcp --add-port=$HTTPS_PORT/tcp
sudo firewall-cmd --reload
sudo firewall-cmd --list-ports
# ufw 示例
# sudo ufw allow $PORT/tcp; sudo ufw allow $HTTPS_PORT/tcp
\`\`\`

### 2.2 访问控制与反向代理必配（B4）
- **\`access.trusted_proxies\`（必配）**：同机 Caddy/FrankenPHP 终止 TLS 通过 \`127.0.0.1\` 反代到 PHP；不配置时应用把 HTTPS 当 HTTP，管理面 GET 会 308 循环。安装脚本默认写入 \`127.0.0.1\`；可在 \`config/deploy.json\` 或 \`rec_settings\` 中改（唯一运行时可写来源是 \`rec_settings\`；\`config/deploy.json\` 仅首次默认值）。
- **\`server.public_host\` / \`allowed_hosts\`（必配）**：HTTP→HTTPS 308 的 Location 使用 \`public_host\`；不配置会安全回退 \`https://localhost:$HTTPS_PORT/...\`。安装命令传 \`--public-host <对外域名>\`（或 \`--allowed-hosts\`），也可用环境变量 \`TVA_RECORDER_PUBLIC_HOST\`/\`TVA_RECORDER_ALLOWED_HOSTS\`。
- 安装脚本把上述值写到 \`\$INSTALL_DIR/config/deploy.json\`（0600，**不入发行包**）：
  \`\`\`json
  {"public_host":"rec.example.com","allowed_hosts":[],"trusted_proxies":["127.0.0.1"]}
  \`\`\`
  应用启动/请求时读取该文件默认值，环境变量（\`TVA_RECORDER_*\`）优先，\`rec_settings\` 中的显式值优先级最高。
- \`config/deploy.json\` 已存在时升级/重装保留；如手工安装可执行
  \`TVA_RECORDER_PREFIX="\$INSTALL_DIR" TVA_RECORDER_TRUSTED_PROXIES=127.0.0.1 /opt/frampp/bin/php "\$INSTALL_DIR/install/recorder-apply-proxies.php"\`
  把 trusted proxies 应用到现有状态库。
- 证书替换：把证书/私钥放到 \`\$INSTALL_DIR/var/state/tls/internal-cert.pem\` / \`internal-key.pem\`（或 \`install-site.sh --cert <pem> --key <pem>\` 指向已有文件）；替换后完整重启 FrankenPHP。自签证书 \`--host <域名>\` 会写入 SAN，正式证书请确认 SAN 包含 \`public_host\`。
- \`verify.sh\` 会检查 \`trusted_proxies\`/\`public_host\`、HTTPS \`/admin/signin\` 200（无 308 循环）、HTTP \`/admin\` 308 Location、匿名 API 401、\`/metrics\` 策略、初始凭据权限/属主、证书 SAN 与 8080/8081；未配置项按 PASS/WARN/FAIL 输出。

## 3. 目录与首次配置
- 站点根为 \`\$INSTALL_DIR/public\`（\`htdocs/\` 不用于 recorder）。
- \`config/\` 与 \`var/\` 权限 \`0700\`；\`var/recordings/loop\`、\`var/recordings/archive\` 为循环/归档存储根（\`init-dirs.sh\` 创建）。
- 任务/计划配置：\`config/rec/*.rclist\`（参考 \`config/rec/example-*.rclist\`）；修改后由控制面/daemon 生效。
- **API 令牌**：\`\$INSTALL_DIR/var/state/api-token.txt\`，由守护进程首次启动生成（\`0600\`）；也可通过环境变量 \`TVA_API_TOKEN\` 指定。请求头用 \`Authorization: Bearer <token>\` 或 \`X-Api-Token: <token>\`。
- **管理台与初始管理员凭据**：\`/admin\` 管理台已实现（B4）。守护进程首次启动生成 \`\$INSTALL_DIR/var/state/admin-init.txt\`（\`0600\`，属主为运行用户，内容为 \`username=admin\` 与一次性随机 \`password\`）；**不写日志/页面/发行包，没有默认密码**。管理员访问 \`https://<public_host>:$HTTPS_PORT/admin/signin\` 登录，首次登录强制改密；改密后 \`admin-init.txt\` 自动删除且旧会话失效。
- 交接：只提示 \`admin-init.txt\` 路径，不打印口令；首次登录后立即改密。\`verify.sh\` 检查该文件权限与属主。
- 不要在本机/目标机打印口令/令牌或写入日志；备份/交接按 0600 文件或密钥卡传递。

## 4. 启动、冒烟与验收
\`\`\`bash
"\$INSTALL_DIR/bin/start.sh"            # 启动 daemon（默认无 systemd；bin/status.sh 看状态）
"\$INSTALL_DIR/bin/stop.sh"             # 停止 daemon（先停录制进程并收尾）
"\$INSTALL_DIR/bin/status.sh"
# health / 管理台 / 鉴权（自签证书用 -k；按部署配置的 HTTPS 端口）
curl -s -o /dev/null -w '%{http_code}\\n' http://127.0.0.1:$PORT$HEALTH_PATH     # 期望 200
curl -sk -o /dev/null -w '%{http_code}\\n' https://127.0.0.1:$HTTPS_PORT$HEALTH_PATH  # 期望 200
curl -sk -o /dev/null -w '%{http_code}\\n' https://127.0.0.1:$HTTPS_PORT/admin/signin  # 期望 200（不得 308 循环）
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\\n' http://127.0.0.1:$PORT/admin  # 期望 308 到 public_host
curl -sk -o /dev/null -w '%{http_code}\\n' https://127.0.0.1:$HTTPS_PORT/api/v1/tasks  # 匿名期望 401
cat "\$INSTALL_DIR/var/state/admin-init.txt"   # 仅本机一次性交接；不要打印/记录到日志；首次登录后改密即删除
TOKEN=\$(tr -d '\\r\\n' < "\$INSTALL_DIR/var/state/api-token.txt")
curl -sk -H "Authorization: Bearer \$TOKEN" https://127.0.0.1:$HTTPS_PORT/api/v1/tasks | head -c 400
# 建议放入一条测试 loop/归档计划并启动 daemon 后检查：
# curl -s -o /tmp/ts.m3u8 -w '%{http_code}\\n' http://127.0.0.1:$PORT/timeshift/<channel>/index.m3u8
\`\`\`
- \`verify.sh --strict-health\` 使用子系统健康路径（recorder 为 \`$HEALTH_PATH\`），不是 \`/api/v1/health\`；同时检查 trusted_proxies/public_host、管理台可达、凭据文件权限、证书 SAN 等（详见第 2.2 节）。
- \`/metrics\` 默认策略 \`token\`（匿名 401）；\`/health\` 返回新 DTO（不含 lease/pid/owner/fencing 等内部字段）。
- 视频/切片健康可用 \`ffprobe\` 检查；录制的真实源必须在目标机可达。

### 4.1 验收清单（建议逐项留证据）
1. \`/health\` HTTP $PORT / HTTPS $HTTPS_PORT 均 200，新 DTO 不含内部字段；\`verify.sh --strict-health --https-port $HTTPS_PORT\` PASS。
2. \`/admin\` HTTP→HTTPS 308 Location 指向 \`https://<public_host>:$HTTPS_PORT/admin\`；HTTPS \`/admin/signin\` 200；无 308 循环。
3. 初始管理员登录→首次强制改密→总览/循环/时移回看/计划/归档/存储/事件/系统/API/访问策略页面可打开；Cookie 带 Secure/HttpOnly；CSRF 缺失 POST 403；登出。
4. 循环录制任务 RUNNING 并有可 \`ffprobe\` 的新切片；时移 200；\`/replay\` 200 含 ENDLIST。
5. 归档计划（instant/scheduled）窗口结束自动归档，\`/archive/.../index.m3u8\` 200 且 ENDLIST；删除计划归档保留。
6. API Key：创建/使用/轮换/吊销权限符合 scope；匿名 API 401；\`/metrics\` 按策略。
7. 备份恢复演练：状态库/配置/存储设置可恢复；升级保留 \`config/\`、\`var/\`（含 deploy.json 与管理员/API Key），回滚可用。

## 5. 升级与回滚
升级用**新包里的** \`install/upgrade.sh\`：
\`\`\`bash
./install/upgrade.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --from <新版本包目录或 tar.gz> --port $PORT
./install/upgrade.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --rollback <备份名> --port $PORT
\`\`\`
- 升级保留 \`config/\`、\`var/\`、\`var/recordings/\`（含 \`config/deploy.json\`、状态库、\`admin-init.txt\`/管理员、API Key）；只替换代码目录（\`bin/src/public/shared/templates/plugins/install\` 中存在的部分）。升级前请备份 code/config/state/log。
- 升级/回滚使用状态库 \`recorder.sqlite\`、配置目录 \`config/rec/\`、运维 CLI \`bin/tvarec\`；当前 CLI 暂无 \`init-db\` 时升级会记 WARN 跳过迁移，由 daemon 首次/启动自动迁移。
- 安装/升级失败时自动回滚；手工回滚步骤：
  1. 停 daemon：\`"\$INSTALL_DIR/bin/stop.sh" --prefix "\$INSTALL_DIR"\`
  2. 从升级前备份恢复代码/配置/状态库（保留备份）；确保 \`config/deploy.json\`、\`var/state/admin-init.txt\`（如仍在）权限属主正确
  3. 若站点片段有变化：\`frampp restart frankenphp\`（勿用 reload）
  4. 启动 daemon 并用 \`verify.sh\` 验证
- 注意：\`config/recorder.php\` 是应用配置（含 deploy.json 读取钩子），升级时需要随代码更新；\`config/rec/\`、\`config/deploy.json\` 属于部署数据必须保留。手工升级请从新包复制 \`config/recorder.php\`（及 \`config/edition.php\`），不要删除 \`config/rec/\` 和 \`deploy.json\`。

## 6. 卸载
\`\`\`bash
./install/uninstall.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR"          # 保留数据
./install/uninstall.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --purge  # 连数据一起删
\`\`\`
EOF
fi

cd "$STAGE" || exit 1
TARBALL="$OUT/$NAME.tar.gz"
tar -czf "$TARBALL" "$NAME" || { echo "打包失败" >&2; exit 1; }
( cd "$OUT" && sha256sum "$NAME.tar.gz" > "$NAME.tar.gz.sha256" ) || exit 1

echo
echo "产物: $TARBALL"
echo "校验: $(cat "$OUT/$NAME.tar.gz.sha256")"
echo "内容: $(tar -tzf "$TARBALL" | wc -l) 个条目，$(du -h "$TARBALL" | cut -f1)"
echo
echo "安装方式（目标机）："
echo "  tar -xzf $NAME.tar.gz && cd $NAME"
echo "  ./install/check-env.sh --subsystem $SUBSYSTEM"
echo "  ./install/init-dirs.sh --subsystem $SUBSYSTEM --prefix /opt/streaming2026/$SUBSYSTEM"
echo "  ./install/install-runtime.sh --check"
echo "  ./install/install-service.sh --subsystem $SUBSYSTEM --prefix /opt/streaming2026/$SUBSYSTEM"
echo "  ./install/verify.sh --subsystem $SUBSYSTEM --prefix /opt/streaming2026/$SUBSYSTEM --port $PORT"
exit 0
