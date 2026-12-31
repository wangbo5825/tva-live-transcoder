# 共享基础环境与安装脚本

> 目标：所有子系统使用同一套基础环境，避免每个子系统重复造安装/升级逻辑。
> 边界：本目录只负责“运行所需的基础环境”，不包含任何子系统的业务代码与配置。
> 媒体服务器（mediamtx / go2rtc）**不属于共享基础环境**，由 `live-distributor` 子系统自行安装与管理。

---

## 1. 共享内容

| 类别 | 内容 | 要求 |
|---|---|---|
| 运行时 | frampp（FrankenPHP + PHP + Caddy） | PHP 8.5；扩展含 `pdo_sqlite`、`mbstring`、`json`、`openssl`、`pcntl`、`posix` |
| 媒体 | ffmpeg / ffprobe | 固定版本线，支持 H.264/H.265/AAC、HLS、FLV、RTMP、SRT、UDP |
| 状态 | SQLite | WAL 模式；单写者 |
| 进程 | systemd unit 模板 | 服务以 root 运行；开机自启、优雅停止 |
| 用户 | root | 不创建专用运行用户；安装/升级/启动统一以 root 执行 |
| 日志 | logrotate/内置轮转约定 | 命名、保留、压缩统一 |
| 目录 | 安装目录、配置目录、数据目录、日志目录 | 所有路径可配置 |
| 访问控制 | frampp `caddy-access-filter` | IP/CIDR/GeoIP，管理面默认仅本机 |
| 监控 | `shared/monitor` 采集器 + 规则引擎 + API 处理器 | 子系统引用同一实现；含网络流量指标 |

## 2. 版本矩阵（建议基线）

| 组件 | 基线 | 说明 |
|---|---|---|
| PHP | 8.5.x | 随 frampp 通道固定 |
| FrankenPHP | 1.13.x | 随 frampp 通道固定 |
| ffmpeg | ≥ 6.1，目标 7.x/8.x | 以实际部署包为准，安装后记录 `ffmpeg -version` |
| SQLite | ≥ 3.40 | PHP `pdo_sqlite` 提供 |
| 架构 | x86_64、aarch64 | 二进制按架构分发 |
| 部署 | 裸机 systemd、Docker | 两种形态使用同一配置 |

> 版本升级原则：同一大版本内允许补丁升级；跨大版本需在测试环境验证 ffmpeg 参数与 HLS 行为。

## 3. 目录约定

子系统安装根目录：

```
/opt/streaming2026/<subsystem>/
├─ htdocs/      # Web 根（管理台、播放页）
├─ config/      # 非公开配置
├─ src/         # 应用代码
├─ bin/         # CLI 与服务入口
├─ var/         # SQLite、日志、任务产物、升级备份
└─ VERSION      # 子系统版本（升级/回滚据此判断基线）
```

- 升级备份固定落在 `var/backup/upgrade-<YYYYmmdd-HHMMSS>/`：状态库快照、`config.tar.gz`、`code.tar.gz`、`manifest.json`。
- 升级只替换 `bin/`、`src/`、`public/`、`shared/`、`templates/`（存在时）；`config/` 与 `var/` 原地不动，包内 `config/` 只补新增文件，绝不覆盖已有用户配置。

- 媒体输出目录默认在 `<prefix>/var/media`；频道输出里可改到独立数据盘上的目录。
- **live-recorder 例外**：站点根为 `<prefix>/public`（不使用 `htdocs/`）；循环/归档存储根为 `<prefix>/var/recordings/loop`、`<prefix>/var/recordings/archive`，不创建 `var/media`。
- 子系统之间不共享 `config/`、`var/`、SQLite。
- 目录默认 `root:root`：`config/`、`var/` 为 `0700`，`bin/`、`src/` 为 `0755`，`htdocs/` 按站点需要 `0755`。
- `init-dirs.sh` 负责创建目录并设置上述归属与权限，不以非 root 用户运行。

## 4. 端口分配

| 范围 | 用途 |
|---|---|
| 8080 / 8081 | frampp 默认站点 / 控制台 |
| 18100–18199 | live-transcoder（管理台、HLS、API） |
| 18200–18299 | live-distributor |
| 18300–18399 | live-recorder（默认 HTTP 18300 / HTTPS 18343） |
| 18400–18499 | vod |

具体端口在各子系统 `config` 中声明，安装时检查占用。

## 5. 安装脚本契约

所有子系统安装包必须调用同一组脚本，脚本放在 `shared/install/`（**已全部实现**，见 `shared/install/`）：

| 脚本 | 作用 | 关键参数 |
|---|---|---|
| `check-env.sh` | 检查 OS、架构、PHP 版本/扩展、ffmpeg、SQLite、端口 | `--subsystem`、`--json`、`--port-base`/`--port-end`（显式端口段优先于子系统默认值） |
| `install-runtime.sh` | 安装或校验 frampp 运行时 | `--prefix`、`--arch` |
| `init-dirs.sh` | 创建子系统目录与权限 | `--subsystem`、`--prefix`、`--data-dir` |
| `install-service.sh` | 安装 systemd unit（或 Docker 等价物）；unit 用显式 PHP 路径启动，不依赖 systemd 的 PATH | `--subsystem`、`--php`、`--run-as root`（默认） |
| `install-site.sh` | 生成 frampp 站点片段（root → `<prefix>/public`，端口按子系统端口段）；**live-recorder 生成 HTTP 18300 + HTTPS 18343 双端口同站点片段**，证书路径/端口可配 | `--subsystem`、`--port`、`--https-port`、`--cert`、`--key`、`--host`、`--san`、`--caddy-dir` |
| `verify.sh` | 冒烟：CLI 可执行、SQLite 可写、ffmpeg 可调用、端口可监听；`--strict-health` 要求子系统健康接口（transcoder `/api/v1/health`；recorder `/health`）必须 200 | `--subsystem`、`--strict-health` |
| `uninstall.sh` | 停止服务、保留数据或按需删除 | `--subsystem`、`--purge` |
| `upgrade.sh` | 升级/回滚：备份 → 换代码 → 迁移 → 冒烟 → 起服务，失败自动回滚；支持单频道回滚 | `--from`、`--rollback`、`--check`、`--restore-channel` |
| `build-package.sh` | 构建发布包：`<subsystem>-<version>-linux-<arch>.tar.gz` + `.sha256`，内含 `bin/src/public/config/VERSION/install/` | `--subsystem`、`--src`、`--out`、`--arch`、`--no-tests` |

