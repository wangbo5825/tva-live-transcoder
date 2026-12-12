#!/bin/bash
# streaming2026 共享基础环境：systemd 服务安装（T4-08）
#
# 契约见 ../README.md 第 5、6 节：
#   - unit 命名统一为 streaming2026-<subsystem>.service
#   - 服务以 root 运行（$( [ "$SUPERVISOR" = "systemd" ] && echo "User=root" )），不创建专用用户
#   - 停止顺序：先停任务实例（TERM → 宽限 → KILL 进程组）
#   - 幂等：内容未变则不重写、不重复 enable
#   - 支持 --check：只检查不修改
#   - 支持 --uninstall：停止并移除 unit（不删数据）
#
# 用法：
#   ./install-service.sh --subsystem live-transcoder --prefix /opt/streaming2026/live-transcoder
#   ./install-service.sh --subsystem live-transcoder --prefix ... --php /opt/frampp/bin/php --run-as root
#   ./install-service.sh --subsystem live-transcoder --prefix ... --check
#   ./install-service.sh --subsystem live-transcoder --prefix ... --uninstall
#
# PHP 解析顺序：TVA_PHP > --php > $FRAMPP_HOME/bin/php > /opt/frampp/bin/php > PATH 里的 php
# unit 用解析到的 PHP 绝对路径启动子系统可执行文件（默认 bin/transcoderd，可用 --exec 覆盖），不依赖 systemd 的 PATH
#
# 退出码：0 成功/满足；1 失败或不满足；2 参数错误

set -uo pipefail

SUBSYSTEM=""
PREFIX=""
EXEC_REL=""
EXEC_REL_SET=0
UNIT_DIR="/etc/systemd/system"
CHECK=0
UNINSTALL=0
ENV_FILE=""
RESTART_SEC="5"
PHP_ARG=""
RUN_AS="root"
SUPERVISOR="systemd"

usage() { awk 'NR>1 && /^#/ {sub(/^# ?/,""); print; next} NR>1 {exit}' "$0"; exit 2; }

while [ $# -gt 0 ]; do
  case "$1" in
    --subsystem) SUBSYSTEM="${2:-}"; shift 2 ;;
    --prefix) PREFIX="${2:-}"; shift 2 ;;
    --exec) EXEC_REL="${2:-}"; EXEC_REL_SET=1; shift 2 ;;
    --unit-dir) UNIT_DIR="${2:-}"; shift 2 ;;
    --env-file) ENV_FILE="${2:-}"; shift 2 ;;
    --restart-sec) RESTART_SEC="${2:-}"; shift 2 ;;
    --php) PHP_ARG="${2:-}"; shift 2 ;;
    --run-as) RUN_AS="${2:-}"; shift 2 ;;
    --supervisor) SUPERVISOR="${2:-}"; shift 2 ;;
    --check) CHECK=1; shift ;;
    --uninstall) UNINSTALL=1; shift ;;
    -h|--help) usage ;;
    *) echo "未知参数: $1" >&2; usage ;;
  esac
done

[ -n "$SUBSYSTEM" ] || { echo "缺少 --subsystem" >&2; exit 2; }
[ -n "$PREFIX" ] || { echo "缺少 --prefix" >&2; exit 2; }
case "$SUPERVISOR" in
  systemd|systemd-user|none) ;;
  *) echo "ERROR: 未知 --supervisor: $SUPERVISOR（systemd|systemd-user|none）" >&2; exit 2 ;;
esac
if [ "$SUPERVISOR" = "systemd-user" ] && [ "$UNIT_DIR" = "/etc/systemd/system" ]; then
  UNIT_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
fi
if [ "$SUPERVISOR" = "systemd" ] && [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ]; then
  echo "ERROR: supervisor=systemd 需要 root 执行（systemd-user/none 可非 root）" >&2
  exit 1
fi
if [ "$RUN_AS" != "root" ] && [ "$SUPERVISOR" = "systemd" ]; then
  echo "ERROR: systemd 服务目前只支持 --run-as root；非 root 请用 --supervisor systemd-user 或 none" >&2
  exit 2
fi

# PHP 解析：TVA_PHP > --php > $FRAMPP_HOME/bin/php > /opt/frampp/bin/php > PATH
PHP_BIN="${TVA_PHP:-}"
if [ -z "$PHP_BIN" ] && [ -n "$PHP_ARG" ]; then
  PHP_BIN="$PHP_ARG"
fi
if [ -z "$PHP_BIN" ] && [ -n "${FRAMPP_HOME:-}" ] && [ -x "$FRAMPP_HOME/bin/php" ]; then
  PHP_BIN="$FRAMPP_HOME/bin/php"
