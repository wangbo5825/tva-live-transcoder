# TVATA Live Transcoder

A Linux live-transcoding and HLS publishing subsystem for the TVATA streaming platform.
It ingests live sources (RTSP / RTMP / SRT / HTTP / UDP), transcodes them with FFmpeg, and
publishes HLS for players, with a web console, a control plane, a task runtime and
install/upgrade tooling.

[中文版](#中文版) · [Documentation](#documentation) · [License](#license)

---

## Architecture

This system follows the **original TVATA streaming server architecture** and keeps its
design principles: one supervisor process owns all state and processes, all writes go
through a single control plane, and every running process is reconciled against desired
state instead of being trusted.

```
                    ┌──────────────────────────────────────────┐
  RTSP/RTMP/SRT/    │  Control plane (unix socket)             │
  HTTP/UDP  ──────► │   config · start/stop · qa · publish     │
                    └───────────────┬──────────────────────────┘
                                    │ desired state
                    ┌───────────────▼──────────────────────────┐
                    │  Task runtime                            │
                    │   Planner → Supervisor → Processes       │
                    │   lease + fencing · reconcile loop       │
                    └───────┬─────────────────────┬────────────┘
                            │                     │
                    ┌───────▼───────┐     ┌───────▼───────────┐
                    │ FFmpeg        │     │ SQLite state (WAL)│
                    │ one per task  │     │ channels · tasks  │
                    └───────┬───────┘     └───────────────────┘
                            │ segments
                    ┌───────▼──────────────────────────────────┐
                    │ Web console + HLS publishing (FrankenPHP)│
                    └──────────────────────────────────────────┘
```

Key properties inherited from that architecture:

- **Single owner of state.** One supervisor process (`transcoderd`) owns the state database
  and spawns all worker processes; multiple instances are prevented by a lease with a
  fencing token.
- **Desired state, not imperative commands.** Channel configuration is the desired state;
  a reconcile loop compares it with observed state and converges (start, stop, restart,
  back off, quarantine).
- **Explicit, testable process specs.** Every child process is a declared plan with argv,
  dependencies, restart policy and health expectations — the same plan is used by
  preflight, dry-run and runtime.
- **Everything through the control plane.** The web console and CLI never write state
  directly; they submit control actions over a Unix socket.
- **Observable by design.** Health endpoints, metrics, events, instance logs and
  diagnostic bundles are first-class outputs, not add-ons.

## Features

Community edition (this repository):

- Live ingest from RTSP, RTMP, SRT, HTTP/HTTP-TS and UDP/multicast; local files and test
  signals for lab work.
- Single-rendition CPU transcoding to HLS (`playlist.m3u8`), MPEG-TS by default with
  optional fMP4 segments.
- Channel CRUD, enable/disable, restart, per-channel instance logs and configuration
  preflight with dry-run.
- Task runtime: planner, supervisor, lease/fencing, reconcile loop, exponential backoff,
  circuit breaking and orphan reclaim.
- Startup dependency gating, scheduled restarts and GOP-aligned segmentation.
- On-demand transcoding: channels start on request and stop after an idle timeout.
- Encoding parameter profiles, static text watermark, loudness normalization.
- HLS publish mapping, optional access rules for the admin surface (CIDR).
- Web console (dashboard, channels, profiles, services, system), login/password change,
  API tokens.
- Health, metrics, alert evaluation, basic quality sampling, host resource sampling.
- SQLite state store with WAL and schema migrations; event/quality retention.
- Zero-argument installer, systemd or direct start/stop, upgrade, rollback, verify and
  uninstall scripts.

Since 1.0.1 the core capabilities — GPU acceleration, ABR laddering, multi-input
failover, runtime hooks, image/multi/dynamic watermarks, access policies and the default
static publish root, quality history and snapshots, batch operations and compatibility
mode — are available in the community edition and are no longer gated. The community
edition contains all livestream management features; the commercial edition adds only
licensing management, cluster management (multi-server) and further module integration.
The 1.0.2 release removes the plugin management web page from the community console while
keeping the plugin extension mechanism. Capabilities not implemented in the community
core (encrypted streams, RBAC, high availability) remain roadmap items.

## Requirements

- Linux x86_64 or aarch64 (Windows is not a supported target; it is only usable for
  editing).
- PHP 8.5+ (CLI) and FrankenPHP for the web console and HLS publishing, or a compatible
  Caddy setup.
- FFmpeg / ffprobe available on the host.
- systemd recommended; direct process supervision is also supported.

## Quick start

Download the release package, verify its checksum, then:

```bash
sha256sum -c live-transcoder-<version>-linux-x86_64.tar.gz.sha256
tar -xzf live-transcoder-<version>-linux-x86_64.tar.gz
cd live-transcoder-<version>-linux-x86_64
sudo ./install/install.sh
```

The installer detects the subsystem, prefix, port and PHP, checks the environment,
deploys files, installs the service and site fragment, and runs a smoke verification.
`--check` and `--dry-run` show what would happen without changing anything; `--dry-run` does
not run any checks and does not mean the installation succeeded; `--supervisor
systemd|systemd-user|none` selects how the daemon runs.

Upgrades use the `upgrade.sh` from the **new** package (never the one already installed);
it backs up code, state and configuration first and can roll back.

## Repository layout

```
.
├── live-transcoder/     # subsystem: bin/, src/, public/, config/, tests/, VERSION
├── shared/install/      # installer, upgrader, verifier, package builder
├── docs/                # design, tasks, UI, functional, editions, operations
├── INSTALL.md           # installation guide (also shipped in the package)
├── 09-operations.md     # monitoring and operations integration
├── LICENSE              # Apache License 2.0
├── NOTICE               # attribution and third-party notices
└── CLA.md               # contribution terms
```

## Documentation

- [`docs/01-design.md`](docs/01-design.md) — architecture, runtime, data model, APIs
- [`docs/02-tasks.md`](docs/02-tasks.md) — work breakdown and acceptance criteria
- [`docs/03-ui-design.md`](docs/03-ui-design.md) — console pages and interaction rules
- [`docs/04-functional-design.md`](docs/04-functional-design.md) — functional behaviour
- [`docs/11-editions.md`](docs/11-editions.md) — editions, distribution, capability matrix
- [`09-operations.md`](09-operations.md) — monitoring, probing and troubleshooting
- [`CHANGELOG.md`](CHANGELOG.md) — release history and known limitations

Release notes and the changelog, not this README, carry version status and verification
results.

## License

- The community edition in this repository is licensed under the **Apache License,
  Version 2.0**. See [`LICENSE`](LICENSE) and [`NOTICE`](NOTICE).
- The **commercial edition** plugins provide licensing management, cluster management
  (multi-server) and further module integration; they are proprietary and distributed
  under a separate commercial agreement. Core capabilities are open in the community
  edition since 1.0.1.
- "TVATA" and the TVATA logo are trademarks of Beijing Yashi Interactive Technology
  Co., Ltd. The Apache License does not grant trademark rights.

Commercial licensing: **wangbo@tvata.com**

## Contributing

Contributions are welcome. Please sign off your commits (`git commit -s`); see
[`CLA.md`](CLA.md) for the contribution terms, including the permission for the project
owner to distribute contributions in both the community and the commercial edition.

---

# 中文版

## 简介

TVATA 直播转码器（Live Transcoder）是 TVATA 流媒体平台中的 **Linux 直播转码与 HLS 发布子系统**：
接入 RTSP / RTMP / SRT / HTTP / UDP 等直播源，用 FFmpeg 转码，输出 HLS 供播放器使用，
并提供 Web 管理台、控制面、任务运行时与安装升级工具。

## 架构

本系统采用 **原 TVATA 流媒体服务器的架构**，并延续其设计原则：单一守护进程持有全部状态与进程，
所有写操作只经控制面，运行中的进程一律按期望状态收敛，而不是被信任为正确。

```
                    ┌──────────────────────────────────────────┐
  RTSP/RTMP/SRT/    │  控制面（unix socket）                    │
  HTTP/UDP  ──────► │   配置 · 启停 · 质量 · 发布               │
                    └───────────────┬──────────────────────────┘
                                    │ 期望状态
                    ┌───────────────▼──────────────────────────┐
                    │  任务运行时                                │
                    │   Planner → Supervisor → 进程             │
                    │   租约 + fencing · reconcile 循环          │
                    └───────┬─────────────────────┬────────────┘
                            │                     │
                    ┌───────▼───────┐     ┌───────▼───────────┐
                    │ FFmpeg        │     │ SQLite 状态库(WAL) │
                    │ 每个任务一个   │     │ 频道 · 任务        │
                    └───────┬───────┘     └───────────────────┘
                            │ 切片
                    ┌───────▼──────────────────────────────────┐
                    │ Web 管理台 + HLS 发布（FrankenPHP）        │
                    └──────────────────────────────────────────┘
```

沿用自该架构的关键特性：

- **状态单一持有者**：一个守护进程（`transcoderd`）持有状态库并拉起所有工作进程；
  通过租约与 fencing token 防止多实例同时运行。
- **期望状态驱动**：频道配置即期望状态，reconcile 循环比对观测状态并收敛
  （启动、停止、重启、退避、熔断）。
- **进程规格可声明、可测试**：每个子进程都是有 argv、依赖、重启策略与健康预期的计划，
  预检、dry-run 与运行时共用同一份计划。
- **写操作只走控制面**：管理台与 CLI 不直接写状态库，一律通过 Unix socket 提交动作。
- **天生可观测**：健康接口、指标、事件、实例日志与诊断包是一等输出，而非事后补丁。

## 功能

社区版（本仓库）：

- 接入 RTSP / RTMP / SRT / HTTP/HTTP-TS 与 UDP/组播；支持本地文件与测试信号用于验证。
- 单码率 CPU 转码输出 HLS（`playlist.m3u8`），默认 MPEG-TS，可选 fMP4 切片。
- 频道增删改查、启停、重启、每频道实例日志、配置预检与 dry-run。
- 任务运行时：Planner、Supervisor、租约/fencing、reconcile 循环、指数退避、熔断、孤儿进程回收。
- 启动依赖门控、定期重启、GOP 对齐切片。
- 按需转码：有请求才启动，空闲超时自动停止。
- 编码参数模板、静态文字水印、响度归一化。
- HLS 发布映射，管理面可选 CIDR 访问控制。
- 管理台（总览、频道、模板、服务、系统）、登录与改密、API token。
- 健康、指标、告警判定、基础质量采样、主机资源采集。
- SQLite 状态库（WAL）与迁移；事件与质量数据保留策略。
- 零参数一键安装、systemd 或直接启停、升级、回滚、校验与卸载脚本。

自 1.0.1 起，核心能力（GPU 硬编、ABR 多码率、多输入故障切换、运行期钩子、图片/多/动态水印、
访问策略与默认发布静态根、质量历史与快照、批量操作、兼容模式等）全部在社区版开放，不再置灰；
社区版包含全部直播流管理功能，商用版仅保留授权管理、集群管理（多服务器）与更多模块集成。
1.0.2 移除社区版管理台的插件管理页（保留插件扩展机制）。社区核心尚未实现的能力（加密流、RBAC、
高可用等）仍属后续规划。

## 环境要求

- Linux x86_64 或 aarch64（不支持 Windows 运行，仅可用于编辑）。
- PHP 8.5+（CLI）与 FrankenPHP（Web 管理台与 HLS 发布），或等价 Caddy 配置。
- 主机可用 FFmpeg / ffprobe。
- 推荐 systemd；也支持不经 systemd 直接启停。

## 快速安装

下载发布包并校验后执行：

```bash
sha256sum -c live-transcoder-<version>-linux-x86_64.tar.gz.sha256
tar -xzf live-transcoder-<version>-linux-x86_64.tar.gz
cd live-transcoder-<version>-linux-x86_64
sudo ./install/install.sh
```

安装脚本会自动推断子系统、安装前缀、端口与 PHP，依次完成环境检查、文件部署、
服务托管、站点片段与冒烟验证。`--check`、`--dry-run` 可先预览（`--dry-run` 不执行检查、
不写入文件，也不代表安装成功）；
`--supervisor systemd|systemd-user|none` 选择守护方式。

升级必须使用**新包里的** `upgrade.sh`（不要用已安装目录里的旧脚本），它会先备份代码、
状态库与配置，失败可回滚。

## 目录结构

```
.
├── live-transcoder/     # 子系统本体：bin/、src/、public/、config/、tests/、VERSION
├── shared/install/      # 安装、升级、校验与打包脚本
├── docs/                # 设计、任务、UI、功能、版本与运维文档
├── INSTALL.md           # 安装说明（发布包内同样提供）
├── 09-operations.md     # 监控与运维接入
├── LICENSE              # Apache License 2.0
├── NOTICE               # 署名与第三方声明
└── CLA.md               # 贡献条款
```

## 文档

- [`docs/01-design.md`](docs/01-design.md) — 架构、运行时、数据模型与 API
- [`docs/02-tasks.md`](docs/02-tasks.md) — 任务分解与验收标准
- [`docs/03-ui-design.md`](docs/03-ui-design.md) — 管理台页面与交互规则
- [`docs/04-functional-design.md`](docs/04-functional-design.md) — 功能行为
- [`docs/11-editions.md`](docs/11-editions.md) — 版本、分发与能力矩阵
- [`09-operations.md`](09-operations.md) — 监控、探针与排错
- [`CHANGELOG.md`](CHANGELOG.md) — 发布历史与已知限制

版本状态与验证结果请见 release notes 与变更日志，本文不再重复。

## 许可

- 本仓库的社区版采用 **Apache License 2.0**，见 [`LICENSE`](LICENSE) 与 [`NOTICE`](NOTICE)。
- **商用版插件**提供授权管理、集群管理（多服务器）与更多模块集成，为闭源并按单独商业协议分发；社区版包含全部直播流管理功能，自 1.0.1 起核心能力均在社区版开放。
- "TVATA" 与 TVATA 标识为北京雅视互动科技有限公司的商标，Apache 许可不授予商标使用权。

商业授权联系：**wangbo@tvata.com**

## 贡献

欢迎贡献。请使用 `git commit -s` 签署提交（DCO），贡献条款见 [`CLA.md`](CLA.md)，
其中包含允许项目方在社区版与商用版中分发贡献的授权。
