# live-transcoder（标准版）

> 单机流媒体转码与 HLS 发布的 Linux 子系统。**源码可见，但不是 OSI 认可的开源许可**（source-available, not OSI open source）；**商业使用需单独商业许可**。
> 状态：**0.6.0 已发布**（2026-12-13，tag `v0.6.0`）——标准版 `live-transcoder-0.6.0-linux-x86_64.tar.gz`，`277,071 字节 / 131 条目`，sha256 `87b0587c2fd72f7a5bf649cb6697491b5b8c269b56222f049f1c09aabac03d3b`；测试 core **794 passed / 0 failed**（WSL 实跑）。版权方：**北京雅视互动科技有限公司**；商用许可联系：**wangbo@tvata.com**。许可文本已经法务审核（2026-12-10）。

## 这是什么

`live-transcoder` 把 RTSP / RTMP / SRT / HTTP / UDP 等源流，转码为 HLS 等输出，并提供管理台、控制面 CLI、健康检查、质量检查、清理与安装/升级/回滚。

**标准版（本仓库）能力**：

- 单码率 CPU 编码 HLS（`playlist.m3u8`）；
- 频道 CRUD、启停、日志、配置与预检；
- 任务运行时：Planner / Supervisor / 租约 / fencing / reconcile / 自愈；
- 定期重启、GOP 跟随切片、启动依赖门控；
- SQLite 状态库、WAL、迁移；
- 登录/改密/API token；
- 测试信号与本地文件源、编码参数编辑器、静态文字水印；
- 标准 HLS 发布映射；
- fMP4 切片输出（默认仍 MPEG-TS）、按需转码（无请求不占编码）、响度归一化、缩略图/雪碧图、启动前 ffprobe 源预检；
- 零参数一键安装，可选 systemd 托管或直接启停（`start.sh`/`stop.sh`/`status.sh`，非 root 可运行）；
- 系统页诊断（工具路径、转码能力、GPU 卡、诊断包）、频道 ID、转码日志级别可配；
- `/health`、`/metrics`、`/alert/check`、基础质量显示、主机资源采集；
- 安装/升级/回滚、`doctor`/`verify`；
- 数据保留：事件/质量 7 天、健康样本 3 天；频道数不限制。

**0.6.0 未包含（如实声明）**：LL-HLS 低延迟输出（当前 ffmpeg 无低延迟参数，选择时明确报不支持）；multi-pass 两遍编码为实验性、默认关闭，不作为可用能力提供。

**商用能力**（GPU 硬编、ABR 多码率、多输入切换、运行期 hooks、图片/多水印、root-compat/专用端口/CIDR、质量历史图表、故障快照、批量操作、兼容模式、RBAC/审计、加密流、集群/HA 等）以**商用插件**提供，不在标准版源码中。

## 标准版安装（一条命令）

当前版本安装包：`live-transcoder-0.6.0-linux-x86_64.tar.gz`（**277,071 字节 / 131 条目**，sha256 `87b0587c2fd72f7a5bf649cb6697491b5b8c269b56222f049f1c09aabac03d3b`）。下载后请先核对 sha256，再解包安装。

解包后执行（需要 root 安装服务与站点）：

```bash
sudo ./install/install.sh
```

零参数会从包目录推断子系统、前缀、端口与 PHP，依次做环境检查、部署、服务托管、站点片段与冒烟验证；非 root 会打印可复制的 `sudo` 命令，`--check`/`--dry-run` 可先预览。托管方式可选 `--supervisor systemd|systemd-user|none`（`none` 时用包内 `bin/start.sh`/`stop.sh` 启停）。

需要手动分步（`init-dirs` → `install-runtime` → `install-service` → `install-site`）时，按包内 `INSTALL.md` 的「手动安装」执行。

升级/回滚使用**新包里的** `upgrade.sh`（`--check`/`--rollback` 等），详见 `INSTALL.md`。

## 商用插件与激活

1. 标准版运行后，在后台「插件」页上传厂商发放的 `.tpkg`；
2. 核心验签并校验版本/哈希，安装后提示重启站点；
3. 重启后出现激活页，输入授权码完成激活，商用能力即可用。

插件包由厂商私有构建、按客户发放；插件与核心独立版本。卸载插件保留授权与插件配置。

## 许可

- 标准版源码以 **PolyForm Noncommercial License 1.0.0**（SPDX `PolyForm-Noncommercial-1.0.0`）提供，版权方为**北京雅视互动科技有限公司**，见根目录 `LICENSE`（已于 2026-12-10 经法务审核通过）。
- **source-available, not OSI open source**：源码可见、可非商业使用与修改，但**不是 OSI 认可的开源许可**。
- **商业使用需要单独的商业许可**，联系：**wangbo@tvata.com**。
- 商用插件为闭源商业许可，不与标准版同许可。

## 文档入口

- `docs/01-design.md`：架构、运行时、进程模型、数据模型与关键设计；
- `docs/02-tasks.md`：任务分解、里程碑与验收标准；
- `docs/03-ui-design.md`：管理台页面、状态与文案规则；
- `docs/04-functional-design.md`：功能清单与用户可见行为；
- `docs/11-editions.md`：版本矩阵、许可与分发口径（版本差异唯一准据）；
- `docs/AGENTS.md`：仓库约定、文件归属、测试入口；
- `09-operations.md`：监控与运维接入；
- `INSTALL.md`（包内）：安装、站点、升级/回滚；
- `CLA.md`：贡献流程（DCO + 再许可授权）。

商用授权专有文档与商用插件源码不在本仓；商用插件由厂商另行分发。

## 贡献与商标

- 外部贡献采用 **DCO sign-off + CLA 中的再许可授权**（允许项目方以社区/商业双许可分发），见 `CLA.md`。
- 项目名称、Logo 与商标不随代码许可授权；商用宣传需另行书面许可。

## 无担保

软件按 **AS IS** 提供，不提供任何明示或默示担保；在适用法律允许范围内，作者与项目方不对使用软件造成的任何损失承担责任。