发布包约定：

- 包内顶层即子系统根（与安装目录结构一致），并附带 `install/` 安装脚本副本，目标机无需再取 `shared/`。
- 不打包 `var/`、`config/publish.json`、`config/runtime.json`、`config/tvlist/.archive`、`.git`、数据库（`*.sqlite*`）、API 令牌/pepper/初始密码、证书私钥（`*.pem/*.key/*.p12/*.pfx`）。
- 版本取自子系统 `VERSION`（SemVer），文件名含架构，另出 `.sha256` 供校验；`MANIFEST` 含 subsystem/version/port/https_port/health_path。
- 安装演练：解包 → `install/check-env.sh` → `install/init-dirs.sh` → `install/install-service.sh` → `install/install-site.sh` → 重载站点 → `install/verify.sh --strict-health`。

升级/回滚脚本的额外约束：

- 备份必须先于任何改动；备份失败立即中止，不动代码与数据。
- 升级失败自动回滚到备份（代码用 `code.tar.gz`，数据用状态库快照），回滚成功退出码 1，回滚失败退出码 3。
- 状态库快照用 SQLite `VACUUM INTO`（含 WAL 内容），并对副本做 `quick_check`。
- 升级会替换 `bin/src/public/shared/templates/plugins` 及 `install/`（升级脚本先自拷贝到 /tmp，避免边读边写）；`config/` 与 `var/` 原地不动。请用新包里的 `install/upgrade.sh` 执行升级（旧版脚本可能找不到 PHP）。

约束：

- **幂等**：重复执行不产生重复配置/服务。
- **只检查**：所有脚本支持 `--check`，返回非 0 表示环境不满足。
- **root 执行**：安装、目录、服务脚本要求以 root 运行；非 root 直接报错退出。
- **不越权**：不修改系统级防火墙；端口与访问控制由 frampp 站点配置完成。
- **可离线**：优先使用随包二进制；下载依赖时必须校验哈希。

## 6. 服务约定

- 每个子系统一个主服务（任务管理器）+ 可选 Web 站点（frampp）。
- 服务默认以 **root** 运行（`User=root`），不创建专用运行用户，不要求 `sudo`/`su` 切换。
- 配置、状态、日志目录默认 `root:root`，权限 `0700/0750`；媒体输出目录按需放宽到 `0755`。
- 服务启动顺序：基础环境 → 子系统任务管理器 → Web 管理台。
- 停止顺序相反；停止任务管理器时必须先停所有任务实例（TERM → 宽限 → KILL 进程组）。
- systemd unit 模板统一命名为 `streaming2026-<subsystem>.service`。

## 7. 监控与告警接口约定

所有子系统使用同一套轻量接口，便于管理员用 **spug** 等工具统一轮询。默认不依赖 netdata / Prometheus / Grafana / node_exporter；如需外部监控，可接入简洁、低开销的监控器，但必须可选、可关闭，不影响子系统独立运行。

监控与告警实现放在 `shared/monitor/`：采集器、规则引擎、接口处理器由各子系统引用同一份代码。每个子系统仍使用自己的 SQLite 与端口，保证独立安装。

指标至少包含：host CPU/load、内存、磁盘容量与 inode、**网络接口 rx/tx 速率与字节数、错误/丢包**、GPU（可选）、任务进程组资源。

| 接口 | 作用 | 约定 |
|---|---|---|
| `GET /api/v1/health` | 子系统健康 | 正常 `200`；异常 `503` |
| `GET /api/v1/metrics` | 当前指标快照 | JSON；含 host、任务、GPU（可选） |
| `GET /api/v1/alerts` | 当前告警与最近变化 | JSON；含 level/rule/message/since |
| `GET /api/v1/alert/check` | 供 spug 轮询的轻量检查 | 无告警 `200`；有 critical `503`；有 warning `200` 但在 body 标记 |

- 鉴权：`X-API-Token`；默认仅本机访问，外部由 frampp 站点 + IP 控制。
- 采集与规则由各子系统内置，接口字段尽量保持一致。
- 通知渠道（短信/邮件/IM）不在本系统实现，由 spug 负责。

## 8. 待实现清单

1. ~~`shared/install/check-env.sh`~~（已实现）
2. ~~`shared/install/install-runtime.sh`~~（已实现）
3. ~~`shared/install/init-dirs.sh`~~（已实现）
4. ~~`shared/install/install-service.sh`~~（已实现）
5. ~~`shared/install/verify.sh`~~（已实现）
6. ~~`shared/install/uninstall.sh`~~（已实现）
7. ~~`shared/install/upgrade.sh`~~（已实现，含 `--rollback` / `--restore-channel`）
8. ~~`shared/install/install-site.sh`~~（已实现，生成 frampp 站点片段）
8. systemd unit 模板：`shared/systemd/streaming2026-<subsystem>.service`
9. 日志轮转模板：`shared/logrotate/streaming2026-<subsystem>`
10. `shared/monitor/`：采集器（host/network/GPU/task）、规则引擎、API 处理器
