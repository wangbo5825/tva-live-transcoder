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
cp -a "$SRC/VERSION" "$PKG/VERSION"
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

# 运行态/本地数据不入包
rm -rf "$PKG/config/publish.json" "$PKG/config/runtime.json" \
       "$PKG/config/tvlist/.archive" "$PKG/config/tvlist"/.staging-* 2>/dev/null
if [ "$WITH_TESTS" -eq 0 ]; then rm -rf "$PKG/tests"; fi

# 安装脚本随包（安装时不需要再找 shared/）
HERE="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "$PKG/install"
for f in check-env.sh install-runtime.sh init-dirs.sh install-service.sh install-site.sh install.sh uninstall-service.sh verify.sh uninstall.sh upgrade.sh; do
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
cat > "$PKG/MANIFEST" <<EOF
subsystem: $SUBSYSTEM
version: $VERSION
arch: $ARCH
built_at: $(date -Is)
builder: shared/install/build-package.sh
edition: $EDITION
files: $(find "$PKG" -type f | wc -l)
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
# 重载站点，让 18100 生效（必须）
/opt/frampp/bin/frampp stop frankenphp
/opt/frampp/bin/frampp start frankenphp
"\$INSTALL_DIR/bin/start.sh"                               # 启动守护进程（默认无 systemd）
./install/verify.sh --subsystem $SUBSYSTEM --prefix "\$INSTALL_DIR" --port 18100 --strict-health
\`\`\`
- 默认不装系统服务；\`bin/start.sh\`/\`stop.sh\`/\`status.sh\` 用 pid 文件直接启停，非 root 也可用（要求 prefix 与 \`var/\` 对运行用户可写）。
- PHP 不在 \`/opt/frampp/bin/php\` 时，给 \`check-env/install-service/verify\` 加 \`--php <路径>\` 或设 \`TVA_PHP\`；\`install.sh\` 会把解析到的 PHP 绝对路径写入 \`var/state/php-path\` 供 \`start.sh\` 使用。
- \`verify.sh --strict-health\` 要求 \`/api/v1/health\` 返回 200；站点没起会 FAIL，不会“冒烟通过”。默认无服务模式下装完先 \`start.sh\` 再 verify。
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
echo "  ./install/verify.sh --subsystem $SUBSYSTEM --prefix /opt/streaming2026/$SUBSYSTEM --port 18100"
exit 0