fi
if [ -z "$PHP_BIN" ] && [ -x /opt/frampp/bin/php ]; then
  PHP_BIN="/opt/frampp/bin/php"
fi
if [ -z "$PHP_BIN" ]; then
  PHP_BIN="$(command -v php 2>/dev/null || true)"
fi
if [ -z "$PHP_BIN" ] || [ ! -x "$PHP_BIN" ]; then
  echo "ERROR: 找不到 PHP 解释器（可用 --php / TVA_PHP / FRAMPP_HOME 指定；frampp 默认 /opt/frampp/bin/php）" >&2
  exit 1
fi

# 子系统默认可执行文件（--exec 可覆盖）；找不到就明确报错，不跨子系统误用。
if [ "$EXEC_REL_SET" -eq 0 ]; then
  case "$SUBSYSTEM" in
    live-transcoder) EXEC_REL="bin/transcoderd" ;;
    live-recorder) EXEC_REL="bin/recorderd" ;;
    recorder) EXEC_REL="bin/recorderd" ;;
    *)
      EXEC_REL=""
      for candidate in bin/transcoderd bin/recorderd bin/live-recorderd bin/recorder; do
        if [ -x "$PREFIX/$candidate" ]; then
          EXEC_REL="$candidate"
          break
        fi
      done
      ;;
  esac
  if [ -z "$EXEC_REL" ]; then
    echo "ERROR: 无法确定子系统 $SUBSYSTEM 的启动程序（--exec 指定，例如 --exec bin/recorderd）" >&2
    exit 1
  fi
fi

UNIT="streaming2026-${SUBSYSTEM}.service"
UNIT_PATH="$UNIT_DIR/$UNIT"
EXEC_BIN="$PREFIX/$EXEC_REL"

if [ "$(id -u)" -ne 0 ] && [ "$CHECK" -eq 0 ]; then
  echo "ERROR: 需要 root 执行" >&2
  exit 1
fi

if [ ! -x "$EXEC_BIN" ] && [ "$UNINSTALL" -eq 0 ]; then
  echo "ERROR: 启动程序不存在或不可执行: $EXEC_BIN" >&2
  echo "       子系统 $SUBSYSTEM 的可执行文件应随安装包部署在 <prefix>/$EXEC_REL；若命名不同，请用 --exec <相对路径> 指定。" >&2
  exit 1
fi

# 判「systemd 真的可用」：命令在、且能连上 systemd 总线；容器/WSL 常只有命令没有 PID1
systemd_available() {
  command -v systemctl >/dev/null 2>&1 || return 1
  if [ "$SUPERVISOR" = "systemd-user" ]; then
    systemctl --user show-environment >/dev/null 2>&1
  else
    systemctl show-environment >/dev/null 2>&1
  fi
}

svc() {
  if [ "$SUPERVISOR" = "systemd-user" ]; then
    systemctl --user "$@"
  else
    systemctl "$@"
  fi
}

render_unit() {
  cat <<EOF
[Unit]
Description=streaming2026 ${SUBSYSTEM} (task manager)
Documentation=file://${PREFIX}
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
$( [ "$SUPERVISOR" = "systemd" ] && echo "User=root" )
$( [ "$SUPERVISOR" = "systemd" ] && echo "Group=root" )
WorkingDirectory=${PREFIX}
Environment=STREAMING2026_SUBSYSTEM=${SUBSYSTEM}
$( [ -n "$ENV_FILE" ] && echo "EnvironmentFile=${ENV_FILE}" )
ExecStart=${PHP_BIN} ${EXEC_BIN} --skip-preflight
ExecReload=/bin/kill -HUP \$MAINPID
# 先停任务实例：TERM 后给 30s 宽限再 KILL 整个进程组
KillMode=control-group
KillSignal=SIGTERM
TimeoutStopSec=30
Restart=on-failure
RestartSec=${RESTART_SEC}
LimitNOFILE=65536
# 媒体处理需要访问设备与低端口时由 root 直接获得，不加额外 capability

[Install]
WantedBy=$( [ "$SUPERVISOR" = "systemd-user" ] && echo "default.target" || echo "multi-user.target" )
EOF
}

if [ "$UNINSTALL" -eq 1 ]; then
  if systemd_available; then
    if [ "$SUPERVISOR" = "systemd-user" ]; then
      systemctl --user stop "$UNIT" 2>/dev/null || true
      systemctl --user disable "$UNIT" 2>/dev/null || true
    else
      systemctl stop "$UNIT" 2>/dev/null || true
      systemctl disable "$UNIT" 2>/dev/null || true
    fi
  fi
  if [ -f "$UNIT_PATH" ]; then
    rm -f "$UNIT_PATH" && echo "已移除 $UNIT_PATH"
    systemd_available && svc daemon-reload 2>/dev/null || true
  else
    echo "unit 不存在：$UNIT_PATH（幂等，无需处理）"
  fi
  echo "注意：数据目录与配置未删除（按需手动清理）"
  exit 0
fi

want="$(render_unit)"

if [ "$CHECK" -eq 1 ]; then
  FAIL=0
  if [ ! -f "$UNIT_PATH" ]; then
    echo "  [FAIL] unit 不存在: $UNIT_PATH"
    FAIL=1
  else
    if [ "$(cat "$UNIT_PATH")" = "$want" ]; then
      echo "  [OK]   unit 内容与期望一致"
    else
      echo "  [FAIL] unit 内容与期望不一致（请重新执行安装）"
      FAIL=1
    fi
    grep -q "^$( [ "$SUPERVISOR" = "systemd" ] && echo "User=root" )" "$UNIT_PATH" && echo "  [OK]   $( [ "$SUPERVISOR" = "systemd" ] && echo "User=root" )" || { echo "  [FAIL] 未以 root 运行"; FAIL=1; }
    grep -q "^TimeoutStopSec=30" "$UNIT_PATH" && echo "  [OK]   停止宽限 30s" || echo "  [WARN] 未见 TimeoutStopSec=30"
  fi
  if systemd_available; then
    echo "  [OK]   systemd 可用"
  else
    echo "  [WARN] systemd 不可用（容器/CI 环境正常），仅校验 unit 文件"
  fi
  [ -x "$EXEC_BIN" ] && echo "  [OK]   ExecStart 可执行: $EXEC_BIN" || { echo "  [FAIL] ExecStart 不可执行: $EXEC_BIN"; FAIL=1; }
  [ -x "$PHP_BIN" ] && echo "  [OK]   PHP: $PHP_BIN" || { echo "  [FAIL] PHP 不可执行: $PHP_BIN"; FAIL=1; }
  if [ -f "$UNIT_PATH" ] && grep -q "^ExecStart=${PHP_BIN} " "$UNIT_PATH" 2>/dev/null; then
    echo "  [OK]   ExecStart 使用显式 PHP（不依赖 systemd PATH）"
  else
    echo "  [FAIL] ExecStart 未使用显式 PHP（服务会找不到 php）"
    FAIL=1
  fi
  [ "$FAIL" -eq 0 ] && { echo "结论：服务安装满足"; exit 0; } || { echo "结论：不满足"; exit 1; }
fi

if [ "$SUPERVISOR" = "none" ]; then
  if [ "$CHECK" -eq 1 ]; then
    echo "  [OK]   supervisor=none（不依赖 systemd，不写 unit）"
    exit 0
  fi
  echo "  [OK]   supervisor=none：不写 unit"
  if [ -x "$PREFIX/bin/start.sh" ]; then
    echo "  启动：$PREFIX/bin/start.sh"
  else
    echo "  启动：$PHP_BIN $EXEC_BIN --skip-preflight"
  fi
  echo "  提示：非 root 运行需 $PREFIX 与 $PREFIX/var 对运行用户可写"
  exit 0
fi

# ---------- 安装（幂等）----------
mkdir -p "$UNIT_DIR"
if [ -f "$UNIT_PATH" ] && [ "$(cat "$UNIT_PATH")" = "$want" ]; then
  echo "  [OK]   unit 已存在且内容一致，不重写"
  CHANGED=0
else
  tmp="${UNIT_PATH}.tmp.$$"
  printf '%s\n' "$want" > "$tmp" && chmod 0644 "$tmp" && mv -f "$tmp" "$UNIT_PATH"
  echo "  [WRITE] $UNIT_PATH"
  CHANGED=1
fi

if systemd_available; then
  systemctl daemon-reload 2>/dev/null && echo "  [OK]   daemon-reload"
  if [ "$CHANGED" -eq 1 ]; then
    svc enable "$UNIT" >/dev/null 2>&1 && echo "  [OK]   已设置开机自启" || echo "  [WARN] enable 失败"
  else
    echo "  [OK]   内容未变，跳过 enable"
  fi
  # 安装后立即启动；失败只告警，不中断安装（服务起不来由 verify/doctor 暴露）。
  svc start "$UNIT" >/dev/null 2>&1 && echo "  [OK]   服务已启动" || echo "  [WARN] start 失败（可稍后手动启动或查看服务日志）"
else
  echo "  [WARN] systemd 不可用：unit 已写入 $UNIT_PATH，但未 enable/start"
fi

echo "完成：$UNIT"
