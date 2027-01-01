# 直播转码子系统任务分解

> 设计：[01-design.md](01-design.md) · UI：[03-ui-design.md](03-ui-design.md) · 功能：[04-functional-design.md](04-functional-design.md) · 版本与许可：[11-editions.md](11-editions.md)
> 原则：一条任务一个可验证结果；按本子系统契约实现，不复刻旧目录结构。

---

## Backlog（待讨论/未排期，2026-12-29 记录）

> **除 BL-10 已按用户 2026-12-30 要求完成代码+单测并进入 1.0.3（QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）外，其余条目仅记录用户改进意见与补充建议，不进入开发排期、不承诺版本**；详细方案、开放问题、风险与依赖见 [15-backlog-2026-12-29.md](15-backlog-2026-12-29.md)。待用户确认其余任务与优先级后再另开设计与排期。

| 编号 | 改进项 | 来源 | 建议优先级 | 状态 |
|---|---|---|---|---|
| BL-01 | 直播频道配置备份与恢复（含 BL-04 审计回滚、BL-05 范围/脱敏/加密/预检/定时） | 用户（2026-12-29 需求 1） | P1（高） | 待讨论/未排期，不开发 |
| BL-02 | 批量添加频道；通过分组批量修改/删除（含 BL-06 导入模板/分组标签/删除安全） | 用户（2026-12-29 需求 2） | P1（高） | 待讨论/未排期，不开发 |
| BL-03 | 直播 UDP 流网卡抓包监控 + 动态添加（含 BL-07 多播/指标/权限/开销/告警；先只读监控与发现后一键建频道，自动添加后置） | 用户（2026-12-29 需求 3） | P2（中） | 待讨论/未排期，不开发 |
| BL-04 | 配置变更审计与回滚 | 建议 | P2（中） | 待讨论/未排期，不开发 |
| BL-05 | 备份范围、脱敏/加密、导入预检与失败回滚、定时备份与保留 | 建议 | P1（随 BL-01） | 待讨论/未排期，不开发 |
| BL-06 | 批量导入模板、分组标签、分组级批处理、批量删除归档确认 | 建议 | P1/P2（随 BL-02） | 待讨论/未排期，不开发 |
| BL-07 | UDP 抓包监控细节：网卡/多播组/IGMP、指标口径、抓包权限、开销/存储/告警与安全边界 | 建议 | P2（随 BL-03） | 待讨论/未排期，不开发 |
| BL-08 | 其他可选建议：定时任务/维护窗口、告警通知（Webhook/邮件）、按频道流量与质量视图、API Token/角色权限细化、频道模板/克隆、批量配置差异对比 | 建议 | P3（低） | 待讨论/未排期，不开发 |
| BL-09 | 国际化/多语言支持（中英等多国语言模式；语言包/消息目录、语言切换与检测、服务端/前端/API 错误文案、日期数字格式、后台设置与用户偏好、文档/CLI/插件范围待确认） | 用户（2026-12-30 新需求） | P2（中） | 待讨论/未排期，不开发 |
| BL-10 | 系统 API：频道列表、API Key 管理与 API 文档（公开只读契约、多 Key 创建/范围/轮换/吊销、OpenAPI/文档站） | 用户（2026-12-30 新需求，列入下一步计划） | P1（高，已排期） | **已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待提交/tag 与测试系统部署验收**（2026-12-30，目标 1.0.3；设计见 01 §6.2.1–6.2.3、03 §5.8.3、04 §3.18、15 §11；页内表单、有效期 30/90/365 天下拉、scope 单选项、名称 1–60、有效 Key 不显示删除记录、轮换保留原有效期且已过期须提供新有效期、轮换确认后可填可选 1–3650 天新有效期（留空保留原值、已过期留空 422）、轮换超 50 有效 Key 422 `apikey.limit`、有效 API Key/兼容令牌访问 Key 管理接口 403、`state`/`observed_state` 含 `PENDING`、认证失败审计未实现（后续）） |

### 下一步计划（2026-12-30 用户新增；BL-10 已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项），待部署验证，其余待确认）

| 编号 | 计划项 | 用户要求 | 建议优先级 | 状态 |
|---|---|---|---|---|
| BL-10 | 设计并实现系统 API：频道列表、API Key 管理、API 文档 | 用户 2026-12-30：系统需要设计 API，提供频道列表、API Key 管理与 API 文档，并写入下一步计划 | P1（高） | 已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待提交/tag 与测试系统部署验收（2026-12-30，目标 1.0.3） |



---

## 进度快照（2026-12-06 校准）

> **校准原则**：以代码为准，按「已验证 / 未验证 / 未落地」逐项标注，不再使用「基本完成 / 大部分完成」等含糊表述。
> 证据：`src/bootstrap.php` 实际加载的类、`ControlServer::dispatch()`、`HttpKernel::handleApi()`、各功能文件；Linux 真实验证见 本地 Linux/WSL 验证记录（不随仓）。
> 本机 Windows 有 PHP 8.3.14 可跑 `tests/run.php`；涉及 ffmpeg/socket/进程的验收仍以 WSL（`本地验证环境`）记录为准。

| 里程碑 | 状态 | 已验证（有代码/函数证据） | 未落地 / 未验证 |
|---|---|---|---|
| M0 基线与骨架 | 部分落地 | 内核契约、插件注册、`ConfigLoader`/`Validator`、tvlist 解析、编码参数 `name@N`、能力探测（`CapabilityProbe`） | 〔未落地〕T0-05 v2026 行为基线快照；T0-07 能力清单落盘文件名与实现不符（设计 `ffmpeg-capabilities.json`，代码 `App::context()` 写 `capabilities.json`） |
| M1 任务运行时 MVP | 部分落地 | SQLite/WAL 迁移、Planner、Supervisor、reconcile、CLI、租约/fencing、Scheduler、**定期重启（`Supervisor::scheduledRestartDue/nextRestartAt`）**、控制面 13 action | 〔未落地〕T1-06 systemd unit；T1-09 三级并发上限与 priority 排队（仅 `maxSpawnPerCycle`）；T1-11 warnings/todos；6.3 中 `channel.*`/`source.*`/`profile.*`/`publish.*`/`query.*` action |
| M2 转码插件 | 部分落地 | 内嵌于 `Plugin/Transcode/Plugin.php`：多输入源池摘要、多输出、`encode-unit`/`per-output`、水印（含动态）、`mergeKey` 合并、GOP 跟随切片、预检、编码参数引用 | 〔未落地〕T2-05 ABR master playlist；T2-06 GPU 降级链（有参数无实际降级执行）；T2-13 矩阵测试、T2-14 v2026 diff 归零；T2-21/22 服务访问与 caddy-access；T2-24 Schema 驱动表单；T2-27 预览列表接口。DASH/更多容器仅设计，Linux 记录只验证 UDP→HLS |
| M3 自愈与稳定性 | 部分落地 | `HealthEngine` stall 采样与降级、`QualityEvaluator` 多方法质量（`793f952`）、`health_aggregates` 1m/1h、`incident_logs` 首尾快照、`QualityEngine`/`QualityProbe`（Linux 真实验证）、日志/预览/健康清理 | 〔未落地〕T3-02~09 源池切换/防抖/限定重写/孤儿回收；T3-01 探针仅文件 mtime（无 tcp/http/ffprobe 健康探针）；T3-11 tmpfs critical 强制保护 |
| M4 管理与部署 | 部分落地（2026-12-08 复核） | HTTP API（约 32 端点）、管理台 6 页、频道详情 11 tab、**用户名+密码登录与 CLI 改密**、配置 409 与 dry-run、T4-19/19b 展示层收敛、T4-20~23 兼容模式与改密页、**T4-24/25 测试信号与本地文件源（`c090973`）**、**T4-26~29 质量评估/历史/快照（`793f952`）**、**T4-31 频道 ID（`30b894f`）**、**T4-40/41/42 编码参数编辑器/文字水印/批量切换（`2c32eeb`）**、**T4-08/09 安装/升级/回滚（`shared/install/`）** | 〔未落地〕T4-32 发布 URL 用 ID（并入 T4-45 最小闭环已做，root-compat 未做）；批量操作；legacy 插件适配 |
| M5 监控与告警 | 最小可用 | `AlertEvaluator` 实时告警、`/metrics`、`/alerts`、`/alert/check`（200/503）、`/monitor` 最小页 | 〔未落地〕T5-00~03/06 `shared/monitor`、采样存储 `metrics_samples`/`alerts`、规则引擎、host/网络/GPU 采集、阈值持续时间、自检、历史曲线 |
| M6 P2 增强与双版本工程 | **已实现（0.6.0 已发布，2026-12-13）** | 插件骨架 `cbb3385`、双构建 `951f991`、能力目录与置灰 `db35d5f`、未注册管理路径 404 `dda4fd7`、发布包固化 edition `7d86899`、JS 置灰与标准版 7 天事件保留 `d28feb9`、商用插件测试拆分 `81a11df`、插件签名安装器与 CLI `1c7a52c`、插件管理页 `998e8e5`、插件包构建/标准版发行 `420a8c0`、0.5.1 修复 `0cb5cca`、0.5.2 FIX-3/4/5/6 + 升级同步 install/ `71a4323`、一键安装 `7c3593f` + 启停/supervisor `4af6d25` + 安装/租约修复 `d092269`、系统页 `797172e`/`42f82a9`/`e77bb5b`/`b2038a1`、频道 ID B 档 `254017b`、转码日志级别 `3dc8296`、shared 多子系统 `097342a`/`a508882`、源池 `581a08b`、fMP4/多遍/响度 `b443f0e`、T6-04 `3df2cde`、按需转码 `7d45184`、发版修复 `42a8ebe`；标准版 core **794** 项全绿（Chief WSL 实跑并复跑，2026-12-13）；0.6.0 已发布（tag `v0.6.0`，包 `277,071 字节/131 条目`） | 〔未落地〕LL-HLS（T6-01）；按客户端能力选档（T6-02，依赖多档输出，一期不做）；T6-08 公开仓库待推送 GitHub；T6-14/15。multi-pass 收敛、雪碧图周期、按需冷启动三条限制已随 0.6.1 发布修复（见下节） |
| 0.6.1 清限制与发版问题（已发布） | 已发布（2026-12-13，tag `v0.6.1`，包 `285,403 字节/133 条目`） | T6-18 multi-pass 收敛（`1189f4c`，20/20）、T6-19 雪碧图周期刷新（`1189f4c`）、T6-20 按需冷启动 404→2–4s 新列表（`1189f4c`）、T6-21 包内 `LICENSE`/`NOTICE`（`0bce15a`）、T6-22 隔离任务人工恢复（`9af1a53`）、T6-23 发布未发布语义（`9af1a53`）；core **832**（含 2 条许可部署断言） | 〔保留限制〕`503+Retry-After` 需站点片段参与，未做；multi-pass 默认关闭且仅文件型；雪碧图无间隔下限；按需首请求 404；LL-HLS 与按需选档未实现 |
| 0.6.2 变更（已发布） | 已发布（2026-12-17，tag `v0.6.2`，包 `307,581 字节/134 条目`） | 安装默认不装 systemd `0dcda6e`、HLS 过期切片删除与默认输出路径 `fe53b04`、周期兜底清理 `a2cbeef`、预览/雪碧图保留期 `b08145b`、启动快速起播 `5879e57`、tmpfs 存储配额与保护 `9396244`（T4-46 已实现）；core **944**（root 947，发版验收 24/24） | 〔保留限制〕tmpfs 不检查 inode、Linux `/proc/mounts`、95% 按 maxBytes 估算、保护仅任务行、`hls.initTime` 去 `append_list` |
| 0.6.3 UI 热修（已发布） | 已发布（2026-12-17，tag `v0.6.3`，包 `307,669 字节/134 条目`） | 服务访问一键发布按钮 click 监听改为 async `7593bf0`，修复 0.6.2 整份 `app.js` 语法错误导致管理台按钮全部失效；core **947**；发版验收：默认不装 systemd 新装 → `start.sh` → health 200、0.6.2→0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`、`node --check` 0.6.3 包通过/0.6.2 包失败 | 0.6.2 已被 0.6.3 取代；窄断言只防该模式，JS 语法检查拟加入发版验收与测试（B 批） |
| 0.7.0 发布（A+B+C+D，2026-12-20） | **已发布（2026-12-20，tag `v0.7.0`，包 `live-transcoder-0.7.0-linux-x86_64.tar.gz`，393,697 字节 / 141 条目，sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`，`MANIFEST files 119`）** | A 批 T4-85/86/89/90/91（`a245f77`）；B 批 T4-80~84（`2fef0f9`）；C 批 T4-87/88/98（`b373412`/`6726dbf`/`d6814de`/`a67586a` + W92 修复 + W103/W104 修复 `bd4481e`）；D 批 T4-77/78/79（`e1b1411`/`b4aa621`，T4-79 已验证（真实站点，W109），`b47f17d` 含 D1 凭据脱敏）；`b81eb2e` bin 可执行位；发版验收（WSL 独立前缀/站点端口 18795–18798，未动共享 8080/18100 与社区服务器）：全新安装 0.7.0（root、`--supervisor none`）rc=0、安装冒烟 `PASS=7 WARN=1 FAIL=0`、`start.sh` 后 health 200、`verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`；`--run-as` 非 root（tvata）新装 rc=0、verify 8/0/0、root 启停自动降权且进程/pid/日志/socket 属运行用户（W114 复验）；0.6.3→0.7.0 升级 `--check` `PASS=11 WARN=2 FAIL=0`、升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 WARN=0 FAIL=0`、再升级通过；systemd 模式在 11e4a02 包上 W112 验证（W114 未重复，R1 修复未改 systemd 分支）；**R1 修复 `58fd17a`**（W112 在 11e4a02 包发现：`--run-as` 非 root + 脚本启停时 root 跑 upgrade/rollback/start.sh 仍以 root 起 daemon、非 root status 误报 stopped rc=3、stop 删 pid 但进程继续；修 start.sh 自动降权、upgrade.sh svc_start/svc_stop 按前缀属主降权、status/stop 区分 EPERM/ESRCH、stop 无权限 rc=4 不删 pid；W114 用新包 `3ec0c508…` 复验 R1-a/b/c 与 root 回归通过）；测试 WSL **1201** / root **1212**（`58fd17a`，含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例） | 0.6.3 已被 0.7.0 取代；E/F 批（T4-92~94、T4-95~97）未实现；**已知边界**：回滚到 0.6.3 后前缀恢复旧 0.6.3 的 start.sh/status.sh/stop.sh，回滚后直接以 root 执行旧 `bin/start.sh` 仍按旧行为起 root 进程；用 0.7.0 的 upgrade.sh 启停/回滚则按运行用户降权（验收报告已记录，不修旧包） |
| 运行输出：完整命令 / 完整输出 / 输出记录设置（2026-12-18 调整） | 已发布（0.7.0，T4-77 `e1b1411` / T4-78 `b4aa621` / T4-79 W109，D1 修复 `b47f17d`） | 后端：trace 最高/默认 info、`log_ffmpeg_full` 默认开、频道级覆盖、原样全量输出、`task_runs` 记录 argv/exit_reason/log_level/log_full、`.cmd`、完整输出/退出原因/runs API、日志保留规则（WSL 1144/root 1148）；UI：高级模式「运行输出」tab、完整命令/完整输出查看下载、输出记录设置（最大程度记录/恢复继承）、异常退出原因面板、运行实例/日志/事件快捷入口、系统页 trace 与保存完整输出开关（WSL 1168/root 1172）；D1 `b47f17d`：带凭据输入源 URL 在只读展示统一脱敏，可编辑表单与后端 API 语义不变 | T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`；含无头 Edge 真实点击与 D1 复验）；0.7.0 最终发布（`58fd17a`，R1 修复）测试 WSL 1201 / root 1212（发布准备 `11e4a02` 时点 1197/1201） |
| 外部进程可见性与预期核对（高级模式；2026-12-18 新增） | 未实现（待排期） | — | T4-92~T4-94（见 01 §3.17、03 §5.4.2/§5.8.2、04 §3.9.1）；频道详情「进程」tab + 系统页「外部进程」总览；显示应有未运行/意外残留/按需短进程；核验开关/间隔；未实现前不显示入口 |
| 夜间通用重启与频道质量监控（2026-12-18 调整） | 未实现（待排期） | — | T4-95~T4-97（见 01 §3.15/§2.7.11、03 §5.4.3、04 §4.6）；默认开启全局夜间重启（04:00，错峰 30m）；频道可覆盖继承/关闭/1–24h 自定义间隔；频道可选质量监控（新增日志丢包/损坏与切片大小变化）；质量触发重启默认仅告警、可显式开启 |
| 内存优先输出与 tmpfs 初始化（输出存储/探测/清理） | 已发布（0.7.0，`2fef0f9`） | 输出级 `storage.mode=memory\|disk`、tmpfs 探测与 serviceRoot 初始化/重建、15s 兜底与 1s 热检查、`deleteThreshold` 内存默认 1、`preview.path` 与 tmpfs 预览 ≤30m、HLS flags（`temp_file`+`independent_segments`，可选 `program_date_time`）、快速创建内存默认与 `storageMode:"disk"` 回退、系统页探测卡与 `GET/POST /api/v1/system/tmpfs*`、`tvatask doctor`；WSL 1024 / root 1028（Chief 实跑，含 4 条真实 tmpfs 用例） | T4-80~T4-84（见 01 §2.7.12、03 §5.3/§5.8.1、04 §3.5/§3.13）；限制：`serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 本轮仅 config/env 可改，运行设置页编辑未实现；旧频道级 `storage.type=tmpfs` 沿用 0.6.2 目录/校验；0.6.3 包不含 B 批 |
| 快速配置与高级配置（频道创建分层、描述字段） | 已发布（0.7.0，`a245f77`） | 新建默认 5 项 + 自动补默认 + 展开高级配置带入；编辑顶部基础字段（改描述不重启、不重置高级配置）；`#description`；`POST /api/v1/channels` 快速载荷、`PATCH /api/v1/channels/{name}/basic`；WSL core 987 / root 991（Chief 实跑） | T4-85~T4-86（见 01 §2.6.4、03 §5.3.1、04 §4.1）；快速创建输出存储内存盘优先已随 T4-81 实现（随 0.7.0 发布，`2fef0f9`）：有推荐 tmpfs 时默认 memory，无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<id>` |
| 服务访问缺省路径与存储根映射（根 URL / 额外前缀 / 内存盘根；含 T4-98 默认输出跟随与目录归属提示） | **已验证（真实站点，W105，2026-12-20，`bd4481e`）** | 前缀→存储根映射（defaultPath/root/aliases/port）、发布状态三态、专用流端口（publish.port）、follow/custom 输出路径（pathMode）、`service_access` 元数据（含 effectiveMaxBytes/derivedMaxBytes）、目录归属/类型实时提示与 `path-check`、映射变更受影响列表区分 follow/custom；W105 在干净 worktree `bd4481e` 打临时包 + 独立真实 FrankenPHP 站点 18791/18792 复测，T4-88/T4-98 全部通过（见 02 顶部 2026-12-20 说明） | T4-87~T4-88、T4-98（见 01 §2.9、03 §5.6、04 §3.6）；限制：旧 publish.mode=dedicated-port 不自动转 publish.port（旧 entry 保留）；新映射入口默认 intranet；旧频道无 pathMode 不迁移；storageMode=disk 回退 custom；service_access 只覆盖 HLS/DASH；旧 per-entry 发布不更新 mapping_state |
| 简单服务模式/高级模式与频道详情基本视图（切片/缓存/更新/更新历史） | 已发布（0.7.0，`a245f77`） | 默认简单模式（浏览器记住偏好，只改呈现）、列表基础列、详情按 切片情况→缓存大小→更新情况→更新历史记录 展示、`stream_update_history`（24h/500 条）、`service-summary`/`update-history` 接口；WSL core 987 / root 991（Chief 实跑） | T4-89~T4-91（见 01 §2.6.3、03 §5.2/§5.4、04 §3.1/§4.1）；**运行输出 T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109）**；简单模式经「高级信息」可进入「运行输出」与原日志/运行实例页 |
| 频道操作按钮调整（列表 ≤3 按钮、编辑移入详情、简单模式详情头部删除、删除确认流程；2026-12-24 用户确认） | 已实现（代码+单测）；真实运行/浏览器未验证 | 证据：`View.php:3009/427/1080`、`app.js:381/600`、`ControlServer.php:597`、`ProcessBackend.php:77`、`Supervisor.php:391`、`tests/run.php:9028-9068`；删除只清内存盘输出目录与源池，磁盘/自定义输出目录与发布入口不逐条删除；未提交 | 见 03 §5.2.1/§5.4、04 §3.1/§4.8、01 §2.6.3；列表行操作最多 3 个（停止、重启或重试、详情；重试覆盖重启时不显示重启）；编辑只在详情；删除只在详情头部（简单/高级均显示）；确认对话框需输入频道名并展示实例数/PID/归档目标/清理范围，有实例未停止时返回 409、配置保留可重试；全量验收与真实运行/浏览器走查待 QA 补证 |
| 完整日志下载与日志级别下限（2026-12-24） | 已实现（代码+单测）；真实运行/浏览器未验证 | `Plugin.php:1706/1727`：完整输出开启时有效级别下限 `info`（error/warning 自动提升）；下载/分块接口返回原文件全文；`tests/run.php:3568-3600`（级别下限）与 `:6329-6348`（158,890 字节原日志全文下载）通过；`node --check app.js` 与 6 个改动 PHP 文件 `token_get_all` 通过；全量测试在实现方临时副本 1176 passed/18 failed，18 项均为环境问题（缺标准 PHP/ffmpeg、tmpfs 夹具不可写等） | 旧运行已生成的小日志不追溯变大，新运行/重启后生效；预览等辅助任务固定 error 级，其异常日志仍可能很小；未做真实浏览器/真实 ffmpeg 运行验证；未提交、未推送 |
| 新建频道默认切片 10s（显式配置优先；2026-12-24 用户要求） | 已实现（代码+单测）；真实运行/浏览器未验证 | 快速创建/输出回退默认/表单预填/StreamSummary/CleanupManager/app.js 默认值统一 10s；已有频道/用户显式 `segment` 保持不变、不被默认覆盖；测试含默认值与显式配置优先断言（实现方复跑待回填） | 见 03 §5.3.1、04 §3.1/§4.1、01 §2.6.2/§2.6.4；默认值仅用于未显式设置时；列表仍 6；待真实运行/浏览器验证 |
| 频道名规则提示/tvlist 加载校验/描述位于频道名下方（2026-12-24 用户要求） | 已实现（代码+单测）；真实运行/浏览器未验证 | `ChannelName.php:12`；`ConfigLoader.php:11-24` 拒绝非法文件名；`ChannelName::tvlistFiles()` 过滤跳过；`View.php:600/867` 规则提示、`app.js:239/287/2212` 提交前校验；描述顺序 `View.php:601/868/2193`，详情 `View.php:1064` + `.detail-desc`；测试 `tests/run.php:2238/2258/2276/6489/9287/9307/9361/9487` 通过；全量临时副本 1194 passed / 22 failed（均为环境/时序问题） | 见 03 §5.3.1/§5.3.2/§5.4、04 §3.1/§4.1、01 §2.6.4/§4.5；描述 ≤200 字；真实浏览器/ffmpeg 未验证；未提交 |
| 新建频道默认自动发布与频道级发布策略（2026-12-25 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 01 §2.9、03 §5.3.1/§5.3.2/§5.4/§5.6、04 §3.1/§3.6/§4.1/§4.2：频道级 `publish.policy=auto|none`（默认 `auto`）；简单/快速创建不显示发布路径与策略，默认自动发布并跟随服务访问缺省设置；高级模式可改发布路径（follow/custom）并选「仅处理，不发布」；新建（两种模式）保存成功后自动创建/更新发布入口并应用；发布失败保留频道、标未发布/失败并给原因与「重试发布」；编辑涉及发布路径且策略为 auto 时自动重新应用，`none` 不动映射；发布入口仍统一由服务访问页管理并标来源（自动发布/手动）；删除频道自动移除入口并重新应用（变更）；「已发布」仅代表映射已应用，URL 可访问还要求频道启动并产出切片；存量频道升级不批量补发布。验收：保存后自动创建入口并 apply、失败场景可重试、仅处理不发布不建映射、删除后旧地址失效、显式路径修改触发重新发布；需真实站点 + 浏览器走查 |
| 总览主机资源 Netdata 风格曲线（2026-12-28 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 01 §7.2/§7.3/§7.8、03 §5.1/§5.7、04 §3.10：总览 KPI 下方/频道概览上方新增「主机资源」区（CPU/内存/网络/GPU 历史曲线）；daemon 默认每 2s 采样写 SQLite `host_metrics_samples`，保留 24h、行数上限与周期清理；只读 `GET /api/v1/host/metrics?range=5m\|30m\|1h\|6h\|24h`（默认 30 分钟），服务端降采样每序列 ≤720 点；页面自动刷新 3s、隐藏暂停、范围切换只重取该区；每卡显示当前/峰值/均值/最近采样/状态色（阈值 80% 高负载）；网络排除 lo 聚合、链路速率可读时显示占链路百分比否则注明；GPU 不可用时明确显示未检测到 GPU 及原因，不伪造 0；daemon 停止显示采样停止并断开曲线；只读接口沿用登录/Token 鉴权，不新增写接口，采样不阻塞频道调度，不引入外部 CDN/框架。验收：真实主机总览曲线、范围切换、tooltip、断档、采样停止、无 GPU 空态、24h 留存清理、鉴权与最小开销；真实浏览器/主机走查 |
| 新建频道默认启用并自动启动（2026-12-28 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 01 §2.6.4/§2.9、03 §5.3.1/§5.3.2/§5.4/§5.9、04 §3.1/§4.1/§4.2：简单/快速配置与高级配置新建默认 `enabled=true` 并自动启动（`desired_state=on` + reconcile），无需手动启动/重启；简单模式不提供启用/停用项，高级模式可显式选停用（只创建不启动）；启动失败不回滚已保存配置，给原因与「重试启动」；自动发布与自动启动为独立步骤（建议先发布映射再触发启动），失败分别反馈、互不阻塞；已有频道编辑/保存不改写 `enabled`/`desired_state`，管理员手工停止意图不被覆盖；自动启动仅新建触发一次；Legacy 新增模板同步默认启用并自动启动，raw tvlist 显式 `#enabled false` 例外；频道生成工具草稿仍停用。验收：快速/高级新建后任务被拉起并可运行；显式停用不启动；已有频道停用意图保持；创建响应含启动状态/失败原因与重试；编辑已有频道不自动启动；真实 daemon + 浏览器走查 |
| 总览主机图卡「连接中…」与紧凑布局修复（2026-12-28 用户反馈） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 03 §2「静态资源版本化」、§5.1 图卡布局/空异常态、`04` 验收项：`app.js`/`app.css` 所有引用加版本参数（filemtime/内容哈希，layout/登录页一致）、HTML 不缓存；图卡默认 2 列（2×2 两行，宽屏同样 2 列）、窄屏（<760px）1 列、gap 10px、图表高 96–110px（当前约 100px）、卡片紧凑；保留时间范围/刷新/hover/空态/无 GPU 与 ≥80% 高亮；首次加载占位与失败文案不长期停「连接中…」。验收：部署后旧浏览器缓存场景强制刷新后图卡加载；2 列（2×2）与窄屏视觉/ tooltip；不再断言 4 列/1279 断点；静态断言资源版本参数与 CSS 断点/高度；真实浏览器走查 |
| 服务访问协议与访问控制（2026-12-28 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 01 §2.9、03 §5.6、04 §3.6：18100(HTTP)/18443(HTTPS) 双管理端口提供同站点（18443 的 /admin 等不再 404）；取消独立流端口 publish.port；服务访问删除证书管理（publish.tls/证书模式/ACME/HSTS/tls-check 移除，默认自签证书由管理员维护）；publish.protocol=http|https|both（仅流路径，拒绝协议返回 403、无跳转；旧 allow/redirect/https_only 兼容映射）；publish.access.stream 与 publish.access.admin 两类全局 IP/CIDR allow/deny 列表（allow 空=全部允许、allow 非空仅 allow 内来源、deny 优先；两端口生效、互不影响；默认 allow 空；本机回环与 /health 豁免；历史 per-entry intranet/custom 例外保留不放宽）；协议/ACL/全局设置应用与失败回滚。简单模式新建频道默认自动启用启动+自动发布+默认流访问放行；取消发布（policy=none）与按频道访问限制为高级配置例外。验收：双端口管理面可达、流/管理 ACL、协议三选一、独立流端口移除、默认流程即时可访问、历史例外不放宽、回滚；待确认流 ACL 粒度（全局/每频道）与默认策略。 |
| 默认发布静态根映射（2026-12-28 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录回填） | — | 见 01 §2.9、03 §5.6、04 §3.6：默认路径/默认发布根由 Caddy 固定静态映射稳定视图根 `<viewRoot>`，`<viewRoot>/<channel_id>` 符号链接指向实际输出目录，URL 自动命中；默认组新增/删除/启停/发布/取消发布只更新视图链接，不重写站点片段、不 reload；默认根使用全局流访问控制（默认 allow 空=全部允许），不直接映射内存物理根；policy=none/抑制/未发布/删除立即移除链接；例外（自定义输出目录/根、额外前缀/别名、旧 live-path、历史 per-entry intranet/custom 或高级按频道访问限制）仍走受管片段并需应用/重载；管理面 /admin、/admin/api、/assets 不被静态根吞掉（两端口均为管理端口同站点）；HTTP/HTTPS 使用同一视图根与相同流访问控制；默认频道发布无需应用即时生效；全局/例外变更仍保存→应用并失败回滚；重建静态视图（不 reload）；首升级迁移与回退；服务访问页提供方式标签/重建视图。验收：默认频道新增不重启即时可访问、取消/删除立即不可访问、例外可配置、ACL 不绕过、管理面不受影响、迁移回滚/孤儿清理。 |
| 服务访问页 4 标签页与访问控制多行输入（2026-12-29 用户要求） | 已实现/已发布（2026-12-29；真实站点验收待部署记录） | — | 见 03 §5.6、04 §3.6：服务访问拆为发布入口/缺省路径与存储根/访问控制与协议/访问测试 4 个标签（默认发布入口；**URL hash `#entries/#paths/#access/#test` + JS 切换**，无/无效 hash 回退 entries，不使用 `?tab=`；无 JS 时 4 个面板同时渲染可见可读、无需点击切换；JS 切换不丢输入、不重载；保存/应用成功 reload 后 hash 保留使停留原标签；保留现有表单 id/data-action/payload）；`paths`/`access` 各有可见提示元素（`#publish-settings-hint`/`#publish-access-hint`），JS 的 `setPublishHint` 同时写入两处，**access 标签保存非法 ACL 的错误必须在当前标签可见、不静默**（QA 2026-12-29 复核修复，已实现）；`paths`/`access` 保存按钮共用全量 payload 会一并保存另一标签未保存修改，界面需提示；流/管理 ACL 的 4 个 allow/deny 为多行 textarea（每行一个 IP/CIDR、也支持逗号/空白、空行忽略、非法行定位、保存仍数组；空 allow=全部允许、deny 优先），入口编辑弹窗/访问测试列表同步多行（入口弹窗/访问测试仍仅 IPv4，既有范围）；窄屏与可访问性；不改变发布控制/双管理端口/无证书管理/默认静态根语义。验收：4 标签存在且面板对应、默认/hash 切换、无 JS 全量可见、保存后停留、access 标签错误提示可见、保存 payload 正确、多行解析多项、窄屏、node --check 与 tests/run.php；需真实浏览器走查 |
| 1.0.0 发布（2026-12-29） | **已发布（2026-12-29，tag `v1.0.0`，已推送 origin）；线上部署/真实站点验收待回填记录** | 版本号 1.0.0；CHANGELOG 1.0.0 已发布条目（含包校验 463,851 字节 / 148 条目 / 127 文件 / 21 目录，sha256 `0f1fd679ef3299c76c7fd1789e1e56860184ecc5ce58627eb55b763701d39532`，VERSION 1.0.0、MANIFEST version 1.0.0 / edition standard，目标机暂存 `/home/stream/tva2026/releases/1.0.0/`）；docs/AGENTS 顶部摘要更新为 1.0.0 已发布；核心测试 1297 passed / 12 failed（已知环境/时序项，w47 高负载时序波动待发布机复核）；tabs+多行 ACL 已实现并通过 QA 复核；发布包权限无 0600；GitHub Release 页面与线上部署/真实站点验收待完成并回填部署记录 | 见 CHANGELOG.md、docs/AGENTS.md 顶部、02 进度快照与 03/04 2026-12-29 条目 |
| 1.0.1 发布（2026-12-29） | **已发布（2026-12-29，tag `v1.0.1`）** | 移除社区核心商用能力置灰（删除 `CapabilityCatalog`/`CapabilityProviderInterface`；`ExtensionRegistry` 移除 `capabilities()`/`capabilityStates()`；`HttpKernel` 不再传 `caps`；`View` 删除 `capAttr/capLock/capBadge`、`data-caps`、侧栏兼容占位、编辑页锁定卡片、`quality_history`/`publish_modes` 的 `data-cap`；系统页改中性版本说明；频道列表批量切换版本入口链接 `/profiles`；`app.js` 移除 `capLocked`/锁定 IIFE/商用版文案，仅保留机器能力 `absent` 禁用；`app.css` 移除 `cap-*`）；发布包 `live-transcoder-1.0.1-linux-x86_64.tar.gz` 460,208 字节 / 146 条目 / 125 文件 / 21 目录，sha256 `084c6a9a40dc44b71d06363c0f2c7d692fbf3d1499583c3a8b64b365f0362aea`，`VERSION=1.0.1`、`MANIFEST version: 1.0.1 / edition: standard`，`bin/` 8 文件 0755，无 `plugins/`/密钥；测试口径见 CHANGELOG `[1.0.1]`（本机沙箱 1313 passed / 9 failed，已知环境项；待带 `/dev/shm` 与正常 rename 的环境复跑确认全绿）；`src`/`public` 置灰 grep 为 0；`node --check` 与 `git diff --check` 通过 | 见 CHANGELOG `[1.0.1]`、docs/AGENTS 顶部与 §0、docs/11-editions §5、README；1.0.0 仍含置灰，历史保留 |
| 1.0.2 发布（2026-12-29） | **已发布（2026-12-29，tag `v1.0.2`，已提交并推送）；线上部署/真实站点验收待回填** | 移除社区版插件管理 UI（删除 `View::plugins()`、`handlePluginUpload()`、`/admin/plugins` 页面与 `/plugins/install`、`/plugins/remove` 路由，`/admin/plugins` 返回 404）；**保留** `ExtensionRegistry`/`PluginTrust`/`PluginInstaller`/插件加载与自动加载、中间件/页面/动作/健康扩展、`config/plugins.php`、enterprise 构建及插件注册页面（如 premium `/license`）；`bin/tva-plugin` CLI 保留；**系统页版本卡改为中性版本信息**（标题「版本」、仅显示版本号，移除 `社区版/企业版` edition 标签与「核心功能全部开放，无需额外插件解锁。」；已实现，`View.php:1443-1447`）；分工口径：社区版包含全部直播流管理功能，商用版仅保留授权管理、集群管理（多服务器）与更多模块集成；**发布包**：`live-transcoder-1.0.2-linux-x86_64.tar.gz` 458,929 字节 / 146 条目 / 125 文件 / 21 目录，sha256 `aa3c469aac3589449d0b7ac80ae65d71b008e364d200b38a2c0feee1cb00780a`，`VERSION=1.0.2`、`MANIFEST version: 1.0.2 / edition: standard`；**测试口径** 1314 passed / 13 failed（已知环境项；5 条插件移除断言 PASS；系统页中性版本断言已更新）；待提交并打 tag `v1.0.2`、推送并部署测试系统（当前 1.0.0） | 见 CHANGELOG `[1.0.2]`、docs/11-editions §5/§6 T6-13、03 §5.11、docs/AGENTS §0 |
| 系统 API：频道列表、API Key 管理与 API 文档（BL-10，2026-12-30 用户要求） | 已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待提交/tag 与测试系统部署验收（目标 1.0.3） | — | 见 01 §6.2.1–6.2.3、03 §5.8.3、04 §3.18、15 §11、CHANGELOG [1.0.3]：`/admin/api/v1` 为准（`/api/v1` 兼容）；`GET /admin/api/v1/channels` 保持旧响应，新增 `view=summary` 稳定投影与分页筛选（limit 默认 50/最大 200、offset、q、state、publish，按 name 稳定升序，返回 `{channels,total,limit,offset}`；字段 `name`/`channel_id`/`description`/`enabled`/`desired_state`/`observed_state`/`publish{status,url,urls}`/`updated_at` ISO 8601 UTC；`state`/`observed_state` 含 `PENDING`；不暴露 argv/路径/日志/事件/凭据）；API Key scope `channels:read` 仅可只读频道列表（强制 summary）与 OpenAPI 元数据，其余接口 403、写接口不支持，有效 API Key/兼容令牌访问 Key 管理接口 403（未登录/无效凭据 401），legacy 令牌/管理员会话保持完整响应；`/system/api`（导航「API 与集成」，仅管理员会话 + CSRF）为页内表单（非弹窗）：名称 1–60、权限范围单选项 `<select>`、有效期 30/90/365 天或永不过期下拉（API 另支持 `expires_at`）；多 Key 创建/列表（名称/ID、前缀、范围、创建/最近使用/有效期、状态）/轮换（旧立即失效；确认后可选填 1–3650 天新有效期，留空保留原 `expires_at`；已过期留空 422 `apikey.expiry_invalid`、填写新天数可成功；轮换使有效 Key 超 50 返回 422 `apikey.limit`）/吊销/过期；有效 Key 仅轮换/吊销，已过期可轮换/吊销/删除记录，已吊销可删除记录（有效 Key 不显示删除记录；`DELETE` API 允许任意记录）；一次性明文在页面结果区显示（复制/「我已保存，刷新列表」），仅存 SHA-256 哈希；兼容令牌只读卡片继续有效；内置中文 API 文档 + `GET /admin/api/v1/openapi.json`；审计不含明文（仅 `apikey.*` 管理动作；**认证失败 401/403 未写审计，后续优化**）；管理 ACL 不绕过。OpenAPI 补 `X-API-Token`（apiKey in header）/管理员 Cookie 兼容说明，channels schema 明确 summary 契约，`PENDING` enum。验收：Key 生命周期（含轮换有效期/上限 50/删除记录范围）、401 `unauthorized`/403 `forbidden`/409 `apikey.revoked`/422、`state=PENDING` 过滤、分页筛选、旧令牌兼容、文档/OpenAPI 一致、无密钥泄漏；**QA 复测通过**（1384 passed / 7 failed 已知环境项，全部 BL-10 断言 PASS；首轮 FAIL 闭合：state PENDING、有效 API Key 管理接口 403、轮换上限、过期轮换 UI、审计口径、OpenAPI 契约）；**干净包**：`live-transcoder-1.0.3-linux-x86_64.tar.gz`，476,995 字节 / 148 条目 / 127 文件 / 21 目录，sha256 `1007bbf1f2f39f6d2af05fc6f5d5191558a7a16262673f84ff35819c09d7826b`（VERSION 1.0.3，新文件 ApiKey.php/ApiOpenApi.php 已含）；真实测试系统部署与浏览器走查待做。 |
| 频道预览播放与预览图修复（2026-12-31 用户要求） | 已发布（commit cf462d8c、tag v1.0.4，已推送）并已部署测试系统（1.0.4，部署验收 PASS，退出码 0；daemon PID 3734979）；QA 复测 1405 passed / 11 failed（环境/时序项；预览断言 24 条 PASS）；登录后真实浏览器播放待验收 | — | 见 01 §6.2.4、03 §5.4.4、04 §3.19、CHANGELOG [1.0.4]：简单模式详情在「状态与操作」之后新增「预览」卡片（第 2 张、首屏可见，6 张缩略图），含真实 HLS 播放器（原生 HLS 优先，否则懒加载随包本地 `hls.js 1.5.17` `public/assets/vendor/hls.light.min.js` 296,474 字节、`hls.LICENSE`、Apache-2.0、`NOTICE` 已登记、无外部 CDN）；高级「预览」tab 同样真实播放（12 张图）并保留 HLS 摘要/输出信息；管理面只读代理 `GET/HEAD /admin/api/v1/channels/{name}/preview/{file}` 与 `preview-image/{file}`（未登录 401、兼容令牌/API Key 403；仅管理员会话 Cookie + 管理 ACL；安全相对路径单 basename 或 1–4 层安全子目录支持 ABR、扩展名白名单 m3u8/ts/m4s/mp4/aac 与 jpg/jpeg/png/webp、真实路径边界、拒绝符号链接越界、不列目录/不跨频道；`no-store`/`nosniff`/Content-Type/Content-Length 流式与 HEAD；`publish.policy=none`/未发布/停止频道管理员仍可预览且不改公开策略；停止/未运行显示状态提示）；预览 HLS 输出目录优先主任务 `output_target`、其次配置首个 HLS 输出 `path`（入口 playlist.m3u8，ABR/旧目录回落 master.m3u8）；预览图目录解析修复（`preview.path` / `<media>/preview/<channel_id>` / HLS 输出 `preview/` / 旧 `<media>/<name>/preview` 只读回落，webp 支持）；QA 复测 1405/11（环境/时序项；预览断言 24 条 PASS）；发布包已构建校验并上传暂存（576,492 字节 / 151 条目，sha256 fe7922b5…b8d50f）；已知限制：预览流不支持 Range/206（Safari fMP4 Range 未验证）、streamPreviewFile 未调用 session_write_close 持会话锁（单管理员影响有限）、ABR 残留旧 playlist.m3u8 时优先它、previewsPayload 仍返回绝对 path（仅管理员会话/兼容令牌可见、页面不展示）；已发布（commit cf462d8c、tag v1.0.4）并部署测试系统（2026-12-31，RESULT PASS，退出码 0；daemon PID 3734979，VERSION=1.0.4；备份 releases/1.0.4/backup-20261231-133443）；部署验收：hls.js 资源 HTTP/HTTPS 200 且哈希一致，预览流/预览图未登录 401、legacy token 403，afc1 200、Aodhd 回环 200/接口来源 403，片段/Caddy PID/publish.json/config/afc/Aodhd tvlist/静态视图未变、未调用 apply_mapping、未重载 Caddy，OpenAPI 1.0.4、api_keys 0 行、主机曲线正常；待登录后真实浏览器播放/预览图、HEAD/Range/并发/大文件与真实 ABR 双档验收 |


**后续测试环境加固（1.0.4 后跟进，不阻塞 1.0.4 发布）**：1.0.4 开发自测 1409 passed / 7 failed、QA 复测 1405 passed / 11 failed（多出 t303 时序 4 项；总断言 1416），均为环境/时序问题，与预览改动无关；本次发布不修产品代码，后续测试环境加固建议：

- **t303 退避/隔离/半开重试 4 项**：测试只循环 10 次、每次 sleep 200ms 等待 5 次失败进入 QUARANTINED，高负载下可能未等到；建议改用轮询等待或注入时钟，避免固定短睡眠。
- **plugin 目录 rename 2 项**：临时插件目录 rename 未成功（环境/目录重命名限制）；建议测试启动时检测目录 rename 能力，或在不可 rename 的环境改用独立临时目录/跳过并明确标记 WARN。
- **w74 history 2 项**：`mtime`/`time()` 秒级精度与连续 collect 的时序敏感；建议使用显式时间戳或去抖/注入时钟，避免依赖真实时钟秒级跳变。
- **w77 /dev/shm 2 项 + 写入异常 1 项**：沙箱 `/dev/shm` 实测不可写（Permission denied），异常后后续用例未执行；建议 `/dev/shm` 不可写时跳过相关用例，或改用可写临时目录/显式检测并报告 SKIP（WARN），避免异常中断测试套件。


**测试计数**：公开树 `tests/run.php`（标准版）**0.7.0 发布验收（`58fd17a`，R1 修复）1201 passed / 0 failed**，root 下含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例 **1212**（2026-12-20，`/usr/local/php84/bin/php` 实跑，`node --check public/assets/app.js` 通过）；历史：A 批 987 / root 991、B 批 1024 / root 1028、C 批 `a67586a` 时点 1076 / root 1080、T4-77 `e1b1411` 1144 / root 1148、T4-78 `b4aa621` 1168 / root 1172、W104 修复 `bd4481e` 1181 / root 1185、T4-79 D1 修复 `b47f17d` 1197 / root 1201、0.7.0 发布准备 `11e4a02` 1197 / root 1201 → **R1 修复 `58fd17a` 1201 / root 1212（0.7.0 最终）**。最新已发布 **0.7.0 core 1201 / root 1212**（2026-12-20；`58fd17a` 实测，安装与升级/回滚验收见上）；上一版 0.6.3 core **947**（WSL 默认用户，root 未单独跑），已被 0.7.0 取代；0.6.2 发版 **944**，root **947**（2026-12-17，发版验收 24/24；Chief 在 WSL 实跑）；**C 批 T4-88/T4-98 真实站点验收已通过（W105，2026-12-20，`bd4481e`）**；**T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`；含浏览器点击走查与 D1 凭据脱敏复验）**。商用插件测试在私有仓，不随公开仓、不计入本数。**发布口径以 `CHANGELOG.md` 与发布说明为准**：0.6.1 已发布基线 **832**（Chief 在 WSL 实跑，24/24 项）；0.6.0 已发布基线 **794**（Chief WSL 实跑并复跑）；0.5.2 时 538、0.5.1 时 535、0.5.0 时 530、0.4.0 时 520、0.3.1 发布时 605。**0.6.x 期间中间态**：频道 ID B 档后 630 → 转码日志级别后 642 → 701 → 707 → 730 → 743 → 786 → **794（0.6.0 发版）** → 812（0.6.1 中间态）→ 830（隔离恢复与发布语义后）→ **832（0.6.1 发版验收）**，中间值不作为发布口径。历史基线 308 → 批次 1/2/3/4/5/6 与 T4-50b 分别 +9/+14/+20/+14/+17/+23/+7 → **427（T4-50b 后 / fix 批次前）** → `c6cdf0e`（T4-55/56/61）+6 → 433 → `7db52cd` +1 → 434 → `6c9fe79` +7 → 441 → `0183c74` +9 → 450 → `5f8917a` +3 → 453 → `43ae6a2` +8 → 461 → `5872108` +2 → 463 → `0b841c2` +6 → 469 → `93c46ac`/`a5a6707` +4 → 473 → `3b24b9b` +2 → 475 → `8a66f80` +1 → 476 → `53ed74b` +21 → 497 → `bf457de` +3 → 500 → 授权相关批次 +100 → 600 → 0.3.0（`d490345`/`86157fe`）→ **605（0.3.1 发布）** → Phase 1 +10 → **615** → Phase 1.5 +2 → 617 → 拆分后 520 → 0.5.0 +10 → 530 → 0.5.1 +5 → 535 → 0.5.2 +3 → 538 → 0.6.0 安装 +1 → 539 → 系统页（`797172e`/`42f82a9`/`e77bb5b`/`b2038a1`）→ **573** → 频道 ID（`254017b`）+57 → **630** → 转码日志级别（`3dc8296`）+12 → **642** → 0.6.0 功能补齐（`581a08b`/`b443f0e`/`3df2cde`/`7d45184` 等）→ 701 → 707 → 730 → 743 → **786（0.6.0 中间态）** → **794（0.6.0 发版验收，Chief WSL 实跑并复跑）** → 0.6.1 三项修复（`1189f4c`）+18 → **812（三项限制后）** → 隔离人工恢复与发布未发布语义（`9af1a53`）+18 → **830** → 包内许可随安装部署（`e7455e4`）+2 → **832（0.6.1 发版验收）** → 0.6.2 改动（`0dcda6e`/`fe53b04`/`a2cbeef`/`b08145b`/`5879e57`/`9396244`）→ **944（0.6.2 发版验收；root 947）** → **947（0.6.3 发版验收）** → **987（A 批 `a245f77`，0.7.0 前中间态；root 991）** → **1024（B 批 `2fef0f9`，0.7.0 前中间态；root 1028）** → **1076（C 批 `b373412`/`6726dbf`/`d6814de`/`a67586a`，0.7.0 前中间态；root 1080）** → **1144（T4-77 `e1b1411`；root 1148）** → **1168（T4-78 `b4aa621`；root 1172）** → **1181（`bd4481e`；root 1185；包含 W104 复测修复与 R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6）** → **1197（`b47f17d`，T4-79 D1 脱敏修复；root 1201）** → **1197（`11e4a02`，0.7.0 发布准备；root 1201）** → **1201（`58fd17a`，R1 修复；root 1212；0.7.0 最终）**。
> **环境限制（非产品缺陷）**：**Windows 不作为验收环境**；本机 Windows PHP 8.3.14 跑到 T4-71 门禁测试段（`tests/run.php` 约 3278–3330 行）会挂起、需手工结束，验收一律以 Linux/WSL 为准。此条不影响任何任务状态。

**2026-12-20 复测与验收（W103/W104/W105）**：W104 修复（提交 `bd4481e`）——R1 保存/删除/应用单个发布入口不再清掉 settings 映射 URL；R2 发布 finalize 与 defer 使用同源 entries，`cleanupRules` 只删当前片段不再引用的 access 规则、`mapping_state.groups` 反映真实映射数（含 P2-6）；R3 孤儿回收只针对 ffmpeg/`tva-sprite` 转码子进程，排除 `tva-publish-finalize`/`tva-plugin`/`tvatask` 控制面辅助进程；P1-4a follow 输出单入口发布解析 follow target；P1-4b 改根后运行中 follow 进程按 `spec_hash` 变化滚动重启一次；P1-5 旧 `outputs[].publish.*`、旧 `/live/<id>.m3u8` 别名与旧 root-compat/live-path 条目兼容，dedicated-port 保持旧语义；`b81eb2e` 将 `bin/` 可执行文件在 git 中设为 100755。**W105（2026-12-20，干净 worktree `bd4481e` + 独立真实 FrankenPHP 站点 18791/18792）**：R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 与 T4-78 UI 冒烟全部通过；T4-88/T4-98 真实站点验收通过（可标已验证，真实站点 W105）；临时包安装 `PASS=7 WARN=1 FAIL=0`；T4-79 完整验收/浏览器点击走查在该时点尚未完成（后续 W109 已完成，见下段）。

**2026-12-20 T4-79 真实站点验收（W109）与 D1 修复（`b47f17d`）**：D1——带凭据输入源 URL 在只读展示统一脱敏（`RunOutput::sanitizeText` 复用 `IncidentRecorder::sanitize`；覆盖频道列表文本/title/data-search、总览紧凑行、详情头部、输入源 tab、服务访问页与内嵌 `publish-init` JSON、事件/计划错误/告警、转码与配置诊断 argv、源池 URL、兼容模式列表），可编辑表单（新建/编辑页、配置 tab 快速修改与原始配置文本域、legacy 编辑表单）与后端 API 语义不变、仍回显/返回原始值（编辑能力所需，属有意设计），磁盘原始实例日志按设计保留原文。**W109（2026-12-20，干净 worktree `b47f17d` + 独立真实 FrankenPHP 站点 18791/18792 + 真实 daemon/ffmpeg 出流 + Windows 无头 Edge 159 真实点击）**：D1 修复通过、无新缺陷；T4-79 全量验收（运行列表/切换、完整命令与复制、分块完整输出与下载、输出记录设置与恢复继承、最大程度记录 full+trace、异常退出原因面板与快捷入口、简单模式「高级信息」入口、历史/清理/非完整记录说明）通过；T4-79 可标「已验证（真实站点，W109，`b47f17d`）」。测试 `b47f17d`：WSL 默认用户 **1197 passed / 0 failed**、root **1201 / 0**。

**2026-12-09 fix 批次（Chief 定，T4-53~57 + T4-61 + T4-62）**：**T4-53 C1 已修复 `a235ade`**（静置 60s `task.stopped` +177 → **0**，单次启停 +47 → **+1**）；**T4-54 C2 已修复 `6c9fe79`**（滞回 2.25/1.5/0.8 经边界复验：2.24×2→bad、2.26 保持、1.49×2→warn、1.51 保持、0.79×2→ok、0.81 保持、critical+0.9×2→bad 不跳 ok）；T4-55 `options.*` 报错、T4-56 image2 参数去重、T4-61 钩子 fatal 退避（C17）已提交 `c6cdf0e`（证据已回填，剩余缺口见各任务行）；T4-57 tvlist 水印报错（C14）已修复 `1db673f`，**双证据已收口**（422 + 真跑抽帧）；T4-58 快照整读/脱敏已修复 `0183c74`（含 T4-59 脱敏）；T4-62 短令牌 500（C18）已修复 `3a45dd0`（Chief 独立复核待定）。顺序：批次 6 → fix 提交（C1/C2/C11/C12/C14/C17/C18）→ T4-35 ABR/playlist 命名。**仍未闭环**：C8/C9/C10 打磨项（编号 T4-65/66/67，题目与验收点待给）、C13 ABR 发布 URL 仍生成 `playlist.m3u8` 应改 `master.m3u8`（下一步提交）+ Linux 真实双档出流未验。C3 保留期（`T4-60`，`43ae6a2`）、C6 0 字节快照（`a547aa1`）、C7 failover 频道级（`0b841c2`）、T4-49/T4-68（`bf457de`）已闭环。
**测试计数**：批次 6（`d94a5ff`）后 420；T4-50b 后 427；fix 批次后 433 → `bf457de` 后 500 → 授权相关批次后 600 → 0.3.0 发布 **605 项检查全绿（605 passed / 0 failed）**（2026-12-09 WSL PHP 8.5 实测，Chief 复跑）；Phase 1 后 **615**，Phase 1.5 后 **617**，拆分后 520，0.5.0 后 530，0.5.1 后 **535**，0.5.2 后 **538**，0.6.0 安装收尾后 **539**，系统页补全后 **573**，频道 ID B 档后 **630**，转码日志级别后 **642**（本人 Linux/WSL 实跑）；**0.6.0 发版验收 794**（Chief 在 WSL 实跑并复跑确认）；**0.6.1 发版验收 832**（Chief 在 WSL 实跑，24/24 项）；**0.6.2 发版验收 944，root 947，0.6.3 发版验收 947（Chief 在 WSL 实跑，0.6.2 为 24/24；商用插件测试在私有仓，不计入）；A 批（`a245f77`，0.7.0 前中间态）987 / root 991（Chief 在 WSL 实跑）；B 批（`2fef0f9`，0.7.0 前中间态）1024 / root 1028（Chief 在 WSL 实跑，含 4 条真实 tmpfs 用例）；C 批代码（`b373412`/`6726dbf`/`d6814de`/`a67586a`，0.7.0 前中间态）1076 / root 1080（Chief 在 WSL 实跑，含 4 条真实 tmpfs 用例；真实站点验收 W105 通过）；T4-77（`e1b1411`）1144 / root 1148；T4-78（`b4aa621`）1168 / root 1172；W104 修复（`bd4481e`）1181 / root 1185；T4-79 D1 修复（`b47f17d`）1197 / root 1201（0.7.0 发布准备）；0.7.0 最终发布（`58fd17a`，R1 修复）1201 / root 1212（`/usr/local/php84/bin/php` 实跑）。
**证据规则**：每条标“真实环境：是”的任务必须有真跑证据（COUNT 快照、ffprobe、出图/抽帧、RSS、掩码结果），不接受“代码里改了”；标“否”的也要走真实接口或临时库。fix 提交信息需带对应 T4 号。
**2026-12-08 已落地批次（Chief 复核）**：
- `8e051cf` **T4-30 / T4-50**：界面文案去实现术语；`Server`/`X-Powered-By` 头指纹移除（环境侧站级 header）。动态验收：管理页 + 404 + 响应头均无技术栈字样；当时 317 个用例。**`4da994c` 收口验收基线**：内部键名移入 `ApiKeys`/`RequestPath`、文案清洗移入 `PublicMessageSanitizer`，`tva-accept-cleanup.sh` 输出 PASS。
- `c090973` **T4-24 / T4-25**：测试信号源（lavfi + drawtext 时间码 + 可选正弦音频）与本地文件循环源（`stream_loop -1`、存在性预检）。Linux 端到端：argv 含 drawtext/sine、HLS 6 段、ffprobe h264 1280x720+aac；3 秒文件 loop 8 秒内切片 1→5；当时 331 个用例。
- `793f952` **T4-26 / T4-27 / T4-28 / T4-29**：质量评估（六类指标、1×/2×/3× 分级、连续升级/恢复、冷启动宽限）、列表质量列/健康卡、`health_aggregates` 1m/1h 与 24h~90d 窗口、`incident_logs` 首尾快照与下载。Linux 实测迁移/聚合/`kill -9` 快照/3 次升 critical 2 次恢复；当时 351 个用例。
- `0d533bb` **T4-33/34/35/36（部分）**：输入协议覆盖与高级参数、多输入角色（video/audio/data）+ 顺序模式标记、默认输出路径/自动命名/image2 图片序列/profile 下拉、HLS 极简模式默认值。Linux 实测多输入 argv、极简路径与切片、image2 输出 11 张 640x360 JPEG；当时 365 个用例。ABR master/rendition 与运行时顺序重试留后续。
- `2c32eeb` **T4-40 / T4-41 / T4-42**：编码参数编辑器补全（`EncoderCatalog` 厂商友好名 + 编码器三态、码控细分、preset/profile/level/GOP/tune/x264-x265、音频布局/响度）、`watermark.items[]` 图片+文字混排（drawtext 字体/颜色/背景框/九宫格/时间窗，缺字体 fatal）、`profile.assign` 支持全部频道（逐频道结果、部分失败不回滚）。Linux 实测：argv 参数齐全、真实输出 1920x1080 h264+aac 48000；真实水印帧亮度校验（图 YAVG 81/16、文字 YMAX 235/16）；API 批量切换 updated=2；当时 397 个用例。
- `d94a5ff` **T4-38 / T4-39**：频道生成工具（`capture:udp`/`probe:stream`、PID→流索引 `-map 0:<index>`、停用草稿、tshark 缺失降级）与运行期钩子（`hooks[]` 四阶段、argv 直传、限 hooks 目录/符号链接拒绝、超时终止进程组、fatal 阻止启动并写事件+快照）。Linux 真实守护进程验证：pre/post start/stop 全部执行、fatal pre_start 使频道 FAILED 且无转码进程、`hook.fatal` 事件；probe 解析 service_name/PID 后按索引真实编码出 640x360 h264；tcpdump/tshark 缺失时明确报错或降级。当时 420 个用例。
- `1db673f` **T4-57（C14）**：拒绝 tvlist `outputs.N.watermark.*` / `overlay.watermark`，返回 422 + 字段级迁移提示，不再静默忽略；补 2 个用例（当时 420 个用例）。**真跑证据（Chief，2026-12-09）**：拒绝路径 `#outputs.0.watermark.items.0.*` → HTTP 422，消息 `outputs.0.watermark: 水印只能在编码参数中配置，请迁移到编码参数 watermark.items（tvlist 水印字段不生效）`；不误伤对照：纯黑 640x360 源 + 白字，频道 RUNNING、出 5 个切片，抽 `.ts` 帧取右下角 `signalstats`——有水印 `YAVG 54.76 / YMAX 235`，无水印 `YAVG 16 / YMAX 16`。
- `84f8df2` **T4-50b**：API token 去掉 `dev-token` 可预测默认值。解析顺序 `TVA_API_TOKEN` → `var/state/api-token.txt`（安装脚本随机 0600）→ 仅 `TVA_ENV=dev` 用 `dev-token`；生产未配置时 401 并给配置提示；`init-dirs.sh` 首装生成随机 token 且升级不覆盖。Linux 实测：token 文件 200、错误 token 401；当时 427 个用例。
- `c6cdf0e` **T4-61 / T4-55 / T4-56**：钩子 fatal 退避与隔离（5s→30s→2m→10m，退避期内不重复写事件/不重复抓快照）、`options.*` 未支持键 422 + 字段级错误 + 可用键、image2 argv 只留一个 `-c:v mjpeg` 且不带视频码控参数。测试 +6（427 → 433，当时）。已验证：`options.rtsp_transport` → 422 且消息列出可用键（`inputs.0.rtspTransport / format / bufferSize / timeout / loop / role / priority`）；image2 argv 只留 `-c:v mjpeg`、无 `libx264`/`-b:v`/preset；fatal 后 BACKOFF 5s→30s→2m→10m、第 4 次进 QUARANTINED。**仍待补**：C17 修复后 8s `start_blocked` 增量、image2 10s 出图 + ffprobe。
- `a235ade` **T4-53（C1）**：已停止任务再次 reconcile 不再写 `task.stopped`（`Supervisor.php` +9 行）。真跑证据：修前静置 60s `task.stopped` **+177**、单次启停 **+47**；修后 **+0**、**+1**。t453 两条断言随 `0183c74` 一起进测试。
- `0183c74` **T4-58 / T4-59（C4 + C5）**：故障快照改为流式读取（不整文件入内存）、凭据掩码、`log_bytes` 语义与截断分离。真跑证据：200MB 日志抓快照耗时 0.00s、进程内存增量 **0MB**、快照 45KB、`log_bytes=209715210`；同一快照内 `rtsp://admin:SecretPass123@…`、`password=Hunter2`、`token=abcdef123456` 全部掩码且 URL 结构保留。测试 +9（441 → 450，含 t453）。
- `5f8917a` **T4-58 / T4-59 追补**：下载与日志页（UI 文本）也走脱敏，尾读器边界补齐（t458 尾行读取、t459 日志页 `rtsp://***:***@10.0.0.9` 与 `token=***`）。测试 +3（450 → 453）。
- `6c9fe79` **T4-54（C2）**：恢复逐级滞回由 `lowerBoundFor()` 统一给出 2.25/1.5/0.8；边界复验 2.24×2→bad、2.26 保持、1.49×2→warn、1.51 保持、0.79×2→ok、0.81 保持、critical+0.9×2→bad 不跳 ok。**更正**：C2 此前被描述为「死常量」，属误判，滞回已实现并经边界复验。测试 +7（434 → 441）。
- `484e814` + `42bcc96` **T4-43**：发布入口真实探针（HTTP 实测 + 切片新鲜度），服务访问接真实状态；禁止 PHP 警告进响应。
- `286d2a7` **T2-22**：访问控制闭环（site 级 `access` 块 + 唯一实例名 + 受管规则区块，备份→校验→重启→自测→回滚，延迟生效）。
- `7f7f65b` **T4-45（最小）**：`/live/<channel_id>/` 映射、路径穿越拒绝、探针 URL 对齐；根路径兼容与 `dedicated-port` 仍未做。
- `3d449e7` **T4-44**：管理面统一迁 `/admin`。
**最近增量（2026-12-06）**：新增 `AlertEvaluator` 与三个监控接口；GOP 跟随切片、启动依赖门控、质量就绪判定、控制面 socket 残留四项修复均已在 Linux 复测；回归测试 63 → 67。
**2026-12-07 复核**：T4-16/17/18 已落地——`AdminUserStore`（BCRYPT + `password_verify`）、`bin/tvatask user:init|user:passwd`、登录页、`/profiles`、`/services`、详情 11 tab。**T4-19 已落地**（`84cbc0d`）：digest 从列表/详情移除、argv 与原始 tvlist 进折叠、系统页 listen/paths 进诊断折叠、按钮审计无静默项。**T4-19b 已落地**（`ba30608`）：概览 digest/spec_hash 移除。**T4-20~23 已落地**（`41b9b1a`）：兼容模式（英文旧样式，列表/增改删/启停/日志）＋改密页与登录页「?」提示；控制面新增 `user.passwd`（需重启守护进程）。原路由 `/legacy`、`/account/password`，2026-12-08 起统一迁 `/admin/legacy`、`/admin/account/password`（T4-44）。Linux 端到端通过：legacy 列表/资产 200、增改删启停归档、stale digest 409、改密链路、明文 0。全量 **207 个用例**（当时，现 450）。**T4-31 已落地**（`30b894f`）：`ChannelId` 名称派生/保留名/冲突摘要，`channels.channel_id UNIQUE`，历史回填（当时 220 个用例，现 450）。T4-32（发布 URL 用 ID）并入 T4-45。

---

> **任务表状态说明**：下方任务表保留原始「计划验收」描述，作为 DoD 基线；**实际落地状态以上方进度快照为准**。凡快照标「未落地」的任务，其验收尚未完成。每条任务默认需要的验证环境：纯 PHP 逻辑用 `tests/run.php`（本机 Windows 无 PHP 则标未验证）；涉及 ffmpeg/ffprobe、进程、socket、root、systemd 的验收必须在 Linux（`本地验证环境`）完成。

## M0 基线与骨架

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T0-01 | 建立 `live-transcoder/{htdocs,config,src,bin,var}` 目录骨架与 `VERSION` | — | 目录结构与设计一致 |
| T0-02 | 实现内核：`ProcessBackend`、`ProcessIdentity`、`TaskStore`、`HealthProbe`、`SourceProbe`、`ConfigLoader`、`ConfigValidator` | T0-01 | 单元冒烟通过；无旧业务字段耦合 |
| T0-03 | 定义插件契约：`PluginInterface`、`PluginManifest`、`ConfigSchema`、`TaskPlan`、`ProcessSpec`、策略对象 | T0-01 | 接口可加载；无 `eval`/无 shell |
| T0-04 | 插件注册表 `config/plugins.php` + `transcode` 插件骨架 + tvlist 解析/校验 | T0-03 | 示例 tvlist 能解析并输出规范配置 |
| T0-05 | v2026 行为基线快照：hls/timeshift/streampush 的 ffmpeg 命令、状态、日志路径 | T0-01 | 快照入库，供后续 diff |
| T0-06 | 配置化：ffmpeg 路径、tvlist 目录、输出目录、端口、日志目录 | T0-02 | 无硬编码绝对路径 |
| T0-07 | ffmpeg 能力探测：formats/demuxers/muxers/codecs/encoders/filters/protocols/hwaccels 快照 | T0-06 | 能力清单落盘；版本变化可重探 |

## M1 任务运行时 MVP

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T1-01 | SQLite 状态库与迁移（channels/tasks/task_runs/task_events/control_audit/source_pool/plan_snapshots） | T0-02 | 迁移可重复执行；WAL 生效 |
| T1-02 | `Planner`：ChannelConfig → TaskPlan；`plan_snapshots` 落库 | T0-04 | `tvatask plan` 输出稳定 JSON，可 diff |
| T1-03 | `Supervisor`：setsid 拉进程、身份三元组、进程组停止（TERM→KILL） | T1-01 | 启停幂等；kill -9 后可判死 |
| T1-04 | `reconcile` 单轮：期望/观测状态对比、启动/停止、事件落库 | T1-02 | `reconcile --once` 状态正确 |
| T1-05 | CLI `tvatask`：plan/start/stop/restart/status/logs/lint/doctor | T1-04 | 全部命令可用，退出码规范 |
| T1-06 | `transcoderd` 常驻 + systemd unit（`User=root`） | T1-05 | 以 root 开机自启；重启后接管存活实例 |
| T1-07 | 日志：实例日志、轮转、索引、脱敏 | T1-03 | 轮转命名一致；可按频道查日志 |
| T1-08 | 租约与 fencing：`supervisor_lease` 表、TTL 5s、续租 ≤TTL/3、接管递增 token、旧 token 写拒绝 | T1-04 | 双实例竞争只有一个可写；旧 token 操作被拒 |
| T1-09 | 并发与排队：全局/驱动/频道三级上限、`priority` 降序、`maxSpawnPerCycle`、`queued_at` 与 `queue.wait` | T1-04 | 超限任务排队；不抢占运行中任务 |
| T1-10 | configDigest 滚动重启与 adopt：配置变化只重启变化实例；supervisor 重启接管存活进程 | T1-06 | digest 变化滚动重启；重启不重复拉起 |
| T1-11 | 计划预检：`TaskPlan.preflight`、fatal/非 fatal 分级、dry-run 输出、`preflight.failed` 事件 | T1-02 | fatal 阻断启动并给出字段/路径；warning 可见 |
| T1-12 | 控制平面：Unix socket、`CommandBus`、`ControlClient`、`request_id` 幂等、统一错误码、配置写入集中 | T1-04 | CLI/HTTP 走同一命令通道；无直接写库/改 tvlist |
| T1-13 | Scheduler 周期任务框架：作业注册、间隔、重叠抑制、低优先级、超时与预算 | T1-10 | 周期作业不占常驻槽；单轮可中断 |
| T1-14 | 定期重启策略：全局默认/频道覆盖、抖动、`next_restart_at`、`restart.scheduled` 不计失败 | T1-13 | 到期重启；退避/隔离中跳过 |

## M2 转码插件

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T2-01 | `transcode` 插件 `manifest`/`schema`（capability/inputs/profiles/outputs/execution/video/audio/hwaccel/resilience/resources/artifacts） | T0-04, T0-07 | 字段可校验；分组可生成表单 |
| T2-02 | `SourceAdapter`：rtsp/rtmp/srt/http-ts/http-flv/hls/udp/file；每输入独立选项 | T2-01 | 每种输入有 dry-run argv 用例 |
| T2-03 | `SinkAdapter`：hls/flv/rtmp/srt/udp-ts/file；容器/复用器选项可配 | T2-01 | 每种输出有 dry-run 用例 |
| T2-04 | `TranscodeProfile`：任意可用编码器、copy、码率/CRF/CQ、preset、GOP、分辨率/帧率/像素格式 | T2-01 | 编码器来自能力清单；参数组合可快照 |
| T2-05 | ABR 多档 + master playlist（每档独立参数） | T2-03 | 多档输出可播放，master 正确 |
| T2-06 | 硬件加速：nvidia/qsv/vaapi/videotoolbox + 编解码分别配置 + 降级链 | T2-04 | force 无 GPU 明确报错；auto 可降级 |
| T2-07 | 缩略图 BATCH 进程 | T2-03 | 只生成一次；时间点可配 |
| T2-08 | 多输入模型：`inputs[]`、独立协议/格式/选项、`-ss/-t`、解码加速 | T2-02 | 视频输入 + 独立音频输入可合成输出 |
| T2-09 | 多输出模型：`outputs[]`、`profile` 引用、`map`、每路切片/复用器选项 | T2-03, T2-04 | 同一频道 HLS+DASH+RTMP+UDP+文件同时输出 |
| T2-10 | 执行模式：`encode-unit` / `per-output` / `single-process` / `auto` + 兼容性校验与分组 | T2-09 | 模式 argv 正确；不兼容时明确报错 |
| T2-11 | 流映射/滤镜/透传：`map`、`-vf/-af`、`filterComplex`、白名单 `extraArgs` | T2-09 | 多音轨/多字幕/复杂滤镜用例通过 |
| T2-12 | 能力校验：format/container/encoder/filter 与能力清单比对，未知值给候选 | T0-07, T2-11 | 非法值在 plan 阶段被拦截 |
| T2-13 | 多输出矩阵测试：ABR、HLS+DASH+RTMP+UDP+file、copy 转封装、多输入、合并/不合并 | T2-10, T2-12 | 矩阵用例全部通过 |
| T2-14 | 与 v2026 命令语义 diff 归零（HLS/转推/时移切片） | T0-05, T2-02..06 | diff 清单为 0 |
| T2-15 | 编码参数注册表：`config/encoding-params/<name>/v<N>.json` + 频道 `profiles[]` 覆盖 + 引用查询 | T2-01 | 参数可 CRUD；被引用不可删 |
| T2-16 | 编码参数校验：GPU 策略与能力清单、编码器/滤镜/分辨率校验 | T2-06, T2-15 | force 不可用报错；auto 可降级 |
| T2-17 | 转码单元规划：`mergeKey`（输入映射 + 参数摘要含水印）、EncodeUnit、合并/拆分 | T2-10, T2-15 | 相同参数合并，不同参数拆分 |
| T2-18 | 合并执行：单编码多路分发（多输出/tee），每单元独立 ProcessSpec | T2-17 | 1 编码 → HLS+RTMP+UDP 可播放 |
| T2-19 | 水印模型与滤镜：多文件、静态/轮换、透明度/缩放/锚点、plan 校验 | T2-11, T2-15 | 水印叠加正确；缺失文件报错 |
| T2-20 | 动态水印：随机位置/轮换+随机、周期与种子、确定性位置序列 | T2-19 | 同种子可复现；位置按周期变化 |
| T2-21 | 服务访问：HLS/DASH 的 frampp 子路径映射与独立端口、URL 生成、生命周期清理 | T2-09 | 两种模式 URL 可访问；删除后清理 |
| T2-22 | 访问控制：优先 frampp `caddy-access`；插件缺失时在自有站点片段生成等价 Caddy `remote_ip` allow/deny，apply→validate→reload→失败回滚；两种都不可用才算发布阻断 | T2-21 | 白/黑名单生效；变更可审计；不可用时明确失败、不写已生效；Linux |
| T2-23 | 编码参数版本化：`name@N` 不可变版本、裸名钉最新并写回、被引用版本禁删、单频道切换版本 | T2-15 | 旧版本不可改；引用可见；切换触发滚动重启 |
| T2-24 | Schema 元数据与默认值：分组、默认值、min/max、枚举、advanced、跨字段/条件必填，服务端同源校验 | T2-01 | 表单与校验同源；默认值可复现 |
| T2-25 | HLS 连续性：`append_list`、`omit_endlist`、`hls_start_number_source epoch`、切片命名、重启/切源不清理目录 | T2-09 | 重启后 MEDIA-SEQUENCE 连续；播放器不中断 |
| T2-26 | 流健康采样与 stall：按输出类型计算未更新时长、10s 采样、24h 查询接口 | T1-08 | stall 与状态一致；24h 曲线可查 |
| T2-27 | 预览图输出：`preview` 角色、间隔/保留/尺寸/格式、列表接口与清理联动 | T2-03 | 预览图按间隔生成、按保留清理 |

## M3 自愈与稳定性

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T3-01 | 健康探针：process / file-fresh / output-progress / tcp / http | T1-03 | DEGRADED 可触发重启 |
| T3-02 | 源池：多源、失败切换、回切抑制、事件 | T2-02 | 断源可切换；无抖动 |
| T3-03 | 退避与熔断：指数退避、窗口、quarantine | T1-04 | 连续失败进入隔离并可恢复（**0.6.1 起人工恢复路径**：`task.retry`/CLI/API/UI 按钮，见 T6-22） |
| T3-04 | 身份判活与孤儿回收 | T1-03 | 无孤儿；PID 复用不误杀 |
| T3-05 | 清理与配额：过期切片、旧日志、磁盘上限 | T1-07 | 超限清理；不影响播放 |
| T3-06 | 分协议源探测：RTSP OPTIONS/DESCRIBE、RTMP 握手、HLS 标签、HTTP 实际字节、UDP/SRT skipped；单轮预算 2000ms 且 ≤ 租约 TTL/2 | T2-02, T1-08 | 每种协议有探测用例；超时不拖住主循环 |
| T3-07 | 源健康与切换：源池优先级、确认窗口、回切抑制、每源退避、全源隔离重置、`source.switch` 事件字段 | T3-02, T3-06 | 切源防抖；事件字段完整 |
| T3-08 | 运行期健康映射：断流切源、冻帧只降级、启动宽限避免旧 playlist 误判 | T3-01, T3-07 | 冻帧不误切；宽限内不误判 |
| T3-09 | 运行期限定重写：白名单占位符渲染、切源只换 URL、编码器兼容才替换、不兼容时 re-plan 并记事件 | T1-03, T3-07 | 重写不改语义；不兼容时正确重新计划 |
| T3-10 | 深度质量检查：流存在/时间戳/连续性/解码/切片完整性，按频道开启、低优先级 | T2-26, T3-01 | 指定频道可出结果；不开启零开销 |
| T3-11 | 存储与日志清理：tmpfs 配额、80/90/95% 阈值、清理顺序、日志 7 天/500MB | T1-13, T1-05 | 不删活动文件；不写满 tmpfs。**0.6.2 补齐**（已发布）：过期切片周期兜底 `cleanup.segments`、预览/雪碧图保留期清理、tmpfs 80/90/95 与准入——见 0.6.2 小节第 3/4/6 项与 T4-46 |

## M4 管理与部署

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T4-01 | HTTP API 骨架：路由、Token/CSRF、统一错误码、`ControlClient`、`/channels` 与 actions 初版 | T1-05, T1-12 | 鉴权生效；错误码 400/401/404/409/422/503 一致 |
| T4-02 | 管理台骨架与导航：总览/监控/频道/编码参数/服务访问/系统，自研样式 + 原生 JS（按原型，非 AdminLTE） | T4-01 | 页面可访问；刷新/告警条可用 |
| T4-03 | 频道列表与详情：状态/筛选/批量操作；详情 9 个标签页（含转码） | T4-02 | 所有按钮有真实后端能力 |
| T4-04 | 新建/编辑向导：参数选择、合并预览、校验、dry-run、diff、原子写 | T4-03, T2-17 | 保存后 tvlist 与计划一致 |
| T4-05 | 编码参数页：列表/编辑/GPU 可用性/水印素材/引用关系/合并提示 | T4-02, T2-15 | 参数与水印可编辑；引用可见 |
| T4-06 | 监控与告警页：资源曲线、告警列表、spug 地址与 Token | T5-04 | 指标/告警可查 |
| T4-07 | 系统页：ffmpeg 能力、运行设置、诊断 | T4-02 | 能力与诊断可查 |
| T4-08 | 接入 `shared/install/*`：`check-env.sh`（`6322a85`）、`init-dirs.sh`（`8a5d3c5`）、`install-runtime.sh`（`ff83642`）、`install-service.sh`（`d849708`，真 systemd 验证）、`verify.sh`（`5dfc9d5`）、`uninstall.sh`（`bb2394c`） | T1-06 | **已实现**：沙箱前缀 33 项自测全过；真实环境 `--check` 10 PASS / 1 WARN / 0 FAIL；systemd 实测运行。**发布包（0.5.2 当前标准版）**：`dist/live-transcoder-0.5.2-linux-x86_64.tar.gz`（**224,230 字节 / 118 条目**），sha256 `d4397eb7068d9524300588a48beb8c6a0e5ed1f30547f3667b241c3e6159e136`，tag `v0.5.2` → `71a4323`（VERSION=0.5.2，`MANIFEST edition: standard`），包内无 `plugins/`、无 私有插件工具目录、无 `*.pem`/`*.key`；0.5.2 的 `install-site.sh` 支持可选 `--manage-allow`/`--access-rules-file` 注入 `/admin*` 访问控制。历史：0.5.1（`0cb5cca`，已知路径 404 与安装后启动修复）、0.5.0（223,340 字节/118 条目/tag `v0.5.0` → `2785d62`）；**0.3.1**（`cf42bb32…120ccce`/224,629 字节/108 条目/tag `v0.3.1` → `8964c7d`）为最后的单代码线安装包；**0.4.0** 为社区/商用双包（tag `v0.4.0` → `a212fdb`）；0.3.0/0.3.1/0.4.0/0.5.0/0.5.1 包与 tag 均冻结，0.3.0 不用于真机。早期：0.1.0 首版；0.2.0 发布映射修复 + T4-49 + T4-68；0.3.0 授权功能 |
| T4-09 | 升级/回滚 `upgrade.sh`（`59a7b5c`）：`VACUUM INTO` 快照 + 配置 + 旧代码 + manifest；只换 `bin/src/public/shared`（0.4.0 起含 `plugins`，`a212fdb`；回滚时备份/旧目录无 `plugins` 则移除升级装入的插件），**0.5.2 起同步替换 `install/` 脚本**（启动时自拷贝到 /tmp 再执行，避免边读边写；回滚同样恢复旧 `install/`），`config`/`var` 原地、包内 config 只补新增不覆盖；迁移、冒烟、起服务、失败自动回滚；`--rollback`、`--restore-channel`、`--check`、`--list-backups` | T4-08 | **已实现**：沙箱 33 项自测全过（含“冒烟失败→自动回滚后版本/状态库/配置均恢复”）；真实环境 `--check` 10 PASS / 1 WARN / 0 FAIL。`a212fdb` 补 plugins 覆盖与回滚移除；`71a4323` 补 `install/` 脚本同步（**已装机器升级后 install/ 会同步刷新**）；社区服务器复验升级 PASS=17 WARN=3 FAIL=0 |
| T4-10 | `LegacyPluginAdapter`：托管 v2026 hls/timeshift/streampush | T1-03 | 旧 tvlist 可直接启停 |
| T4-11 | 故障演练：断源、kill -9、磁盘满、管理器重启 | M3 | 四项全部通过 |
| T4-12 | 服务访问页：发布模式、URL 预览、IP/CIDR 访问控制、caddy-access 状态 | T4-02, T2-21 | 两种模式可配置；URL 可复制 |
| T4-13 | Schema 驱动表单与 digest 冲突：服务端 Schema 渲染、`if_digest` 409、字段级 diff、force 覆盖/重载 | T4-04, T2-24 | 外部修改可识别；覆盖与重载均可完成 |
| T4-14 | desired×observed 展示：组合语义、聚合排序、保存后轮询到 `config_digest` 更新且 RUNNING | T4-03, T1-10 | 意图与事实同时显示；保存后状态可确认 |
| T4-15 | 源探测与 playlist 详情：探测协议/耗时/预算/下次探测/抑制截止；MEDIA-SEQUENCE/ENDLIST | T4-03, T2-25, T3-06 | 页面信息与状态库一致 |
| T4-16 | **登录改用户名+密码**：表单含用户名/密码；凭据存服务端本地文件、密码哈希（password_hash/password_verify 或同等）、不写日志；会话+CSRF；错误不区分用户不存在/密码错误；暂单用户 | T4-01 | 正确口令可登录、错误口令拒绝；日志/配置无明文口令；Linux 验证 |
| T4-17 | **CLI 密码管理**：`bin/tvatask user:init`（首次创建/设定用户名密码）、`user:passwd`（重置当前密码）；不经 HTTP；改密后旧会话失效 | T4-16 | 命令行可初始化与重置；重置后新口令可登录、旧口令失败；Linux 验证 |
| T4-18 | **UI 对齐原型**：补齐「编码参数」「服务访问」一级页面与导航；频道详情补齐 sources/transcode/outputs/runs/logs/preview 6 个 tab；样式向原型变量靠拢（非 AdminLTE） | T4-02, T4-03 | 原型 6 页 + 频道详情 10 tab 均可访问且按钮有真实后端；见 03 第 9 节 |
| T4-19 | **正式页面收敛开发内容与未实现入口**：按 03 第 6.1 节，开发者内容（argv/plan JSON/digest 原文/listen/paths）移出正式页面或收进「诊断」折叠；未实现功能按「隐藏／置灰禁用／点击明确提示」三态处理，禁止可点无反应与假数据 | T4-02, T4-18 | **已落地**（`84cbc0d`）：列表/详情去 digest、argv 与原始 tvlist 折叠、系统页诊断折叠、按钮审计；Linux 走查通过、当时 184 个用例。**2026-12-11 系统页补全**：`42f82a9` 诊断（doctor 结果、孤儿进程、诊断包下载，日志脱敏）、`e77bb5b` 转码能力（解复用器计数 + 重新检测，实测 demuxers=363）；真跑 `/admin/system` 工具卡/诊断 zip/`capabilities/refresh` 均通过 |
| T4-19b | **残留收敛**：概览 tab 的 plan `digest` 与 task `spec_hash` 移除或并入「诊断信息」折叠 | T4-19 | **已落地**（`ba30608`）：概览任务表 5→4 列，计划卡只留 kind/进程；真实 digest/spec_hash 命中 0（当时 186 个用例，现 450） |
| T4-20 | **兼容模式骨架**：新 UI 底部「兼容模式（旧版界面）」入口；频道列表（名称/类型/状态/主源/输出）；独立绿色老样式，静态资产复制自 old 到 `public/legacy/assets`；复用会话+CSRF；**路由 `/admin/legacy`** | T4-01, T4-02 | **已落地**（`41b9b1a`，原 `/legacy`；2026-12-08 迁 `/admin/legacy`，T4-44）：`LegacyView` 全英文、资产哈希与 old 一致、列表 200；Linux 验证 |
| T4-21 | **兼容模式操作**：单频道 `start/stop`、`startall/stopall`、删除（`config.delete` 归档）；全部启停逐频道执行并显示进度；不做旧版 Clean | T4-20, T1-12 | **已落地**（`41b9b1a`）：启停/全部启停/删除 303，删除归档；全部走 `ControlClient`；Linux 验证 |
| T4-22 | **兼容模式配置与日志**：新增/编辑：频道名 + 原始 tvlist 文本域，保存走 `config.save` 并带 `if_digest`（冲突 409）；日志尾部读取实例日志 | T4-20, T1-11 | **已落地**（`41b9b1a`）：add 303、edit 200、stale digest 409、logs 200 仅日志；Linux 验证 |
| T4-23 | **修改密码页 + 登录页重置提示**：新界面 `GET|POST /account/password`，旧密码校验、新密码确认、长度 ≥ 8；经控制面 `user.passwd` 写凭据并递增 `auth_version`；登录页密码框旁「?」提示 `tvatask user:passwd`；CLI 重置保留 | T4-16, T4-17 | **已落地**（`41b9b1a`）：旧密码错 422、改密 303→`/login?changed=1`、旧会话失效、明文 0；Linux 验证 |
| T4-24 | **测试信号输入**：`inputs[].kind=test`；`test.pattern`（smptebars/testsrc2/testsrc/color）、size/rate/duration/audio/frequency/timecode/fontFile；argv 用 `-re -f lavfi -i ...` + `drawtext` 时间码；预检 lavfi/源滤镜/drawtext/字体；新建/编辑向导加输入类型与测试信号字段；dry-run 显示 argv | T2-02, T2-12, T1-11 | **已落地**（`c090973`）：无需真实源即可出 HLS，argv 含 drawtext+sine，字体缺失 plan fatal；Linux 实测 |
| T4-25 | **本地文件测试源**：绝对路径与 `file://` 均支持；`loop=true` 映射 `-stream_loop -1`；预检存在/可读/非目录；UI 可选本地文件并勾选循环 | T2-02, T1-11 | **已落地**（`c090973`）：3 秒文件 loop 8 秒切片 1→5；缺失文件 fatal；Linux 实测 |
| T4-26 | **输出质量评估引擎（多方法）**：按输出类型注册 `segment-lag`（HLS）、`manifest-lag`（DASH）、`growth-lag`（文件）、`progress-lag`（推流）、`artifact-lag`（预览）、`process`；HLS 用 `factor = 最后切片更新差 / segmentDuration`，默认 warn 1.0× / bad 2.0× / critical 3.0×，恢复滞后 0.8×/1.5×，连续 3 次升级、2 次恢复；冷启动宽限 `max(2×segment,5s)`；计划 labels 带 `segmentDuration`；`stream_health_samples` 迁移加 `metric/value/threshold/factor`，`tasks` 加 `quality_*` | T2-26, T3-01, T1-01 | **已落地**（`793f952`）：3 次采样升 critical、2 次恢复 ok、冷启动 unknown 不告警；Linux 实测 |
| T4-27 | **频道列表/详情/API 展示质量**：列表加质量列（徽标 + lag 秒数 + 倍数 + 悬停指标/阈值）并支持筛选/排序；概览/健康页显示指标、阈值与曲线；`/api/v1/channels`、`/channels/{name}`、`/metrics` 返回质量字段 | T4-26, T4-03 | **部分落地**（`793f952`）：质量列/健康卡/API 字段已完成；按质量筛选与排序未做 |
| T4-28 | **长期质量历史与图表**：新增 `health_aggregates`（1m/1h 桶，min/max/avg/factor、状态计数），保留 7d/90d；聚合任务按桶写入并清理；图表窗口 24h/7d/30d/90d；warn/bad/critical 切换、重启、切源打点，点选跳事件与故障日志；断档显示 `no data` | T4-26, T1-13 | **部分落地**（`793f952`）：1m/1h 桶与四窗口、断档断开已做；点选跳事件/日志未做 |
| T4-29 | **ffmpeg 故障日志快照**：`log.ffmpegLevel` 可配；异常（非计划退出、spawn 失败、熔断、质量 critical、切源失败）抓当次日志首 50 行+末 200 行（单条 ≤64KB）入 `incident_logs`，含 reason/exit/run_id/log_path；保留 50 条/30d；UI 展开首尾、下载完整日志；API `/channels/{name}/incidents` | T1-07, T1-03 | **部分落地**（`793f952`）：spawn 失败/异常退出/质量 critical 已抓；`log.ffmpegLevel` 未接；kill -9 快照与下载 Linux 实测 |
| T4-30 | **文案清理（去实现细节/无意义限定/设计说明）**：按 03 第 6.2 节替换——删“状态来自 SQLite”“SQLite tasks”；“控制面在线/离线”改“服务运行中/未运行”；“控制面监听/状态库文件/SQLite·WAL”收进诊断；“已停机（操作员）”改“已停机”；“等待 reconcile/if_digest/409”改“正在应用/配置版本校验/冲突提示”；向导里的“保存后触发对账”“写入经控制面…if_digest”“源池主备切换尚未实现”“相同编码参数只编码一次”等设计说明移除或移入帮助；编码参数页删“合并规则：…name@N 钉住版本…被引用不可删除”整段（`View.php:858`）与“版本不可变”KPI 脚注（`:856`），需要时改“修改会生成新版本，已有频道继续使用原版本”“正在使用的参数不能删除”；服务访问页删“config/publish.json/按频道运行推断/caddy-access 未接入/不假装生效”说明（`View.php:930,934`、`app.js:849`） | T4-03, T4-19 | 一级页面无 SQLite/控制面/reconcile/if_digest 字样（诊断区除外）；无设计说明/待办文案；状态无“操作员”；错误含原因+下一步；Linux 走查 | **已落地**（`8e051cf`）：管理页/404/提示均无 SQLite/控制面/reconcile/if_digest/argv 字样；当时 317 个用例 |
| T4-31 | **频道 ID 生成/存储/迁移**：`#id` 配置；名称派生（去非字母数字、截断 12、不足补摘要、冲突加 2 位摘要）、保留名拒绝、4–12 位；`channels.channel_id UNIQUE`；历史回填；改名不改 ID；API 返回 `id` | T1-01, T0-04 | **B 档已实现（已验证）**：`30b894f` 生成/唯一索引/迁移；`254017b` 补占用集与创建落库——`ChannelIdResolver::occupied()` = 状态库全部 `channel_id` + 仅 tvlist 存在、未落库的频道按名派生（按名排序）；`config.save` 支持 `channel_id`（显式指定或按名派生），**创建成功立即 `upsertChannel` 落库**，不再依赖 reconcile；已有非空 ID 用 `COALESCE(NULLIF(...))` 永不被覆盖；编辑时带不同 ID → **422 `channel_id.immutable`**；错误码 `channel_id.invalid`/`channel_id.reserved`/`channel_id.taken` 均 422 字段级、不静默回退；`#id` 写入 tvlist 只作人工备注、解析器不回读，权威始终是状态库；digest 在注入 ID 之后计算。UI：列表显示 `#<id> · 类型`、详情显示「频道 ID」「发布地址 /live/<id>/」各带复制、新建向导可填 ID +「重新生成」（`GET /api/v1/channels/id/suggest`，规则只在服务端），编辑态只读。**C 档未实现**：改名（`channel.rename`）、旧 ID 保留历史，留到 0.6.0 之后 |
| T4-32 | **发布 URL 与输出目录使用频道 ID**：根路径兼容 `/ <id>/...`、`/live/<id>.m3u8`、独立端口 `/<id>/`；服务 ID `svc-<id>-...`；默认输出目录 `media/<id>`；旧入口提示重新发布 | T4-31, T4-45 | **部分已实现**：`254017b` 在频道详情展示「发布地址 `/live/<id>/`」并支持复制（URL 只含 `[a-z0-9]`）；`/live/<id>/` 最小映射由 T4-45 落地。**未实现**：根路径兼容 `/<id>/...`、独立端口 `/<id>/`、服务 ID `svc-<id>-...`、默认输出目录 `media/<id>` 统一、旧入口提示重新发布 |
| T4-33 | **输入协议识别与高级参数**：URL 自动识别 scheme；下拉选协议只改写 scheme；按协议给默认参数与校验（`-re`、rtsp_transport、UDP/RTP 缓存、超时/重连、probesize、`-ss/-t`、硬解）；能力清单校验协议；高级模式可编辑各参数 | T2-02, T2-12 | **部分落地**（`0d533bb`）：format/rtsp_transport/UDP buffer/rw_timeout/protocol 预检已做；probesize、`-ss/-t`、硬解、重连参数与“改协议不改路径”的独立断言未做 |
| T4-34 | **多输入角色与顺序重试**：`inputs[].role`（video/audio/data）+ `map` 引用；`failover.mode=failover|sequential|off`；sequential 在启动/重连时按 ordinal 逐个尝试直到出数据；不实现回切抑制 | T2-08, T3-02 | **部分落地**（`0d533bb` + `0b841c2`）：角色与按角色 map、`#failover.mode` 频道级默认（输入级可覆盖，off/failover/sequential 均识别）已做；多 video 角色给出 role audio 提示；启动/重连逐个切换（运行时顺序重试）留 T3-02/07 |
| T4-35 | **输出命名/目标/ABR 主从/图片序列**：输出名自动 `main`/`second` 可改；目标随类型；ABR `master=true` + `rendition=<name>` 主从关系；**单码率文件名必须 `playlist.m3u8`（只有 ABR 用 `master.m3u8`）**；`kind=image2` 图片序列输出；`profile` 下拉；任意 muxer 校验 | T2-09, T2-10, T2-27, T2-15 | **部分落地**（`0d533bb` + `3b24b9b` + `8a66f80` + `53ed74b`）：命名/默认路径/image2/profile 下拉已做；单码率 `playlist.m3u8` + `master.m3u8` 软链别名（`3b24b9b`/`8a66f80`，读侧回落旧名）；**ABR 主从已做**（`53ed74b`：`abr.enabled` + `abr.renditions.M.profile`，单进程 `-var_stream_map`、`-master_pl_name master.m3u8`、`rendition_%v.m3u8`）。**仍未落地**：① 控制面发布 URL 对 ABR 频道仍生成 `playlist.m3u8`，应改 `master.m3u8`（下一步单独提交）；② Linux 真实 ffmpeg 出双档 HLS + 客户端拉 master 选档未验证；③ 多输入 + ABR 只给 warning，额外输入不进各档；已持久化的 dedicated-port 老入口仍指旧名，需重新保存发布才改名。Linux 整体未验证 |
| T4-36 | **HLS 极简模式**：插件类型 `hls` 时一路输入、一种编码参数、一个 HLS 输出；目标按服务路径、切片/列表默认；隐藏高级字段；生成标准 tvlist 可切回完整模式 | T4-33, T4-35 | **部分落地**（`0d533bb`）：`#hls.simple` 默认 segment/list/路径已做；独立三步向导与“切回完整模式配置不丢”未做 |
| T4-37 | **加密流（2026-12-31 方案方向已明确；待技术验证和细节确认，未排期、未实现）**：AES-128 先行、CENC/DRM 暂缓；源站 HLS 输出 AES-128、随机密钥带 key id/版本、手动/定期轮换、旧 key 保留到旧切片离开列表并留余量、`#EXT-X-KEY`；源站 key URI 明文/特别 IP 访问控制（建议仅 relayer IP）；密钥文件 webroot 外、0600、不进包/备份/日志/审计明文；管理台状态/轮换/审计、管理员预览取 key；边缘 tva-live-relayer（规划阶段，未开发）负责用户鉴权、按用户重写 m3u8 key URI 到受保护 key 端点（含 ABR variant 保护），relayer token 校验后回源取 key、按 key id 支持旧 key | — | **方案方向已明确（2026-12-31 用户要求）**；先 POC 再 AES-128 MVP，CENC/DRM 暂缓；测试机 `/usr/bin/ffmpeg` HLS muxer 列出 `-hls_key_info_file`、`-hls_enc*`、`periodic_rekey`，但 ABR 多档、fMP4、轮换周期/边界、Caddy 路由与真实播放兼容待验证；待确认：轮换周期/切片边界、旧 key 保留、token 归属、源站 key URI 策略、MPEG-TS/fMP4、ABR 各档、交付形态；relayer 详细设计待其规划群确认；详见 04 §3.20、01 §2.10、docs/AGENTS |
| T4-38 | **已落地（`d94a5ff`）** · **频道生成工具**：`capture:udp`（tcpdump 抓包 → UDP 会话列表 → tshark 可选重组 → ffprobe 解析 → service_name 建议频道名 → 生成停用草稿）；`probe:stream` 列出节目/PID/编码/语言；`inputs[].streams[]` 存 PID 与流索引，计划映射流索引；控制面执行，Web 只取结果，超时/输出上限；缺 tshark 明确降级 | T4-33, T2-12, T1-12 | 真实环境：是。probe 真实解析 mpegts（service_name/PID 256/257）；按索引 `-map 0:0/0:1` 真实编码出 640x360 h264；抓包主路径因本机无 tcpdump/tshark，用注入执行器验证会话解析/草稿，并实测“工具缺失明确报错、tshark 缺失降级提示”；真实 root 抓包待有 tcpdump 的机器补验 |
| T4-39 | **已落地（`d94a5ff`）** · **运行期钩子**：频道 `hooks[]`（phase/script/args/timeout/fatal）；Supervisor 在 prepare 后、停止前执行；argv 直传不经 shell；脚本限 hooks 目录、禁 symlink 逃逸；超时终止进程组；fatal 阻止启动并写事件+日志快照；钩子写入计划快照 | T1-03, T1-07, T4-29 | 真实环境：是。真实守护进程验证 pre/post start/stop 全部执行；fatal pre_start 使频道 FAILED、写 `hook.fatal` 且不拉起转码；越界路径 plan 拒绝；超时/退出码单测验证。**前提**：钩子脚本必须在 ext4 且用 `TVA_HOOKS_DIR` 指定；drvfs 下权限恒 0777 会被拒（见 `本地验证目录（不随仓）README.md`，`d1e0570`）。**已知缺陷 C17（T4-61）**：fatal 失败后每秒重试并抓一次快照，四条路径本身通过但该行为待 fix |
| T4-40 | **已落地（`2c32eeb`）** · **编码参数编辑器补全**：GPU 厂商友好名（NVIDIA (NVENC)/AMD (AMF)/AMD (VAAPI)/Intel (QSV)/Intel (VAAPI)/Apple (VideoToolbox)/CPU），存短值；视频/音频编码器改下拉（能力三态）；补 preset/profile/level/GOP/tune/x264-x265、码控细分 | T2-01, T2-04, T4-18 | 厂商显示友好名且编码器按厂商过滤；absent 置灰、detected 标注；详细参数写入 JSON 并可 dry-run；Linux |
| T4-41 | **文字水印与多水印项**：`watermark.items[]` 支持 image/text 混排；文字用 drawtext；图片沿用轮换/随机；校验字体与滤镜；UI 图片/文字两种添加；**水印只允许在编码参数配置**，tvlist `outputs.N.watermark.*`/`overlay.watermark` 必须 **422 + 字段级错误 + 迁移提示**，不得静默忽略 | T2-19, T2-20, T4-40 | **已落地**（`2c32eeb` + C14 `1db673f` + `dadd9f9`）：图片+文字叠加、缺字体 fatal、dry-run 可见；tvlist 水印字段拒绝并给迁移提示；`dadd9f9` 让 filter 最终输出标签与 `-map` 同源（不再写死），并补**真实起带水印频道的集成测试**（Linux 真 ffmpeg 6s 出切片）；实机 `wmlive` 频道 RUNNING、7 段 h264 320x180；`ae11b7d` 加单测断言 filter 末标签与 `-map` 引用一致（纯文字/图片+文字两种）；`93c46ac` 去掉写死 `[vout]` 的旧断言，集成测试改走 Supervisor 真启动并断言 `RUNNING` + 切片 ≥1 |
| T4-42 | **已落地（`2c32eeb` + `3102240`）** · **批量切换版本（全部频道）**：切换版本频道下拉加「全部频道」，语义为所有引用该参数的频道/输出；二次确认；`profile.assign` 支持 all，守护进程遍历引用、逐频道更新并滚动重启，返回每频道结果；部分失败不回滚已完成项 | T2-23, T4-05 | 全部频道一次切换；结果逐条可见；部分失败可重试；审计记录 all；Linux。返回结构：`{updated,failed,results:[{channel,outputs[],ok,digest|code,message}]}`；兼容旧 `{from,to,all}` 载荷 |
| T4-43 | **发布入口真实状态与 caddy-access 接入（发布阻断）**：入口状态由 HEAD/GET manifest + 规则生效检查判定，不以频道运行推断；`config/publish.json` 为入口配置来源；caddy-access 未接入时 apply 明确失败、不返回伪成功；接入后 apply/回滚真生效 | T2-21, T2-22 | 状态与探针一致；停频道/断源不误判 active；caddy-access 接入后黑白名单生效并可回滚；正式发布前必须通过；Linux |
| T4-44 | **管理面迁 `/admin`**：`/admin/signin`、`/admin/channels`、`/admin/legacy`、`/admin/api/v1/...`；根路径不再进管理台；旧路径 302 到等价地址；Session/Cookie 与静态资源路径同步；根路径/`/live` 留给媒体 | T4-01, T4-20 | 未登录访问 `/admin/*` 跳登录；`/` 不是管理页；旧书签可跳转；spug 用 `/admin/api/v1/alert/check`；Linux |
| T4-45 | **发布模式 root-compat / live-path**：根路径兼容（单码率 `/<id>/playlist.m3u8`，ABR 才 `/<id>/master.m3u8`，DASH `/<id>/manifest.mpd`）与 `/live/<id>.m3u8`（前缀可配）；URL 用频道 ID；保留名 `admin/api/assets/legacy/live` 拒绝；站点片段生成 + validate + reload + 回滚 | T4-31, T4-32, T4-43 | 单码率与 ABR URL 形态正确；`admin` 不能做流 ID；前缀可配且唯一；Linux + Caddy |
> 注：T4-31/32（频道 ID）作为 T4-45 前置，已获准提前到 Phase A 先做。
| T4-46 | **发布根 tmpfs 与频道数准入**：根目录可指向 `/dev/shm/live` 或子目录（支持符号链接）；设置 maxBytes/maxAge；5s 检查，80/90/95% 分级；按配额估算频道数上限，创建/启动准入，满则拒绝新发布并暂停低优先级 | T3-11, T4-45 | **已实现（0.6.2 已发布，`9396244`）**：`storage.type=disk\|tmpfs`、tmpfs 必须 `storage.maxBytes>0`（否则 422）、`storage.root` 默认派生 `<media>/<channelId>`、`storage.maxAge`（off 默认 0）；5s hot 检查 ≥80% `storage.warn`、≥90% 跨频道清理未引用旧切片到 88%（`storage.high`/`storage.cleaned`）、≥95% 按 priority 升序暂停（`PAUSED`、`storage.pause`/`storage.emergency`）回落后 `storage.resume`；准入 `capacity = floor(挂载总量×90% / 本频道 maxBytes)`：创建 422、启动 `PAUSED` + `storage.admission_denied`；不删被引用/最新切片、5s 内写入、`init.mp4`、雪碧图；系统页内存盘卡片与向导 storage 字段；root 下真实 tmpfs 用例通过（core 944/root 947）。**限制**：不检查 inode、依赖 Linux `/proc/mounts`、95% 按 `maxBytes` 估算、仅任务行识别；**B 批已发布（0.7.0，`2fef0f9`）：内存优先输出重设计见 T4-80~T4-84 与 01 §2.7.12**；本行 0.6.2 行为仍保留为兼容基础 |
| T4-47 | **访问策略管理与测试**：`public/intranet/custom` 可新建/编辑/复用/查看引用；intranet 网段可编辑；custom allow/deny 且 deny 优先；测试只输 IP，按当前策略返回 allowed/denied 与命中规则，不需 allow/deny | T2-22, T4-43 | 策略 CRUD 生效并被 caddy-access 应用；测试不修改规则；结果与规则一致；Linux |
| T4-48 | **系统工具路径与检测**：ffmpeg/ffprobe/tcpdump/tshark/ip 可配路径（环境变量优先），「检测」校验存在/可执行/版本；ffmpeg/ffprobe 缺失 fatal，其余禁用对应功能；`doctor` 输出清单 | T0-06, T4-07 | **已实现（`797172e`）**：系统页「工具路径」卡片五项可配（`TVA_*` 优先）、保存并检测、显示可用/不可用/未配置与版本；`config/tools.json` 持久化、控制面白名单校验（非法键 422）；`tvatask doctor` 输出 `tool.*`；真跑：ffmpeg/ffprobe/ip 可用、tcpdump 不可用、tshark 未配置，`TVA_FFMPEG` 覆盖生效 |
| T4-49 | **GPU 检测与厂商过滤**：nvidia-smi/rocm-smi/vainfo/lspci 探测厂商与设备，ffmpeg 交叉验证编码器；三态；缓存与重检；编码参数厂商下拉只列检测到的厂商 | T2-06, T4-40 | **已实现（设备级 `bf457de`；系统页卡 `b2038a1`）**：设备级探测（PCI vendor id `10de/1002/8086`、`/dev/dri`、PATH 中 `nvidia-smi/rocm-smi/vainfo`，不执行外部命令、结果缓存）；系统页 GPU 卡显示厂商/设备/编码器/三态；本机无 GPU 时 `vendors()` 均 `absent`（理由「当前机器未检测到该厂商的 GPU 设备」）、`cpu=verified`，UI 对 absent 置灰并标「（当前机器不可用）」。**真机厂商识别与 NVENC/QSV/VAAPI 实跑仍未验证**（见待验证清单） |
| T4-50 | **所有用户可见文字去技术栈 + 指纹**：删页脚“PHP · SQLite · ffmpeg”，业务页面/提示/错误/帮助/导出摘要统一中性词（服务端/数据存储/转码引擎/站点服务/GPU 工具）；系统设置工具路径/诊断为管理员例外；错误页不回显堆栈/路径/版本；移除 `X-Powered-By` 与带版本 `Server` | T4-30, T4-01 | 页面与响应头无 PHP/SQLite/ffmpeg/Caddy 等字样与版本；错误页仅通用原因；工具路径处例外；Linux curl 验证 | **已落地**（`8e051cf`）：站点级 `header -Server -X-Powered-By` + bootstrap `header_remove`，实测无指纹头；页面/错误无技术栈字样 |
| T4-50b | **API token 去可预测默认值（T4-50 补强）**：解析顺序 `TVA_API_TOKEN` → `var/state/api-token.txt` → 仅 `TVA_ENV=dev` 兜底；`init-dirs.sh` 首装生成随机 token（0600，幂等不覆盖） | T4-50, T4-08 | **已实现**（`84f8df2`）：生产无令牌/`dev-token`/错令牌 → 401（默认口令已移除）；生产有 token 文件：随机令牌 200、`dev-token` 401；`TVA_ENV=dev`：`dev-token` 200、无令牌 401；`init-dirs.sh` 生成 49 字符令牌、0600、升级不覆盖；当时 427 个用例（现 450） |
| T4-51 | **专用流服务端口（历史；2026-12-28 取消，固定 18100/18443 双管理端口）**：管理端口（默认 18100）提供 `/admin` 与管理 API；专用流端口（默认 18101，可配）由控制面生成独立 Caddy 站点片段（root=流根，无 `/admin`），只提供流、拒绝 `/admin*`，不加载管理会话；端口来自分配表 | T4-44, T4-45 | 专用端口只能取流；`/admin` 被拒；管理端口正常；片段 validate/reload/回滚；Linux + Caddy |
| T4-52 | **两层访问策略（历史；2026-12-28 改为流/管理全局 IP allow/deny 列表，见进度快照）**：`access.stream` 作用于管理端口流路径 + 专用流端口；`access.admin` 只作用于 `/admin` 与 API（默认 intranet，可 public/custom）；两者独立；测试先选策略域，只输 IP | T4-47, T4-43 | 管理被拒不影响流；专用端口只受流策略；管理可设 public 且仍需登录；测试结果与策略一致；Linux |
| T4-53 | **事件表泄漏（C1，P0 交付阻塞）**：全部频道停止后不得每周期写 `task.stopped` | 无 | 真实环境：是（daemon ≥60s）。全部频道停止静置 60s，`task_events` 中 `kind='task.stopped'` 增量 = 0；单频道启停一次该频道恰好 +1 条；证据为两次 `COUNT(*)` 快照 + 库文件大小。当前样本：`task_events` 225,454 条（较 22:42 的 222,851 +2,600）；修前复测：全停静置 60s +177（≈3/s）、单次启停写 39 条（另一次采样 +47）；23:03:55→23:04:15 实测 20s +19 条（≈1/s，折合 86,400/天、约 260 万/月） | **已修复（`a235ade` + `43ae6a2`）**：修后静置 60s `task.stopped` 增量 **+0**、单频道启停一次 **+1**；`43ae6a2` 起不在计划内的残留任务行直接删除，不再每周期判“该停”；单测新增“连续 10 个 reconcile 周期事件数不增长”（`5872108`）；历史脏数据已清理 228,537 → 1,968 |
| T4-54 | **质量恢复滞回（C2，P0 交付阻塞）**：升级阈值不变，只补降级滞回；critical→bad 需 factor<2.25 连续 2 次，bad→warn 需 <1.5 连续 2 次，warn→ok 需 <0.8 连续 2 次；0.9 连续两次不得从 critical 直接跳 ok；同步改 `tests/run.php` 旧断言 | T4-26 | 真实环境：是（SIGSTOP 造 factor）。按上述滞回逐级恢复；旧「一步跳 ok」断言同步修改，不允许测试固化 bug | **已修复（`6c9fe79`）**：`lowerBoundFor()` 统一给出降级下界 2.25/1.5/0.8（此前「死常量/未使用」的说法是误判，已更正）；**边界复验**：2.24×2→bad、2.26 保持；1.49×2→warn、1.51 保持；0.79×2→ok、0.81 保持；critical+0.9×2→bad、不跳 ok。单测同步覆盖 2.0/1.5/0.9 抖动与 0.9×2；当时 441 项测试（现 476） |
| T4-55 | **未支持的 `options.*` 不得静默忽略（C11）**：`#inputs.0.options.rtsp_transport udp` 等未支持键必须拒绝 | 无 | 真实环境：否（走真实 HTTP validate）。返回 422、字段级错误指向 `inputs.0.options`、消息列出可用键（如 `rtspTransport`）；任意未支持键同理；旧「文档写法」配置给迁移提示 | **已实现（`c6cdf0e`）**：真实 HTTP validate 返回 422，字段级错误为 `inputs.0.options 不是支持的字段：请改用 inputs.0.rtspTransport / format / bufferSize / timeout / loop / role / priority`；任意未支持键同理，旧「文档写法」给迁移提示。**仍待补**：旧写法迁移提示的实测输出 |
| T4-56 | **image2 参数去重（C12）**：图片序列输出不得混入视频码控参数 | T4-35 | 真实环境：是（出图 + ffprobe）。argv 中 `-c:v` 恰好 1 次且为 `mjpeg`；无 `-b:v`/preset/level；真实起频道 10s 出图，ffprobe 报 `mjpeg` | **已实现（`c6cdf0e`）**：argv 中 `-c:v` 恰好 1 次且值为 `mjpeg`，不含 `libx264`/`-b:v`/preset 等视频码控参数。**仍待补**：真实起频道 10s 出图 + `ffprobe` 认 `mjpeg` |
| T4-57 | **tvlist 水印字段必须报错（C14）**：`outputs.N.watermark.*` 或 `overlay.watermark` 必须 422 + 字段级错误 + 迁移提示 | T4-41 | 真实环境：是（后半段起频道抽帧）。validate 422、错误指向具体字段并提示迁移到 `watermark.items`；不写水印字段照常通过；profile 水印可起频道、抽帧有白字像素 | **已修复（`1db673f`，双证据收口）**：拒绝路径 HTTP 422 + 字段级迁移提示（`outputs.0.watermark: …请迁移到编码参数 watermark.items`）；profile 水印不误伤——纯黑 640x360 + 白字，频道 RUNNING、5 切片，抽帧 `signalstats` 右下角 有水印 `YAVG 54.76 / YMAX 235`、无水印对照 `YAVG 16 / YMAX 16` |
| T4-58 | **故障快照整读大日志（C4）**：快照不得整文件读入内存 | 无 | 真实环境：是。造 200MB 日志抓快照，进程 RSS 增量 <5MB | **已修复（`0183c74`）**：快照改为流式读取。真跑证据：200MB 日志抓快照耗时 **0.00s**、进程内存增量 **0MB**、快照 45KB、`log_bytes=209715210`（截断前字节数语义与快照内容分离） |
| T4-59 | **故障快照脱敏（C5）**：日志出现 `rtsp://user:pass@host` 必须掩码 | 无 | 真实环境：是。快照与下载内容均掩码凭据 | **已修复（`0183c74` + `5f8917a`）**：同一快照内 `rtsp://admin:SecretPass123@…`、`password=Hunter2`、`token=abcdef123456` 全部掩码，URL 结构保留；`5f8917a` 起下载接口逐行读取并掩码、日志页尾部同函数掩码（单测覆盖），不再原样输出完整日志 |
| T4-60 | **事件/健康/质量样本保留期（C3）**：按保留期清理超期数据 | 无 | 真实环境：否（临时库）。插入超期数据 → 清理 → 剩余符合保留期 | **已修复（`43ae6a2`）**：`pruneEvents(30d, 每频道 5000)`、`pruneQualitySamples(7d)`；`stream_health_samples` 保留期从 7d 改为设计要求的 72h；Scheduler 新增 `cleanup.events`/`cleanup.quality` 每小时任务（daemon 重启后生效）。线上脏数据已清：事件 228,537 → 1,968（`task.stopped` 227,460 → 1,317），单测覆盖超期删除/每频道上限/质量样本窗口 |
| T4-61 | **钩子 fatal 失败后的退避（C17，P1 交付前修）**：fatal 钩子置 FAILED 后必须指数退避（5s→30s→2m→10m，上限后停手等人工），退避期内不重复写事件、不重复抓快照；与 C1 同属“重复写事件/快照”根因，建议同批修 | T4-39 | 真实环境：是。当前 8s 内新增 `task.start_blocked` 10 条（≈1.25/s）、`hook.fatal`/`hook.failed` 各 1/s 且每次重试抓一次快照；修复后 8s 内 `start_blocked` 增量 ≤2，退避期内无重复事件/快照 | **已实现（`c6cdf0e`）**：fatal 钩子置 FAILED 后进 BACKOFF，5s→30s→2m→10m，第 4 次失败进 QUARANTINED 等人工；退避期内直接返回，不重跑钩子、不重复写事件/快照。**仍待补**：修复后 8s 内 `start_blocked` 增量（验收 ≤2）的实测数 |
| T4-62 | **短令牌导致 HTTP 500（C18，P1 交付阻塞）**：令牌文件写入短于 8 位的令牌时，请求返回 HTTP 500（body 是 unauthorized，仅状态码错） | T4-50b | 真实环境：是。令牌文件写 `short` 后请求应 401（或 daemon 启动即拒绝并写日志），不得出现 500；500 计数为 0 | **已修复（`3a45dd0`）**：弱令牌按“未配置/无效”fail-closed，配置加载不再抛异常；提交时实测（Chief 独立复核待定）：token 文件写 `short` → `/admin/signin` 200、API 401 且提示“令牌无效（长度不足 8 位）”；恢复有效令牌后 API 200；当时 427 项测试（现 476） |
| T4-63 | **日志缺失时不再落 0 字节快照（C6）**：任务因日志文件不存在/为空触发故障快照时，不得生成 0 字节快照 | T4-29 | 真实环境：是。无日志或空日志时抓快照应跳过并记 `incident.skipped(log_missing)`，`incident_logs` 不新增 0 字节行 | **已实现（`a547aa1`）**：判空后跳过并记 `incident.skipped(log_missing)`；该提交未带测试，**真跑证据待补**（无日志/空日志两种场景） |
| T4-64 | **failover 频道级默认（C7）**：`#failover.mode` 在频道级给默认，输入级可覆盖；三值 `off` / `failover` / `sequential` 均识别；多 video 角色给提示 | T4-34 | 真实环境：否（配置/单测）。三值解析正确；频道级默认被输入级覆盖；多 video 角色给出提示 | **已实现（`0b841c2`）**：`#failover.mode` 频道级默认 + 输入级覆盖，off/failover/sequential 均识别，多 video 角色提示 role audio；测试 +6（当时 469）；Linux 运行时顺序重试仍留 T3-02/07 |
| T4-65 | **待定义（C8 打磨项）**：编号已给，题目与验收点未提供 | — | 未实现，待补验收点 | **未实现（待定义）** |
| T4-66 | **待定义（C9 打磨项）**：编号已给，题目与验收点未提供 | — | 未实现，待补验收点 | **未实现（待定义）** |
| T4-67 | **待定义（C10 打磨项）**：编号已给，题目与验收点未提供 | — | 未实现，待补验收点 | **未实现（待定义）** |
| T4-68 | **`/health` 状态码契约（正常 200 / 异常 503）**：原实现始终返回 200、degraded 只在 body；按 `shared/README.md` 第 7 节契约改为正常 200、degraded/daemon 离线返回 503，body 保留 `data.status` 与 `data.reason` 便于定位 | T4-01 | 真实环境：是。daemon 正常 → 200；停掉 daemon → 503（站点整体不可达时由 spug 记连接失败）；状态库 integrity 非 ok / degraded → 503 且 body 带原因；`/alert/check` 语义不变 | **已实现**（`bf457de`）：`healthPayload()` 新增 `reason`（`integrity_*` / `daemon_offline`），`/health` 按 `status=ok && daemon=true` 判 200/503，`/alert/check` 只有 warning 时 200 且 `status=warning`。**真跑证据（Chief，2026-12-09）**：daemon 正常 → 200；`pkill` 停 daemon → **503**（body 带 integrity/reason）；恢复后 200；无 critical 时 `/alert/check` 200 |
| T4-69 | **授权相关：设备指纹与设备码（商用插件，私有仓）** | T4-01 | 已实现（私有仓，0.3.1 起）；来源探测、设备码生成与覆盖分支的验收细节见私有仓商用文档，不在公开文档展开 | **已实现（私有仓）**：Linux 真机验证过来源降级与设备码一致性；容器真机未验证，列私有仓待验证清单 |
| T4-70 | **授权相关：授权码校验与状态（商用插件，私有仓）** | T4-69 | 已实现（私有仓，0.3.1 起）；授权码格式、校验规则与状态机以私有仓商用文档为准 | **已实现（私有仓）**：格式/篡改/错设备/过期等负例由私有仓测试覆盖 |
| T4-71 | **授权相关：管理面门禁与激活页（商用插件，私有仓）**：未授权时挡管理面、禁新建任务，已运行频道继续出流；`/health` 例外 | T4-70 | 已实现（私有仓，0.3.1 起）；门禁行为与错误码细节见私有仓商用文档 | **已实现（私有仓）**：302/403/CLI 拦截、激活闭环、已运行频道不断流均由私有仓验证 |
| T4-72 | **授权相关：离线签发工具（商用插件，私有仓）** | 无 | 已实现（私有仓）；工具与密钥均不在公开仓，公开文档不记录路径与命令 | **已实现（私有仓）** |
| T4-73 | **安装/升级集成（无随包密钥文件）**：发布包不带任何密钥文件；安装脚本不生成密钥；升级保留授权状态；`verify`/`doctor` 不输出敏感内容；商用插件安装说明在私有仓文档 | T4-72, T4-08 | **已实现（0.3.1 起，标准版安装侧）**：干净前缀安装 18/18、升级/回滚 9/9；包内无私有工具目录、无 `*.pem`/`*.key`；`INSTALL.md` 补 `install-site.sh`、`verify --strict-health`、升级用新包 `upgrade.sh` |
| T4-74 | **授权测试与文档收口（商用插件，私有仓）**：单测 + HTTP 集成、页面走查无技术栈；设备码来源矩阵 | T4-71, T4-73 | 已实现（私有仓，0.3.1 收口）；0.3.1 包 224,629 字节/108 条目/sha256 `cf42bb32…120ccce`；干净前缀安装 18/18、升级/回滚 9/9；容器/裸机锚点来源列私有仓待验证清单 |
| T4-75 | **运行设置后端联动（规划）**：系统页「运行设置」的**路径/端口**可改并保存，保存后同步站点片段与 systemd unit、校验端口占用、失败回滚；**存储配额已由 T4-46（0.6.2 已发布，`9396244`）落地**，Token 轮换挂 T4-50b，各自独立立项 | T4-48、T4-08 | 真实环境：是（Linux）。改端口后站点与 unit 同步、旧端口释放；路径变更后服务可启动；非法/占用端口拒绝且回滚；不破坏已运行频道 |
| T4-76 | **转码日志级别运行设置**：运行设置新增 `log_ffmpeg_level`（`error/warning/info/verbose/debug`，默认 `warning`，与改动前一致）；经 `RuntimeContext::logFfmpegLevel` 传入转码 argv，替换硬编码 `-loglevel warning`；预览图进程固定 `error`；`config.save` 非法枚举值 422 `settings.invalid`；写盘前读 `runtime.json` 合并，避免只改日志级别冲掉已保存的数值设置；`App::mergeRuntimeOverrides()` 数值键白名单 + 枚举校验，读盘非法值静默回落不抛异常；页面标签用「转码日志级别」以过 T4-50 技术栈回归断言，配置键与 API 字段仍为 `log_ffmpeg_level` | T4-07, T4-19 | **已实现（已验证，`3dc8296`）**：WSL 真 daemon + 真实出流 10s 对照——`warning` 下实例日志 111 字节（无 `Input #0`、无 `frame=`）；`info` 下 4,214 字节，含 `Input #0` 流参数与每秒统计，可用于判断节目源状态；非法值 422、读盘非法值回落 `warning`；公开树 core 642/0。**T4-77 已发布扩展（0.7.0，`e1b1411`）**：级别加 `trace`、默认改 `info`、新增 `log_ffmpeg_full`（默认 `true`）与频道级覆盖；本行 0.6.3 行为保留为当前基线 |
| T4-77 | **运行输出数据、完整记录与接口（已发布（0.7.0），`e1b1411`；2026-12-18 按用户要求调整；提交时测试 WSL 1144 / root 1148；真实 daemon + ffmpeg 证据见开发回报）**：①**输出记录设置**：全局 `log_ffmpeg_level` 扩展 `error/warning/info/verbose/debug/trace`（`trace` 最高），默认由 `warning` 调为 `info`；新增全局 `log_ffmpeg_full`（默认 `true`）；频道级 `#log.ffmpegLevel`（`inherit`/具体级别）与 `#log.fullOutput`（`inherit`/`true`/`false`）；按频道改动使配置摘要变化并触发现有滚动重启、下次运行生效；②**完整记录**：`fullOutput=true` 时每个运行把 stdout/stderr 原始全量写入独立实例日志文件，不截断/不抽样，不传 `-hide_banner`/`-nostats` 等抑制输出的参数，`-loglevel` 用最终级别（最高 `trace`）；③**命令与文件**：`task_runs` 持久化启动时渲染后的最终 `argv`（JSON，返回前脱敏）、`exit_reason`、`log_level`、`log_full`，沿用 `log_path`；在日志同目录写脱敏的 `<日志文件>.cmd`；④**保留**：沿用 `log_keep_days`/`log_max_bytes_per_channel`，最旧优先清理，不删运行中的日志，最新完成运行与最近异常运行的完整日志在保留天数内优先保留，容量过小给出提示；⑤**接口**：`runs` 列表补 `has_argv`/`exit_reason`/`log_available`/`log_bytes`；新增 `GET /api/v1/channels/{name}/runs/{run_id}`（单次运行详情：脱敏 argv、退出原因、日志元数据、本次级别/是否完整、服务器日志文件位置与 `.cmd` 位置）、`GET /api/v1/channels/{name}/runs/{run_id}/log?offset=&limit=`（完整输出按字节分块只读，`download=1` 下载脱敏全文）、`GET /api/v1/channels/{name}/exit-summary`；设置沿用 `POST /api/v1/system/settings` 与频道配置保存；日志文件位置仅在该诊断接口返回，其他接口不返回绝对路径；升级前历史运行标 `argv_recorded=false`；日志清理后标 `log_available=false` | T4-19、T4-29、T4-76 | 真实环境：是（真实 daemon + 真实出流 + 人工制造非 0 退出/信号终止 + 真实多级别输出）。`fullOutput=true` + `trace` 时实跑命令含 `-loglevel trace`、无 `-hide_banner`/`-nostats`，`runs/{id}` 返回的完整命令与进程实际 argv 一致（含最终级别与 `-hls_*` 等参数），日志文件包含该级别输出（如 `Input #0` 及以上）且文件大小与 `total_bytes` 一致、不截断；同目录 `.cmd` 存在且凭据已脱敏；`runs/{id}` 返回真实日志文件位置，其他页面不显示路径；切回 `warning`/`fullOutput=false` 后新运行按新配置生效；修改频道级别/完整输出后重启生效且旧运行记录不被改写；`rtsp://user:pass@`、`token=` 在 argv/日志输出/`.cmd`/下载中掩码且结构保留；`runs/{id}/log?offset` 分块拼接与日志原文件逐字节一致、`download=1` 一致；>1MB 日志分块读取不整文件一次载入；普通停止 `exit-summary` 为空，`kill -9` 或不可达源后有退出码/信号与原因；历史 run 标 `argv_recorded=false` 且不伪造指令；删除日志文件后 `log_available=false` 不报 500；清理后保留最近运行/最近异常运行，运行中日志不被删；非法级别/非 bool 返回 422 |
| T4-78 | **运行输出 UI（高级模式常用入口；已发布（0.7.0），`b4aa621`；2026-12-18 调整；提交时测试 WSL 1168 / root 1172；W105 真实页面冒烟通过；W109 真实站点与真实浏览器点击走查通过；D1 修复 `b47f17d`）**：按 03 §5.4.1——高级模式频道详情新增**「运行输出」tab**（与 配置/日志 同级，常用入口；简单模式经「高级信息 → 运行输出」），页内：E0 运行列表 + 选中运行的完整命令（只读等宽/复制/凭据隐藏）、完整输出（查看/下载全文）、服务器日志文件位置与 `.cmd` 位置（可复制）、本次级别/是否完整记录、**输出记录设置**（保存完整输出 继承/开/关、日志级别 继承/错误/警告/信息/详细/调试/跟踪最高、保存后重启生效说明、「最大程度记录」= 开+trace 二次确认并提示磁盘占用与重启、可恢复继承）；E1「运行实例」行内「指令」、E3「日志」tab「完整输出」均为快捷入口并回同一数据；E4/E5/E6 异常退出摘要 + 原因面板 + 状态徽标/运行实例/事件行跳转；转码 tab 诊断折叠保留「当前计划指令」并标注「下一步启动使用」；**技术诊断例外**：本页可显示实际 ffmpeg 命令、参数、原始日志与服务器日志文件位置，其他页面/概览/健康/列表/监控保持中性词且不出现这些内容；**已发布（0.7.0，`b4aa621`）；D1 只读展示脱敏修复 `b47f17d`** | T4-77、T4-19 | 真实环境：是（真实频道 + 至少一次异常退出 + 手动停止对照 + 完整记录开/关与 trace 实跑）。高级模式有「运行输出」tab 且简单模式「高级信息」可达；完整命令与接口/实际 argv 一致、复制内容脱敏；完整输出分块首尾与下载一致、不截断，空/已清理/非完整记录有说明；日志文件位置与磁盘实际文件一致、`.cmd` 可复制；保存完整输出/级别后页面/接口生效于下次运行并触发重启；「最大程度记录」实跑产生 trace 级日志并提示磁盘；历史 run 显示未记录说明并可跳转当前计划；正常停止不出现异常退出摘要，异常后摘要/原因面板与 `runs/{id}`/`exit-summary` 一致；状态徽标链接仅在失败/退避中/隔离中/残留进程出现；概览/健康/列表/监控不含命令/输出/文件位置；除诊断视图外的页面仍通过 T4-50 技术词扫描，诊断视图单独豁免 |
| T4-79 | **运行输出验收与回归（已验证（真实站点，W109），2026-12-20，`b47f17d`；2026-12-18 调整）**：真实环境回归（完整记录开/关、日志级别 error→trace、默认 info、按频道覆盖与恢复继承、真实流异常/正常退出、退避/隔离/残留进程、多频道隔离、日志清理与轮转后、最新/异常日志优先保留、历史数据）、脱敏与页面检查（普通页面无技术词与路径；诊断视图例外单独检查；D1 只读展示凭据统一脱敏）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11） | T4-77、T4-78 | 真实环境：是（干净前缀真实频道）。W109 在干净 worktree `b47f17d` + 独立真实 FrankenPHP 站点 18791/18792 + 真实 daemon/ffmpeg 出流 + Windows 无头 Edge 159 真实点击复验：D1 修复通过、无新缺陷，全流程清单与浏览器点击走查通过；`b47f17d` 测试 WSL 1197 / root 1201；证据见 `t4-79-d1-retest.md` 与 `t4-79-acceptance.md` |
| T4-80 | **系统 tmpfs 探测与服务目录初始化（已发布（0.7.0），`2fef0f9`）**：读 `/proc/mounts` 找 `fstype=tmpfs` 并用 `statfs` 魔数 `0x01021994` 复核，列出可写挂载点（挂载点/总容量/可用/可写/推荐）、排除只读、根 `/` 与系统保留挂载；自动选择顺序 `/dev/shm`（可用且容量满足）→ 其它 tmpfs 按可用空间降序；全局键 `storage.tmpfs.serviceRoot`（默认 `streaming2026/live-transcoder`）、`storage.tmpfs.preferMount`；配置保存时初始化 `<mount>/<serviceRoot>/<channelId>/`（0750、运行用户属主、幂等、realpath 在挂载点内、拒绝符号链接穿越；事件 `storage.tmpfs.prepared`）；启动/preflight 复检并自动重建（容器重启丢目录）；挂载丢失/只读/容量不足 → 输出启动失败 `storage.tmpfs.unavailable`（FAILED，不静默写磁盘）；频道删除只删 `<serviceRoot>/<channelId>`；新增 API `GET /api/v1/system/tmpfs`、`POST /api/v1/system/tmpfs/prepare`（幂等，管理员）；`tvatask doctor` 输出 `storage.tmpfs.*`；系统页内存盘卡扩展「重新检测／初始化服务目录／清理未引用目录」；**实现补充**：新增 `POST /api/v1/system/tmpfs/cleanup`（清理未引用目录，文档已回填） | T4-46、T4-19 | 真实环境：是（真实 daemon + 真实 `/dev/shm`；有 root 时另挂一块 tmpfs 验证多挂载点）。`/dev/shm` 被检测为可写 tmpfs 并标推荐；`prepare` 创建 `<mount>/<streaming2026/live-transcoder>` 且权限/属主正确，重复调用幂等；删除 `/dev/shm/.../channels/<id>` 后启动自动重建并记事件；挂载点设为只读/删除后输出 FAILED 且原因为 `storage.tmpfs.unavailable`、无磁盘回退写入；符号链接/`..` 路径被拒；删除频道只移除对应子目录；API 与 doctor 输出字段完整；页面卡按钮可用 |
| T4-81 | **输出存储配置重设计（内存优先，已发布（0.7.0），`2fef0f9`）**：`outputs[].storage.mode=memory\|disk`、`mount`、`root`（HLS/DASH 有效）；新建输出在检测到可用 tmpfs 时默认 `memory`（推荐），否则默认 `disk` 并提示；旧配置缺省 `disk` 保持 0.6.2 行为不静默迁移；频道级 `storage.type=tmpfs` 等价默认 `memory`；内存输出必须 `storage.maxBytes>0` 且 `≤ 挂载可用空间×80%`（否则 422 `storage.tmpfs.insufficient`）；无可用 tmpfs → 422 `storage.tmpfs.unavailable`（给「改用磁盘」）；指定挂载点无效 → 422 `storage.tmpfs.invalid`；`memory` 输出 `preview.path` 默认磁盘 `<paths.media>/preview/<channelId>`，显式 tmpfs 时 `preview.retention ≤ 30m`（否则 422 `preview.retention.too_long_for_tmpfs`）；新建/编辑向导「输出存储」二选一（内存盘推荐/磁盘，显示挂载点、可用容量、预计占用、配额校验与失败提示）；服务访问页不再编辑存储，只读展示解析后的存储并链接到频道输出配置；`publish.storage.*` 仅兼容读取 | T4-80 | 真实环境：是（真实 daemon/site + 配置保存接口/页面）。有 `/dev/shm` 时新建 HLS 输出默认选中内存盘，保存后配置为 `storage.mode=memory`、root 派生 `<mount>/<serviceRoot>/<channelId>`；升级前无 storage 字段的配置读取为 disk 且运行行为不变；无可用 tmpfs（或 preferMount 指向无效挂载）时保存 422 `storage.tmpfs.unavailable` 并向导给出「改用磁盘」；`maxBytes > 可用×80%` 保存 422 `storage.tmpfs.insufficient`；指定非 tmpfs/只读挂载 422 `storage.tmpfs.invalid`；内存输出预览默认落磁盘，显式 tmpfs 且 retention=35m 拒绝；服务访问页只读展示、无存储编辑项 |
| T4-82 | **内存输出更严格清理与生命周期（已发布（0.7.0），`2fef0f9`）**：新增 `storage.memorySweepSeconds`（默认 **15s**，范围 5–60；含 `memory` 输出的频道不可关闭）与 `storage.memoryHotInterval`（默认 **1s**，范围 1–5）；含内存输出的频道 `cleanup.segments` 按 15s 调度（纯磁盘仍 300s）且频道启动前先跑一次；`storage.hot` 按 1s 检查 80/90/95 保护（纯磁盘 5s）；`outputs[].deleteThreshold` 内存输出默认 **1**（0 仍拒）；兜底窗口内存输出下限 **15s**（`max(15, (list_size+delete_threshold)×segment_duration)`，磁盘仍 60s）；`memory` 输出频道停止/禁用/删除时清空 `<serviceRoot>/<channelId>`（重启保留）；残留未引用目录由 sweep 与系统页「清理未引用目录」清理；预览/雪碧图在内存 sweep 内按保留期清理；挂载丢失/满沿用 80/90/95 与 `PAUSED` 机制并写事件 | T4-80、T4-81 | 真实环境：是（真实出流）。（1）内存频道 `segmentDuration=2s`、`list=5`、`threshold=1`：观测清理事件间隔 ≈15s、热检查 1s、窗口内切片数稳定在 `list+1` 附近；（2）人为放入未引用旧切片/临时文件，在窗口+15s 内被删且被引用切片不被删；（3）停止频道后其内存目录清空，重启（restart）目录保留；删除频道后目录移除；（4）`segment_sweep_seconds=0` 对内存频道仍按 15s 生效（或非法值 422）；预览默认在磁盘、显式 tmpfs 预览按 ≤30m 清理；（5）挂载满时触发 90% 清理/95% 暂停，回落后恢复 |
| T4-83 | **ffmpeg HLS 输出选项补齐（已发布（0.7.0），`2fef0f9`）**：按 01 §2.7.12 第 5 节——`hls.flags[]` 默认加 `temp_file` 与 `independent_segments`（TS/fMP4 均生效），允许可选 `program_date_time`；拒绝 `single_file`、`split_by_time`、`iframes_only`、`round_durations`、`second_level_segment_*`、`-hls_segment_size`、`-hls_enc*`/`periodic_rekey`（保存 422 `hls.flag.unsupported` 并列出可用项）；`hls.initTime` 生效时去 `append_list` 的规则保持；`temp_file` 遗留临时文件纳入兜底清理窗口；LL-HLS 仍未实现 | T2-25、T4-19 | 真实环境：是（真实 ffmpeg 8.0.1 出流）。`tvatask plan`/实跑 argv 含 `-hls_flags` 的 `temp_file` 与 `independent_segments`（受支持时）；TS 与 fMP4 各出流一次且 `playlist.m3u8` 可解析、含 `EXT-X-INDEPENDENT-SEGMENTS`、稳定运行后无遗留 `.tmp`；开启 `program_date_time` 后 playlist 出现 `EXT-X-PROGRAM-DATE-TIME` 且切片边界不变；`split_by_time`/`single_file` 等请求 422 且提示可用 flag；`hls.initTime` 开启仍去掉 `append_list` 且首列表更快（回归） |
| T4-84 | **内存优先输出验收与回归（已发布（0.7.0），`2fef0f9`）**：真实环境端到端回归（有/无 tmpfs、容器小容量场景、目录初始化与重建、挂载丢失、清理间隔实测、热检查、ffmpeg 选项、预览落盘、停止/删除清空、页面文案与无技术栈检查）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11） | T4-80~T4-83 | 真实环境：是（干净前缀真实 daemon + 真实出流 + 可用的 `/dev/shm`/额外 tmpfs）。检查清单逐项通过并留证据（命令输出/事件/时间戳）；无 tmpfs 时默认磁盘且提示准确、不报 500；有 tmpfs 时默认内存盘；清理间隔与热检查实测接近 15s/1s；页面源码与走查无禁止技术栈字样（系统页内存盘卡为例外）；`tests/run.php` 记录确切 passed/failed；文档状态与实际一致 |
| T4-85 | **频道快速配置/高级配置分层与描述字段（已发布（0.7.0），`a245f77`）**：新建默认「快速配置」仅 5 项（频道名、描述、频道 ID 自动/手填/重新生成、输入地址一个主源 URL、编码配置默认或已有参数、描述可选 ≤200 字）；服务端自动补默认（`transcode`、1 个 HLS 输出、输出存储内存盘优先按 T4-81 否则 0.6.2 默认、切片 10s/列表 6/`hls.initTime` 1s（2026-12-24 新建默认改为 10s：已实现（代码+单测）；显式配置优先）、`enabled=true`（2026-12-28 新建默认启用并自动启动，实现中/未验证；已有频道显式停用不变）、默认自动发布（2026-12-25 改，实现中/未验证）、预览/质量/重启/钩子/源池默认关空）；「展开高级配置」带入已填 5 项进入原完整步骤表单；编辑时配置 tab 顶部快速修改（输入地址/编码配置/描述；频道名/ID 只读），只改基础字段、**不重置高级配置**；改地址/编码触发滚动重启，改描述不重启；新增 `#description`（≤200 字，仅展示、不参与计划与摘要、变更不触发重启）；API：`POST /api/v1/channels` 支持快速载荷、`PATCH /api/v1/channels/{name}/basic`（带 `if_digest`）、`GET /channels/{name}` 与 `/channels` 返回 `description`；快速创建与高级配置共用同一校验/dry-run/预检/原子保存；旧「极简模式」仅作高级配置兼容入口 | T4-01、T4-19、T4-31 | 真实环境：是（真实 daemon + 真实出流/可预检源）。仅提交 5 项快速创建成功（默认启用并自动启动（2026-12-28 改，实现中/未验证）、标准 tvlist、含 1 个 HLS 输出与默认参数、未发布 `/live/<id>/` 404 属预期（历史验收口径；2026-12-25 起新建频道默认自动发布））；频道 ID 留空自动生成、手填合法落库、冲突/保留名/非法格式 422；无效输入地址/预检 fatal 不创建并给字段级错误、可进高级配置；进入高级配置可见已填 5 项并可改其他项保存；快速编辑改地址/编码配置生效且按规则重启、改描述成功且不触发重启；`PATCH` 不带/错 `if_digest` 返回 409；`PATCH` 后原有高级配置（输出/HLS/存储等）保持逐字节一致；详情/列表返回 `description`，超 200 字 422；原极简模式入口仍可用 |
| T4-86 | **快速配置/高级配置验收与回归（已发布（0.7.0），`a245f77`）**：真实环境端到端回归（快速/高级/快速编辑/预检失败/旧配置兼容）、页面文案检查（无内部字段名/摘要/digest/设计说明）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11） | T4-85 | 真实环境：是（干净前缀真实 daemon + 真实出流）。检查清单逐项通过并留证据；页面与接口无内部字段名/摘要泄露；旧 tvlist/hls 极简模式正常；`tests/run.php` 记录确切 passed/failed；文档状态与实际一致 |
| T4-87 | **服务访问缺省路径与存储根映射（已验证（真实站点，W105，2026-12-20，`bd4481e`））**：重做服务访问配置为「前缀 → 存储根」映射：`publish.defaultPath`（默认 `/`，支持根目录 URL `/abc/playlist.m3u8`；可设 `/live` → `/live/abc/playlist.m3u8`；规范化、保留名/重复/重叠/路径安全 422）；`publish.root`/`publish.storage`（缺省路径存储根：默认按输出存储内存盘优先（T4-80/81），可显式设为内存文件系统目录如 `<挂载点>/<serviceRoot>`、磁盘或自定义绝对目录；可写与安全校验；内存盘按 T4-82 严格清理/配额）；`publish.aliases[]`（额外前缀如 `/live` 指向同一或另一根，单频道多前缀 URL 生效，可删）；频道 HLS/DASH 输出默认目录 = 缺省根下 `<channel_id>/`；**频道高级配置自定义输出目录不在任何映射根下 → 不生成 URL、不暴露，列表/详情标「自定义输出目录，未通过服务访问提供」**，落在某个根下按该前缀暴露；修改映射前返回受影响频道/输出与新旧 URL 并二次确认；旧模式兼容（`root-compat` ≡ 缺省 `/`、`dedicated-port` ≡ 同映射+独立端口、`none` ≡ 无映射、旧 `live-path` 的 `/live/<id>.m3u8` 与 `/live/<id>/` 保留兼容别名；`publish.storage.*` 仅兼容读）；API `GET/PUT /api/v1/publish/settings`（GET 带 `channelId` 返回示例 URL；PUT 返回受影响列表、带 `if_digest`）；发布/应用/探针覆盖多前缀；默认不自动发布与未发布 404 预期保持（历史；2026-12-25 起新建频道默认自动发布，见进度快照） | T4-45、T4-80、T4-81 | 真实环境：是（真实 daemon + frampp 站点 + curl）。默认 `/` + 内存盘根：频道 `abc` 输出落 `<缺省根>/abc/`，显式发布后 `GET /abc/playlist.m3u8` 200（ABR `master.m3u8`、DASH `manifest.mpd` 命名正确）；把缺省路径改 `/live`：确认后 `/live/abc/playlist.m3u8` 200、旧路径按映射更新；增加额外前缀 `/live`（缺省仍 `/`）：`/abc/playlist.m3u8` 与 `/live/abc/playlist.m3u8` 均 200，删除后对应 404；存储根设为 tmpfs 目录（如 `/dev/shm/streaming2026/live-transcoder`）：产物实际落在该目录并可 200，内存配额/清理/保护生效；根不可写/非 tmpfs/含 `..`/symlink 逃逸 → 422；前缀非法/重复/重叠/保留名 → 422 字段级；高级配置把输出 target 改到映射根外：不生成 URL、列表/详情标自定义未暴露、无站点映射，改到另一映射根内则按该根前缀暴露；修改映射返回受影响频道与新旧 URL，重复保存幂等；未发布仍 404 且不计 error；`GET /publish/settings?channelId=abc` 返回的 URL 与示例一致 |
| T4-88 | **服务访问路径映射验收与回归（已验证（真实站点，W105，2026-12-20，`bd4481e`））**：真实环境端到端回归（根目录 URL、`/live` 缺省前缀、额外前缀、内存盘根、高级自定义目录不暴露、旧模式/旧 URL 兼容、修改映射确认与回滚、页面文案/无技术栈检查）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11） | T4-87 | 真实环境：是（干净前缀真实 daemon + frampp 站点 + curl）。检查清单逐项通过并留证据；旧 `publish.mode` 配置与 `/live/<id>.m3u8`、`/live/<id>/` 兼容可用；页面无内部字段名/摘要泄露；发布/回滚/探针在多前缀下正确；`tests/run.php` 记录确切 passed/failed；文档状态与实现一致 |
| T4-89 | **简单服务模式 / 高级模式（频道添加与管理，已发布（0.7.0），`a245f77`）**：默认**简单模式**；右上角「高级模式」开关（浏览器记住偏好，可设默认），切换只改界面呈现、不改后端/API/校验/配置、不丢数据。简单模式：列表基础列（频道名/ID、状态、质量徽标、输入摘要、最近更新、缓存大小、操作）；新建/编辑只暴露 5 项（T4-85）；详情默认「服务基本视图」（T4-90）。高级模式：原完整列（类型/输出协议/码率/CPU/内存/重启次数/运行时长/最近事件/批量操作）、完整步骤式表单与原 11 个标签页；详情「概览」= 基本视图 + 原概览。**简单模式不删除高级/诊断能力**：原标签页收进「高级信息」；运行诊断入口（5.4.1）仍可从异常状态链接与「高级信息」进入 | T4-85、T4-19 | 真实环境：是（真实 daemon + 页面走查）。简单模式下列表/新建/编辑/详情符合上述；切换高级模式后原全部列、完整表单、11 个标签页可见，切回简单模式数据不变；简单模式下可经异常状态链接与「高级信息」打开退出原因/日志/运行实例；模式切换不修改配置（digest 不变）；页面无内部字段/摘要/设计说明；`/api/v1/channels` 与配置接口不因模式变化 |
| T4-90 | **频道详情服务基本视图与更新历史（已发布（0.7.0），`a245f77`）**：详情按顺序展示 4 组基本数据：①切片情况（列表切片数、目标/实际平均时长、最新切片序号与时间、列表窗口时长、播放列表最近更新时间）；②缓存大小（输出占用字节 + 配额占比；内存盘挂载点/总容量/可用/本频道占用/保护状态；磁盘目录占用）；③更新情况（最近更新距今、预计间隔、状态 normal/slow/bad/stalled/unknown，倍数口径与质量一致；停止/暂停/断流合成状态）；④更新历史记录（最近 10 条，可展开 50/翻页/类型筛选；类型含切片更新/播放列表更新/异常/重启/清理/暂停与恢复/源切换；异常行可关联事件/退出原因）。新增轻量表 `stream_update_history`（字段见 01 §2.6.3）；采集：切片/列表更新合并去重写一条、停更/异常 10s 采样、重启/清理/暂停恢复/切源各一条；每频道保留 **24h/500 条**，随 `cleanup.segments`/`cleanup.cold` 清理，索引 `channel+at`、写入不阻塞主循环；新增 API `GET /api/v1/channels/{name}/service-summary`、`GET /api/v1/channels/{name}/update-history?limit=&since=&kind=`；5s 刷新、采样复用存储热检查≤5s、缺失显示「—」/空态不编造 | T4-89 | 真实环境：是（真实出流，segment=2s/list=6）。切片数/时长/最新序号与时间与 playlist 及文件一致；缓存大小与目录实际占用、配额占比一致（内存盘显示挂载点/容量/保护状态）；正常运行时更新状态 normal、历史出现更新记录；停更/断流后按实际切片时长倍数进入 slow/bad/stalled（≥1×/2×/3×）并写入异常历史；重启/清理/暂停恢复/切源各留记录；停止频道显示「已停止/无更新」且不再新增历史；超 24h/500 条按策略清理且 API 分页/筛选正确；详情 5s 刷新、无假数据；`tests/run.php` 记录确切 passed/failed；文档状态回填 |
| T4-91 | **简单/高级模式与基本视图验收与回归（已发布（0.7.0），`a245f77`；T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109））**：真实环境端到端回归（列表/新建/编辑/详情在两种模式下、基本 4 组数据、更新历史保留清理、诊断入口可达、页面文案/无技术栈/无开发内容、切换不丢配置与 digest 不变）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11） | T4-89、T4-90 | 真实环境：是（干净前缀真实 daemon + 真实出流）。检查清单逐项通过并留证据；页面与接口无内部字段名/摘要/设计说明；切换模式 digest 与配置不变；诊断入口仍可达；`tests/run.php` 记录确切 passed/failed；文档状态与实现一致 |
| T4-92 | **外部进程快照与 API（规划，未实现；2026-12-18 用户要求）**：supervisor 登记本服务启动的全部外部进程（转码引擎 ffmpeg、预览/雪碧图批处理、质量/探测 ffprobe、源预检、抓包/解析、hooks 等）并在启动/退出时更新；每核验周期（运行设置 `process_audit` 默认开、`process_audit_interval` 默认 1s、范围 1–10s）写当前快照表 `runtime_processes`（字段见 01 §3.17）；**应有转码进程**按频道期望态（启用/计划窗口内或按需活跃/未暂停）与当前 plan 的进程角色得出；实际通过登记身份 + `/proc` 复核（pid/pgid/start_ticks/boot_id/cmdline）；状态 `running/missing/unexpected/transient`，按计划不运行不算缺失，启动宽限（默认 5s 或 2 个周期），连续 2 周期仍缺才判缺失；`/proc` 不可读/守护进程未运行/快照超 3 周期 → `stale`/无法核验（不得显示为 0/缺失）；`argv` 脱敏；新增 `GET /api/v1/channels/{name}/processes`、`GET /api/v1/system/processes?status=missing|unexpected|all`；只读，不提供杀进程动作；`log_path` 仅用于关联诊断视图 | T4-01、T4-19、T4-77 | 真实环境：是（真实 daemon + 真实 ffmpeg/ffprobe + 真实出流）。运行中的频道接口返回应有 1/运行 1（PID/PGID/启动时间/脱敏命令/run_id/日志可用）；`kill -9` 录制 ffmpeg 后：宽限内不误报，超过后 `missing` 并给原因（异常退出等）；正常停止/停用/窗口外/按需空闲/暂停返回按计划不运行、不计缺失；启动预览/质量/雪碧图批处理时出现 `transient` 运行行且退出后消失、不计缺失；造一个命令行匹配本服务的非登记进程 → `unexpected` 且不误认无关进程（PID 复用/启动时间校验）；停 daemon 或冻结快照 → `stale`/无法核验；`process_audit=false` → 未开启核验；`process_audit_interval` 生效（1/5s 实测）；频道接口与全局接口/筛选一致；命令脱敏；日志清理后 `log_available=false`；非法间隔 422 |
| T4-93 | **外部进程 UI（高级模式；规划，未实现）**：按 03 §5.4.2/§5.8.2——①频道详情新增**「进程」tab**（高级模式；简单模式经「高级信息 → 进程」）：概要（应有/运行/应有未运行/意外/按需短进程、正常/异常、更新时间）、应有转码进程（状态、PID/PGID、启动时间/时长、脱敏命令、原因、跳「运行输出」/退出原因/重试）、其他外部进程（短进程仅运行中显示）、意外/残留（只读说明）；按计划不运行原因、守护进程未运行「无法核验」、空态、5s 刷新（隐藏暂停）、不提供杀进程动作；高级模式概览加一行进程摘要（点击进「进程」tab）；②高级模式系统页新增「外部进程」入口/总览（5.8.2）：概要计数、**应有未运行**列表默认突出、意外/残留、全部列表与筛选、跳频道「进程」/「运行输出」；简单模式不显示该总览；③运行设置新增「外部进程核验」开关（默认开）与核验间隔（1–10s，默认 1s，仅高级模式可见）；④「进程」/「外部进程」属技术诊断例外可显示命令/PID，其他页面保持中性词且不含这些内容；未实现前不渲染、不置灰占位 | T4-92、T4-78 | 真实环境：是（真实频道 + 真实出流 + 人工制造缺失/意外/短进程）。高级模式频道有「进程」tab、简单模式「高级信息」可达；运行中显示运行进程与 PID/命令/启动时间/运行时长；kill ffmpeg 后按日志宽限转为「应有未运行」并显示原因与跳转；正常停止/窗口外/按需空闲显示按计划不运行；预览/质量运行中显示短进程、退出后消失；造残留进程显示意外/残留（只读）；系统页「外部进程」显示计数、应有未运行列表与筛选、跳转正确；无缺失显示明确正常态；daemon 停/快照过期显示「无法核验」；开关/间隔保存生效且不影响转码；简单模式不露总览/其他页面无进程命令/PID 泄露；5s 刷新、隐藏暂停；页面无「可点无反应」与假数据 |
| T4-94 | **外部进程可见性验收与回归（规划，未实现）**：真实环境端到端回归（真实 daemon + 真实 ffmpeg/ffprobe/预览/质量/hook；应有转码运行/停止/禁用/窗口外/按需空闲/暂停、kill -9、spawn 失败、退避/隔离、多频道隔离、短进程、意外/残留、PID 复用防护、快照过期/daemon 离线、核验开关/间隔、日志清理后）、页面与接口一致性、脱敏与文案检查、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11/13） | T4-92、T4-93 | 真实环境：是（干净前缀真实 daemon + 真实出流）。全流程清单通过并留命令/输出/截图或文本证据；缺失检测不误报、不把按计划不运行计为缺失、不把无关进程判意外；多频道互不影响；daemon 离线/快照过期与核验关闭有明确说明；页面与 API 数据一致且刷新正常；命令脱敏；简单模式/其他页面无进程数据泄露；`tests/run.php` 记录确切 passed/failed；文档状态与实现一致 |

| T4-95 | **夜间通用重启与频道级定期重启覆盖（规划，未实现；2026-12-18 用户要求）**：全局 `lifecycle.nightlyRestart` 默认 **true**、`lifecycle.nightlyRestartAt` 默认 **04:00**（服务器本地时区 HH:MM）、`lifecycle.nightlyRestartSpread` 默认 **30m**（0–120m）；supervisor/Scheduler 每天对正在运行且期望运行的频道按频道稳定偏移在 `at + 0..spread` 内滚动重启一次；只对运行中频道，跳过启动中/重启中/退避/隔离/暂停/按需空闲/窗口外/停用/停止中并记 `restart.scheduled.skipped`（原因）；同一频道同一时刻只触发一个；重启走正常停止/启动，保留输出/切片/时移/配置，不计失败、不触发熔断、不改 `desired_state`，完成重置失败窗口；事件 `restart.scheduled`/`restart.scheduled.skipped`；频道「健康」/系统设置显示生效策略、下次计划重启与最近计划重启；频道级 `#lifecycle.restartMode`（inherit/off/interval，默认 inherit），interval 用 `#lifecycle.restartInterval`（1–24 整数小时，默认 6h）+ `#lifecycle.restartJitter`（默认继承全局 5m），启用后不叠加全局夜间重启；兼容旧键：显式非 off 固定间隔按原模式、显式 off 频道保持关闭、未显式设置按新默认夜间重启；夜间的 `at`/`spread`/间隔/模式非法 422；设置保存只影响调度（不立即强停） | T1-14、T4-19 | 真实环境：是（真实 daemon + 真实出流）。把起始时间设为 1–2 分钟后的时间、错峰设 30–60s：真实运行频道在窗口内被重启一次，事件 `restart.scheduled`，PID 改变后回到 RUNNING、切片继续产出、配置/数据未丢；不在窗口内的频道不重启；已暂停/退避/隔离/窗口外/按需空闲/停用频道被跳过且事件给原因；不计失败/不触发熔断；频道自定义 `interval` 间隔到点重启、`off` 不重启、`inherit` 跟随夜间；显式旧 `off` 不因升级开始夜间重启、显式旧固定间隔仍按间隔；`spread` 多频道错峰（不同时刻）；非法 `at`/`spread`/间隔 422；重启期间/之后无残留进程；夜间设置保存不立即重启正在运行频道 |
| T4-96 | **频道可选质量监控扩展与质量触发重启（规划，未实现；2026-12-18 用户要求）**：`quality.enabled` 默认 false（按频道可选）；检查项在现有 `streams/timestamps/continuity/decode` + 切片完整性基础上新增可选的 **`segment_size`（切片大小变化）**与 **`log`（日志丢包/损坏）**；`segment_size`：最近 N 个切片大小（默认 10）对比滚动基线（默认前 30 片中位数/上一次检查），相对变化默认 warn ≥20%、bad ≥40%（可配），短/空/部分切片单列，按输出；`log`：在检查窗口内统计日志中的丢包/损坏/连续性/DTS/解码错误模式（默认 ≥1 warn、持续/≥3 bad，可配），依赖当前运行日志/完整输出（T4-77），未开启完整输出时样本标“可能不完整”并提示，不静默改配置；低优先级周期任务，不二次拉源；结果写 `quality_samples`（新检查项与漂移指标），接口 `/api/v1/channels/{name}/quality` 可查；`quality.action` 默认 **alert** 仅告警，显式 `restart` 时连续 2 次 warn 或 bad、距上次质量重启 ≥ `quality.restartCooldown` 默认 30m 才触发滚动重启（事件 `restart.quality`，不计失败/不熔断/不改配置；不运行/暂停/退避/隔离跳过；冷却后可再触发）；`lifecycle.restartMode=off` 仅关闭定期重启，不覆盖显式 `quality.action=restart` | T4-26、T4-27、T4-29、T4-77、T4-95 | 真实环境：是（真实 daemon + 真实出流；用可控手段制造切片大小变化与日志丢包/损坏样本）。开启质量监控的频道产生 `quality_samples`，包含 `segment_size`/`log` 结果；切片大小相对基线下降超阈值分别得到 warn/bad，阈值改配生效；日志含丢包/损坏/DTS 错误行时 `log` 告警计数正确，未开完整输出/日志缺失时明确标注不完整不误判；短切片/空切片单列；未开启质量监控的频道无额外质量任务/开销；质量检查不二次拉源；`quality.action=alert`（默认）连续 warn/bad 只告警、频道不重启；改为 `restart` 后连续 2 次 warn 或 bad 在冷却后触发一次 `restart.quality` 滚动重启（PID 变化、不计失败、不改配置），冷却内不重复、暂停/退避/隔离/未运行不触发；事件与质量样本可查；阈值/间隔/动作非法 422 |
| T4-97 | **重启/质量监控 UI 与验收回归（规划，未实现；2026-12-18 调整）**：按 03 §5.4.3/系统设置——系统设置「运行设置」新增全局夜间重启（开关默认开、开始时间默认 04:00、错峰 30m、旧固定间隔兼容项）、频道高级配置「定期重启」（继承全局/关闭/自定义 1–24h 默认 6h）与「额外质量监控」（开关默认关、检查项含切片大小变化/日志丢包、间隔、质量劣化时自动重启默认关、冷却 30m、阈值说明）；频道「健康」页显示生效策略/下次计划重启/最近计划或质量重启；「质量」页显示新检查项/漂移指标/最近质量重启；「事件」可查 `restart.scheduled|skipped|quality`；页面说明额外开销、完整输出依赖与默认仅告警，不静默改配置、不因保存计划设置立即强停频道；真实环境回归（默认夜间重启、频道覆盖、多频道错峰、跳过原因、旧配置兼容、质量检查新项、质量触发重启/仅告警、冷却、不二次拉源、失败/隔离/暂停、页面文案无开发内容）、`tests/run.php` 实测数与文档状态回填（01/02/03/04/11/14） | T4-95、T4-96 | 真实环境：是（干净前缀真实 daemon + 真实出流 + 可控质量样本）。系统页/频道页设置可保存并在下次调度/质量任务生效；默认夜间重启在窗口内对运行频道生效，频道覆盖/旧配置兼容与跳过原因正确；健康/质量页显示下次重启、策略、新指标与最近质量重启；质量触发重启仅在显式开启且条件/冷却满足时发生，默认仅告警；质量页显示日志可能不完整提示；多频道互不影响；页面与接口一致；无「可点无反应」与假数据；`tests/run.php` 记录确切 passed/failed；文档状态与实现一致 |

| T4-98 | **默认输出目录跟随服务访问 + 目录归属/类型提示（已验证（真实站点，W105，2026-12-20，`bd4481e`）；提交 `6726dbf`/`d6814de`；2026-12-18 补充）**：新频道/快速配置的 HLS/DASH 默认输出目录 = 服务访问缺省根下 `<channel_id>/`（`publish.root=auto` 按 B 批内存优先/磁盘默认；`publish.root` 显式内存盘或其他目录时落在该根下；不写死 `media/hls`）；快速配置不询问路径；高级配置/编辑输出目录提供「跟随服务访问（默认）」或自定义目录；服务端/API 返回每个输出的归属解析 `{followsDefault, inServiceRoot, prefix, root, rootType: memory\|disk\|custom, exposed, url?}`；UI 实时显示「服务访问子目录 · 缺省/额外前缀 · 内存盘/磁盘/自定义目录」或「自定义目录（用户管理）：不在服务访问根下，不提供访问地址」；修改路径即时校验（非法/保留/符号链接 422）；不在映射根下的自定义目录由用户管理、不随服务访问默认根调整移动；修改映射的受影响列表区分跟随默认与自定义目录（自定义目录仅重新判定是否落在映射根下）；保存后跟随默认的目录随根变化、自定义目录不变；页面/API 不出现内部键名设计说明；**已验证（真实站点，W105，2026-12-20，`bd4481e`）** | T4-87、T4-88、T4-81 | 真实环境：是（真实 daemon + 真实 frampp 站点 + curl/页面）。快速创建不填路径，默认输出落在服务访问缺省根 `<id>/`（auto=内存盘优先/磁盘默认；显式 `publish.root=/dev/shm/...` 或自定义目录时落在该根）；高级配置/编辑显示归属与类型标签正确（服务访问子目录 · 缺省/额外前缀 · 内存盘/磁盘；自定义目录用户管理、不暴露）；改缺省根后跟随默认的频道目录/URL 更新，自定义目录不动且曝光按新根重算；PUT 受影响列表区分两类；非法/保留/越界 422；页面无内部字段名/设计说明；既有 A/B 批默认行为不回归 |
| T4-99 | **预览图生成配置与清理（2027-01-01 用户确认；1.0.5 实现完成；QA 复测通过（1461 passed / 11 failed 已知环境/时序项；1.0.5 断言 56/56 PASS）；最终包 595,012 字节，sha256 f3c39444…；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`；备份 `releases/1.0.5/backup-20270101-080621`））**：高级配置（新建高级向导/编辑向导）在输出步骤新增「预览图」分组，编辑 `preview.enabled`（默认关）、`preview.interval`（60s）、`preview.size`（320x180）、`preview.format`（jpg/png/webp）、`preview.retention`（6h，off/0 可关）、`preview.path`（可选绝对路径；不得为文件系统根（`/`、盘符根、UNC 根）、不含 `..`；词法规范化后校验，`cleanPreviewDirectory`/`resolveImageDir` 对 realpath 根兜底，回归 `tests/run.php:4537-4618`；管理员信任本地路径，不强制限制在 media 根内）；启用需至少一个 HLS 输出（无 HLS 时后端预检警告 `preview.no_hls`，保存/校验展示警告详情、不阻断保存；不生成预览）；显式内存盘目录 retention ≤30 分钟或 off/0 均合法（仅 >30 分钟越限 422 `preview.retention.too_long_for_tmpfs`）；简单/快速配置不显示，不改已有频道默认值。保留独立 `preview.retention`（不合并 HLS list_size/deleteThreshold 窗口），与 HLS 共用清理周期/过期判断；自动清理只删预览目录顶层 jpg/jpeg/png/webp/bmp/gif（mtime 超期），雪碧图每扩展名留最新，非图片/子目录/软链不动，off/0 关闭，共享判定覆盖显式 `preview.path`、内存盘默认、HLS 输出 `preview/`、旧默认及 `pathMode=follow` 默认目录（含未运行/无任务行频道），共用则跳过。手动 `POST /admin/api/v1/channels/{name}/previews/cleanup`（旧 /api/v1 兼容；仅管理员会话+CSRF；未登录 401、API Key/legacy token 403、管理 ACL；成功返回 `deleted`/`bytes` 等（含 `reason`）；off/0 返回 `deleted=0`、`reason=retention_off` 并提示（不删除）；共享目录 409 `preview.dir_shared`；控制审计记录结果/跳过原因，实际删除写 `storage.preview_sweep` 事件）；简单/高级预览区提供「清理过期预览图」按钮（确认/结果/刷新图库；off 点击提示未清理）。停止/停用（`desired_state=off`）清理该频道预览图（雪碧图每扩展名留最新）并保留目录；删除频道清理图片；仅系统派生的预览目录在清理后为空时移除（显式 preview.path 目录保留）；普通滚动重启/配置重载不触发；共享/失败跳过并记录，不阻断停止/删除主流程；不改 HLS 产物与预览播放器位置。 | T2-27、T4-81 | **验收（QA 复测通过；1.0.5 断言 56/56 PASS）**：高级配置六项可保存回显，简单/快速不显示，无 HLS 启用展示警告详情、不阻断保存且不生成预览；tmpfs 保留期边界（off/0 合法、仅 >30 分钟拒绝）；自动清理按保留期且保留雪碧图最新、非图片/子目录/软链不动、off/0 不清理；手动接口鉴权/CSRF/401/403、返回 deleted/bytes/reason、off/0 提示不删除、共享目录 409（判定覆盖 follow 默认等）、不误删其它频道；控制审计记录结果/跳过原因、实际删除写事件；停止/停用保留目录并清图片（雪碧图留最新）、删除清理图片并仅移除系统派生空目录（显式 preview.path 保留）、滚动重启不清理、共享目录跳过且不阻断主流程；页面按钮/确认/空态（仅无图显示；未开启但有历史图片仍显示图库）/提示/图库刷新；真实 daemon/浏览器/共享目录（含 follow 默认）端到端用例待验证（部署验收已 PASS，见状态行） |

**0.3.0 授权（商用插件范围，2026-12-09 起）**：

- 授权功能属**商用插件**：授权码格式、校验规则、签发工具、密钥保管与门禁验收细节均在私有仓商用文档，公开文档不展开。
- 与本仓相关的事实：0.3.0 起标准版安装包**不含任何密钥文件**；0.3.1 为 0.3.0 的安装修复版；0.2.0 为**无授权版本**，包/sha/tag 冻结不动。
- 0.3.0 包 `live-transcoder-0.3.0-linux-x86_64.tar.gz`（221,540 字节 / 107 条目，sha256 `3f8eee4b…ca106a98`，tag `v0.3.0` → `d764945`）；**安装手册缺站点步骤，不用于真机部署，由 0.3.1 取代**。

**0.3.1 已发布（2026-12-10，tag `v0.3.1` → `8964c7d`，VERSION=0.3.1；真机安装前演练暴露的 4 个安装缺口修复）**：

1. `install-service.sh`：unit 不再依赖 `#!/usr/bin/env php`（root systemd PATH 无 php），改为解析 `--php` > `TVA_PHP` > `$FRAMPP_HOME/bin/php` > `/opt/frampp/bin/php` > PATH 并用绝对路径启动；支持 `--run-as root`。
2. 新增 `install-site.sh`：生成 frampp 站点片段（root → `<prefix>/public`，端口默认 18100），支持 `--check`/`--uninstall`；不自动重载，INSTALL 写明重载命令。
3. `check-env.sh`/`verify.sh`/`upgrade.sh` 自动发现 `/opt/frampp/bin/php`。
4. `verify.sh` 新增 `--strict-health`：`/health` 不可达或非 200 判 FAIL。
5. `INSTALL.md`：新增 FRAMPP 运行时前置、站点安装+重载、`verify --strict-health`、升级用**新包里的** `upgrade.sh`。
- 证据（真跑）：干净前缀完整安装 **18/18**（check-env PASS、token 0600、runtime PASS、unit `ExecStart=/opt/frampp/bin/php …/transcoderd`、站点 200、服务 active、`verify --strict-health` PASS=8/0、`install-service --check`/`install-site --check` 通过、`/health` 200）；升级/回滚 **9/9**（0.3.0→0.3.1 用新包 `upgrade.sh`，配置与状态保留；回滚 0.3.0 同样成立）。
- 包：`live-transcoder-0.3.1-linux-x86_64.tar.gz`（224,629 字节 / 108 条目，sha256 `cf42bb32…120ccce`）；0.3.0 包保持不动但**不用于真机部署**。
- 测试（0.3.1 发布时）**605 项检查全绿（605 passed / 0 failed）**；Phase 1 后 615；拆分后标准版 520 passed / 0 failed（商用插件测试在私有仓）。

**0.4.0 已发布（2026-12-10，tag `v0.4.0` → `a212fdb`，VERSION=0.4.0；标准版/商用双版本首个发布）**：

1. 标准版：`live-transcoder-0.4.0-linux-x86_64-community.tar.gz`（217,253 字节 / 115 条目，sha256 `fdb725dd…0101c8`）；`MANIFEST edition: community`；包内无 `plugins/`、无授权代码、无密钥文件。
2. 商用版由私有仓另行分发；真跑：标准版装完即用、商用版激活后可用、0.3.1→0.4.0 升级/回滚 13/13。
3. 测试：标准版 core 520 passed / 0 failed（商用插件测试在私有仓）。
4. `0.3.1` 包与 tag 冻结；`0.3.0` 仍为「安装手册缺站点步骤、不用于真机部署」。

**0.5.0 已发布（2026-12-10，tag `v0.5.0` → `2785d62`，VERSION=0.5.0；标准版 + 商用插件）**：

1. 标准版：`live-transcoder-0.5.0-linux-x86_64.tar.gz`（223,340 字节 / 118 条目，sha256 `10111f11…36cfa`）；`MANIFEST edition: standard`；包内无 `plugins/`、无授权代码、无密钥文件。
2. 商用插件包由私有仓构建分发（公开文档不记录包名/大小/校验值）；安装后需激活才能使用商用能力。
3. 测试：标准版 core 530 passed / 0 failed（商用插件测试在私有仓）。
4. `0.4.0` 及更早的包、sha、tag 冻结。
**0.5.1 已发布（2026-12-10，tag `v0.5.1` → `0cb5cca`；社区服务器 P0 修复）**：

1. `HttpKernel` 的 knownPath 补 `/` 与 `/channels/<name>`，修复 `/admin` 与频道详情 404。
2. `install-service.sh` 在 enable 后执行 `systemctl start`，安装后 daemon 立即运行。
3. 社区服务器复验：六项全过；升级 PASS=17 WARN=3 FAIL=0；公开树 core **535 passed / 0 failed**。
4. 0.5.0 的包/tag 冻结；本修复只进 0.5.1。

**0.5.2 已发布（2026-12-10，tag `v0.5.2` → `71a4323`；FIX-3/4/5/6 + 升级同步 install/）**：

1. **FIX-3**：`install-site.sh` 可选注入管理面访问控制——`--manage-allow "10.0.0.0/8,192.168.1.0/24"` 或 `--access-rules-file <文件>`（每行一个 IP/CIDR），非白名单来源访问 `/admin*` 返回 403；不传参数时行为与旧版一致（不注入）。
2. **FIX-4**：`verify.sh` 非 root 执行时相关目录检查降级 WARN（不再 FAIL）。
3. **FIX-5**：注释统一改为 `/api/v1/health`。
4. **FIX-6**：favicon 改 data URI，避免 404。
5. **`upgrade.sh` 升级/回滚同步替换 `install/` 脚本**（启动时自拷贝到 /tmp 再执行，避免边读边写）——**已装机器升级后 `install/` 脚本会同步刷新**，回滚同样恢复旧脚本。
6. 包：`live-transcoder-0.5.2-linux-x86_64.tar.gz`（**224,230 字节 / 118 条目**，sha256 `d4397eb7068d9524300588a48beb8c6a0e5ed1f30547f3667b241c3e6159e136`），`MANIFEST edition: standard`；测试标准版 core **538 / 0**（商用插件测试在私有仓）。
7. 0.5.0/0.5.1 包与 tag 冻结。

**0.5.3 已发布（tag `v0.5.3` → `62214da`；取代 0.5.2）**：

1. **FIX-4 收口**：`verify.sh` 非 root 执行时目录检查改 **WARN/SKIP**（不再误判 FAIL）。
2. **站点片段注释**：`install-site.sh` 生成的注释按是否启用访问控制区分，避免注释与实际的 `/admin*` 策略不一致。
3. 包：`live-transcoder-0.5.3-linux-x86_64.tar.gz`（**224,650 字节 / 118 条目**，sha256 `68bab7f6adc95032c5bee1b3475ccb4db4c2baa8a185f9256b041675a6176769`），`MANIFEST edition: standard`；测试标准版 core **538 / 0**（与 0.5.2 同源，未新增用例）。
4. 0.5.2 及更早包/tag 冻结；社区服务器运行在 0.5.3。

**双版本与分发（0.5.x 已发布，2026-12-10）**：

- 版本差异以 **`11-editions.md` 为唯一准据**（许可、矩阵、分发、限制口径），本文只登记任务。
- **Phase 1**：插件骨架 `cbb3385`、双构建 `951f991`、能力目录与置灰 `db35d5f`、未注册管理路径 404 `dda4fd7`、发布包固化 edition `7d86899`。
- **Phase 1.5**（`d28feb9`）：前端 JS 置灰（GPU/编码器/图片水印/ABR/多输入卡片，点击一次性提示）；标准版事件保留 7 天、商用版 30 天，质量样本两版 7 天。
- **构建**：标准版与商用版分开构建；公开仓只出标准版（无 `plugins/`、无授权代码、无密钥）；商用版的构建、打包与分发细节在私有仓，公开文档不记录。
- **真跑**：0.4.0 双版本新装/激活/升级 13/13；0.5.0 标准版 + 商用插件安装/激活/卸载与负例通过。
- **公开仓库**：monorepo（全新历史），已本地导出到 `tva-live-transcoder`，首个提交 `ce0992d`、103 个文件，**尚未推送 GitHub**；公开内容清单见 `11-editions.md` 3.3。
- **未完成**：T6-08 公开仓库待推送 GitHub；0.5.0 及更早的发布遗留见对应小节。

**0.6.0 已发布（2026-12-13，tag `v0.6.0`；VERSION 0.6.0）**：

- 安装简化：`7c3593f`（零参数 `install.sh`）、`4af6d25`（直接启停与 supervisor）、`d092269`（安装/租约修复）、`c529d79`、`42a8ebe`（`--no-site` 安装升级不再被健康检查误判为失败并回滚）。
- 频道 ID B 档：`254017b`（创建可指定、创建即落库、不可变、错误码字段级、UI 显示与复制）。
- 转码日志级别：`3dc8296`（`log_ffmpeg_level` 五档、默认 `warning`、经 `RuntimeContext` 进 argv、非法值 422/读盘回落）。
- 系统页 5.8：`797172e`（工具路径）、`42f82a9`（诊断）、`e77bb5b`（转码能力）、`b2038a1`（GPU 卡）。
- P2 能力：源池 `581a08b`；fMP4/多遍/响度 `b443f0e`；缩略图/雪碧图与源预检 `3df2cde`；按需转码 `7d45184`；另有 `b32076e`/`a52fd8e`/`989fc8f`/`324b3bc`、测试密钥 `e350d2f`/`99b5754`。
- shared 多子系统：`097342a`（install 按子系统推断、默认 18300、`bin/recorderd`）、`a508882`（`upgrade.sh` 按子系统解析状态库与配置）。
- **包**：`live-transcoder-0.6.0-linux-x86_64.tar.gz`——**277,071 字节 / 131 条目**，sha256 `87b0587c2fd72f7a5bf649cb6697491b5b8c269b56222f049f1c09aabac03d3b`；`MANIFEST edition: standard`、`files 109`；包内无 `plugins/`、无 `maintain/`、无 `*.pem`/`*.key`/`*.tpkg`。
- **测试**：core **794 passed / 0 failed**（WSL 实跑，Chief 复跑确认）。
- **发版验收（Chief 实跑）**：全新安装（含站点，端口 18743）rc=0、VERSION 0.6.0、服务 active+enabled、`/health` 200、`/admin` 200、`verify --strict-health` 汇总 **PASS=8 WARN=0 FAIL=0**；0.5.3 → 0.6.0 升级汇总 **PASS=21 WARN=3 FAIL=0**（「升级完成，新版本 0.6.0」）、回滚 **PASS=10 FAIL=0**（回到 0.5.3）；`--no-site` 安装升级汇总 **PASS=17 WARN=4 FAIL=0**（健康步骤 SKIP，不自动回滚）。
- 不发 0.5.4；上述内容一次发为 **0.6.0**。0.5.3 及更早的包/sha/tag 冻结。

- **T6-16 一键安装脚本（已实现，`7c3593f` + `d092269`）**：`shared/install/install.sh` **零参数即可标准安装**（`sudo ./install/install.sh`；subsystem 从包目录推断，prefix/端口/PHP 自动），串起 `check-env → init-dirs → 运行时 → install-service → install-site → 健康检查`；支持 `--prefix/--port/--php/--runtime-package/--skip-runtime/--no-site/--check/--dry-run`；非 root 无参打印 sudo 命令；`--check` 非 root 只读、`--dry-run` 无副作用；INSTALL.md 已改「一条命令 + 手动备选」。
- **T6-17 可选托管与直接启停（已实现，`4af6d25` + `d092269`）**：`bin/start.sh`/`stop.sh`/`status.sh`（pid 文件、不依赖 systemd、不要求 root，要求前缀与 `var/` 可写）；`install-service.sh --supervisor systemd|systemd-user|none`（默认 systemd），独立 `uninstall-service.sh`；`install.sh --supervisor auto|systemd|systemd-user|none` 与 `--run-as <用户>`（**0.6.2 起：`install.sh --supervisor` 默认 `none`**，`0dcda6e`，见 0.6.2 项 1）。
- **真跑发现并修复（`d092269`）**：① unit `[Install]` 缺 `WantedBy=` 导致 `enable` 静默失败 → 补后 `is-enabled=enabled`（**unit 开机自启可用**）；② 装完立即 strict-health 早于守护进程写租约 → 改为最多等 60s 健康 200；③ `--no-site`/`supervisor=none` 仍 strict-health 假 FAIL → 改非 strict；④ `--run-as` 只透传、`config/` 0700 root 导致非 root 起不来 → 安装时校验用户并 `chown` 代码/数据目录；⑤ 停止后立即重启被残留租约挡住 → `StateStore` 允许「同主机且原 pid 已退出」立即接管（Linux `/proc` 判断，fencing token 递增，**停机后立即可重启**）。
- **WSL 验收**（干净前缀，端口 18710；18100 与宿主测试站冲突属环境问题）：零参数安装 rc=0、`PASS=8 FAIL=0`、service active/enabled、`/health` 200；`--no-site` rc=0；`--supervisor none --run-as tvata` 非 root 起停/健康/stop 均通；停后立即重启成功；`uninstall-service` 移除 unit 保留数据。
- **未覆盖**：`systemd-user` 缺 user systemd/linger 真机环境（代码分支在，待补验）；测试装出的 systemd 服务收 TERM 偶发 SEGV（frankenphp php-cli 信号处理，已有日志，未在本轮改，重启可靠性由租约接管兜底）。
- **代码落点**：公开仓 `shared/install/` 与 `live-transcoder/bin/`；0.5.3 包/sha/tag 冻结，0.6.0 已发布（tag `v0.6.0`）。

**0.6.0 频道 ID B 档（2026-12-12，公开仓 `254017b`）**：

- `src/Kernel/ChannelIdResolver.php`：占用集合 = 状态库全部 `channel_id` + 仅 tvlist 存在、尚未落库的频道按名派生（按名排序），避免"tvlist 有、库里还没有"的两处不一致。
- `config.save` 支持 `channel_id`：创建可显式指定或按名派生，**创建成功立即 `upsertChannel` 落库**；已有非空 ID 用 `COALESCE(NULLIF(...))` 永不被覆盖；编辑带不同 ID → 422 `channel_id.immutable`。
- 错误码 `channel_id.invalid`/`channel_id.reserved`/`channel_id.taken` 均 422 字段级、不静默回退；`#id` 在 tvlist 仅是人工备注，解析器不回读，权威为状态库；digest 在注入 ID 后计算，保证响应与落盘一致。
- UI：列表 `#<id> · 类型`、详情「频道 ID」「发布地址 /live/<id>/」各带复制、新建向导可填 ID +「重新生成」（`GET /api/v1/channels/id/suggest`），编辑只读。
- **C 档未实现**：改名（`channel.rename`）、旧 ID 保留历史，留到 0.6.0 之后。

**0.6.0 转码日志级别（2026-12-12，公开仓 `3dc8296`，T4-76）**：

- 运行设置 `log_ffmpeg_level`：`error/warning/info/verbose/debug`，默认 `warning`（与改动前一致）；经 `RuntimeContext::logFfmpegLevel` 传给转码 argv，替换硬编码 `-loglevel warning`；预览图进程固定 `error`。
- `config.save` 枚举键非法值 422 `settings.invalid`；写盘前读 `runtime.json` 合并，避免只改日志级别把数值设置冲回默认；`App::mergeRuntimeOverrides()` 数值键白名单 + 枚举校验，读盘非法值静默回落不抛异常。
- 页面标签「转码日志级别」（避 T4-50 技术栈回归），配置键/API 字段仍 `log_ffmpeg_level`。
- 实测（WSL 真 daemon + 真实出流 10s）：`warning` 实例日志 111 字节（无 `Input #0`/`frame=`）；`info` 4,214 字节（含流参数与每秒统计），用于判断节目源状态。

**系统页 5.8 收尾（2026-12-11，公开仓）**：

- **已实现**：`797172e` 工具路径与检测（ffmpeg/ffprobe/tcpdump/tshark/ip，`TVA_*` 优先、`config/tools.json`、控制面白名单、`doctor` tool.*）；`42f82a9` 诊断补全（doctor 结果、孤儿进程、诊断包下载、日志脱敏）；`e77bb5b` 转码能力补全（解复用器计数 + 重新检测，实测 demuxers=363）；`b2038a1` GPU 检测卡片（厂商/设备/编码器/三态）。
- **真跑（WSL 真实服务 + curl）**：`/admin/system` 工具卡五项、保存落盘、非法键 422、诊断 zip（summary.json/doctor.txt/脱敏日志）、`capabilities/refresh` 重写缓存、`tvatask doctor` 输出 `tool.ffmpeg: /usr/bin/ffmpeg [ok]`；日志 `rtsp://user:pass@`→`rtsp://***:***@`、`token=…`→`token=***`。
- **剩余（不塞进 UI 批次）**：运行设置里的**路径/端口**（T4-75，需同步站点片段与 unit）、采样间隔/并发/日志保留。各自独立立项。**Token 轮换已实现（系统页「轮换令牌」，兼容令牌；环境变量来源不可后台轮换）**；转码日志级别已由 T4-76（`3dc8296`）实现。







## M5 监控与告警

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T5-00 | `shared/monitor/` 共享组件：采集器、规则引擎、API 处理器，供子系统引用 | T0-01 | 直播转码仅做配置与接线，不重复实现 |
| T5-01 | 指标采集：host CPU/load/内存/磁盘/inode、网络 rx/tx/错误/丢包、GPU（可选）、任务进程组 CPU/内存/IO | T5-00 | 采样开销 < 1%；GPU/网卡缺失不报错 |
| T5-02 | 采样存储与保留：`metrics_samples`、清理任务 | T1-01 | 72 小时保留；清理幂等 |
| T5-03 | 告警规则引擎：阈值/持续时间/状态迁移/去重；默认规则集（含网络） | T5-01 | 告警可触发/恢复；重启不重复 |
| T5-04 | 监控 API：`/health`、`/metrics`、`/alerts`、`/alert/check` | T4-01 | 状态码与 JSON 符合约定 |
| T5-05 | spug 接入联调：HTTP 监控 + Token + 周期 | T5-04 | 正常 200、异常 503 |
| T5-06 | 监控自检：采集失败、DB 写失败、磁盘满、GPU/网卡缺失 | T5-03 | 自监控告警生效；`/health` 降级 |

## M6 P2 增强与双版本工程（0.6.0：T6-01~04 已交付，**T6-01 LL-HLS 未实现**；T6-03 multi-pass 收敛已随 0.6.1 发布修复；T6-05/06/07/09/10/11/12/13/16/17 已实现；T6-08 公开仓库已本地导出、待推送；T6-14/15 后续）

> **2026-12-29（1.0.1）**：核心能力在社区版全部开放，`CapabilityCatalog`/`CapabilityProviderInterface` 与置灰机制已移除；下表 T6-05/T6-10 中关于能力目录/置灰的描述为 0.4.0–1.0.0 历史，当前口径见 11-editions §5。

> 0.6.0 状态（2026-12-13）：**已发布（tag `v0.6.0`，包 `live-transcoder-0.6.0-linux-x86_64.tar.gz`，277,071 字节 / 131 条目）**。**LL-HLS 与 multi-pass 稳定验收不在本次交付范围**。测试标准版 core **794 passed / 0 failed**（Chief WSL 实跑并复跑）。限制必须如实写在对应任务行，**不得对外宣传 LL-HLS 可用或 multi-pass 稳定**。

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T6-01 | **fMP4/LL-HLS 输出**：fMP4 输出开关化（`hls.segmentType=fmp4`，默认仍 `mpegts`）；LL-HLS 设计位保留 | T2-25 | **部分实现**：fMP4 **已实现（已验证）**（`b443f0e`）——真实出流 + `ffprobe` 解析通过，默认 HLS 行为不变，`e350d2f`/`99b5754` 补测试密钥；**LL-HLS 未实现**——本机 ffmpeg 8.0.1 无 `-hls_part` 等低延迟参数，只有「明确报不支持」路径，不静默降级、不假装支持。本行不得写作「已实现」 |
| T6-02 | **按需转码、按客户端能力选档**（`7d45184`；0.6.1 冷启动修复 `1189f4c`）：有请求/订阅才启动编码，空闲超时停止；按客户端能力选档 | T2-17 | **按需转码已实现（已验证）**：无请求不占编码，空闲超时停止；空闲停止会清理输出根下 playlist/切片（不递归，保留 `preview/` 与雪碧图），手动停止不清空；空闲期请求 → 404，经访问日志唤醒，2–4 秒后重试 → 200 且 `EXT-X-MEDIA-SEQUENCE` 全新。**已知限制**：① 首次请求是 404，播放器需重试；② 依赖访问日志可读；③ 旧站点片段需重装才有 `log` 指令；④ `503 + Retry-After` 需站点片段参与，未做。**按客户端能力选档未实现** |
| T6-03 | **multi-pass 与响度归一化**（`b443f0e`；multi-pass 收敛修复 `1189f4c`）：`audio.loudness=off/ebu/dialnorm`（loudnorm 滤镜）；multi-pass 两遍编码 | T2-04 | **响度归一化已实现（已验证）**：实测生效。**multi-pass 已定位根因并修复（0.6.1 已发布）**：pass1 的 `-an` 使两遍输出流集合不同，音频早于视频时 `-r` CFR 只在 pass2 补帧、帧数差 1–2 导致 mbtree 统计不足（退出码 187）；修复为 pass1 不再 `-an`，两遍流一致。同一素材**连续 20 次全过、无 187**。**限制**：默认关闭、**仅文件型单输出**，直播/多输出 422 拒绝；0.6.0 发布包仍为旧行为 |
| T6-04 | **缩略图/雪碧图与源预检 ffprobe**（`3df2cde`；周期刷新 `1189f4c`）：缩略图 BATCH；雪碧图独立 BATCH 并声明产物；启动前 ffprobe 预检 | T2-07 | **已实现（已验证）**：源预检参数不匹配直接失败，失败不阻塞主任务；缩略图/雪碧图产物可生成。**雪碧图周期刷新（0.6.1 已发布）**：`sprite.refresh`（`off` 默认 / `60s` / `5m`），同频道最多一个批处理、失败走原退避且不判 DEGRADED；`off` 与 0.6.0 行为一致。**限制**：间隔无下限保护（过小会连续占 CPU）；管理台暂无入口；损坏帧跳过并记录 |
| T6-05 | **插件框架扩展点**：HTTP 路由/中间件注册、控制面 action 注册、health 扩展、页面注册、编码器提供者、输出策略、输入策略、发布策略、遥测提供者、生命周期钩子；插件契约带版本号与最低 core 版本；商用能力（GPU/ABR/多水印/hooks/加密流/授权）由私有仓商用插件提供；核心 `CapabilityCatalog` 能力目录驱动标准版置灰渲染 | T1-08、T2-01 | **已实现（Phase 1）**：`cbb3385` 插件骨架、`db35d5f` 能力目录与置灰、`dda4fd7` 未注册管理路径 404；当时 615 项检查全绿。能力目录驱动置灰项（「商用版」标签、悬停一行说明、点击提示一次、不遮页面、同会话不重复）；公开核心产物经 `grep -R` 与构建检查确认无商用代码、无密钥注入。**0.4.0 发布验收**：标准版无授权门禁、装完即用 |
| T6-06 | **双版本构建（插件模式）**：标准版剔除插件与全部授权代码；商用版合入商用插件；两版同 VERSION，`MANIFEST` 带 `edition` | T6-05、T4-73 | 已完成（真跑）：标准版无 `plugins/`、无授权代码、`MANIFEST edition: standard`，装完即用；商用版需激活后使用商用能力。**商用版构建与包细节在私有仓，不在公开文档** |
| T6-07 | **标准版 7 天数据保留**（**已实现**，`d28feb9`）：标准版事件 7 天、商用版 30 天；质量样本两版 7 天；健康样本 3 天（原设计）；**不含频道数限制** | T6-06、T4-60 | 已完成（代码核对 + 单测断言） |
| T6-08 | **许可与分发文档**（**0.6.0 更新为 Apache 2.0**）：`LICENSE`（Apache License 2.0 官方全文 + SPDX `Apache-2.0` + 版权方北京雅视互动科技有限公司）；`NOTICE`（归属与第三方组件许可声明）；`ABOUT.md`（项目背景，沿用原 TVATA 流媒体服务器架构）；`CLA.md`（DCO sign-off + 明确再许可授权，允许社区/商用双许可分发，不要求纸质签署）；公开版 `README.md`（英文在前、中文在后：定位、架构沿用说明、单码率 CPU 能力、安装、商用插件、许可与商标、文档入口）；公开/私有仓库内容清单与边界 | 无 | 真实环境：否（文档审查）。**验收**：① `LICENSE` 为 Apache 2.0 官方全文、SPDX 标识正确、版权方已填实，`NOTICE` 与 `LICENSE` 一并分发；② `CLA.md` 写明 DCO `Signed-off-by` 与再许可授权；③ 公开 README 段落齐全（不写版本/测试状态）；④ 公开仓库清单明确（进入：公开 README、`ABOUT.md`、`NOTICE`、`LICENSE`、`CLA.md`、09-operations、`live-transcoder` 核心与 core 测试、`shared/install`；留在私有：01/02/03/04/10/11、AGENTS、商用插件（私有仓）、`本地验证目录（不随仓）`）；⑤ **0.5.3 及更早的已发布包仍按 PolyForm Noncommercial 1.0.0 分发，不在文档中改写**；⑥ 许可与归属声明只以仓库 `LICENSE`/`NOTICE` 为准。**状态**：公开仓库**已本地导出**（`tva-live-transcoder`，首个提交 `ce0992d`，103 文件；公开树 core **530 passed / 0 failed**，可从公开树构建标准包）；**待推送 GitHub** |
| T6-09 | **插件安装/升级与 core 版本校验（已实现，`1c7a52c`，0.5.0）**：`.tpkg` 上传安装/升级、声明最低 core 版本，`apiVersion`/`coreVersion` 不匹配拒绝安装；原子安装到 `plugins/<name>` 并保留上一版；**插件列表可展示多个、安装互不覆盖**；卸载插件保留 `license.lic` 与插件配置，重启回到标准版行为 | T6-05、T6-06、T6-12 | **已完成（0.5.0 真跑）**：标准版新装无插件目录；上传商用插件 → 重启后 `/admin/license` 200、激活后 VALID；卸载后重启回标准版；负例安装失败不影响现有插件 |
| T6-10 | **Phase 1.5 前端置灰细化**：GPU/ABR/多输入/水印等前端 JS 层的置灰与点击提示（能力目录元数据已就位，JS 渲染未做） | T6-05、T6-06 | **已实现（Phase 1.5，`d28feb9`）**：`app.js` 读 `data-caps`，GPU 厂商/编码器 `disabled +（商用版）`、图片水印按钮禁用、编辑页追加 ABR/多输入禁用卡片；点击按能力键 `sessionStorage` 去重只提示一次（2.6s 轻提示、不遮页面），`title` 一行说明；置灰项无真实路由。代码核对通过，浏览器逐项走查未做（实现方回报） |
| T6-11 | **商用插件测试套件独立**（**已实现**，`81a11df`）：商用断言拆到私有仓插件测试；标准版 `tests/run.php` 在无插件时独立全绿 | T6-05 | 已完成：标准版测试可独立运行，不依赖商用插件 |
| T6-12 | **插件包签名与验签**（**已实现**，`1c7a52c`，0.5.0）：插件包格式 `manifest.json + manifest.sig + plugin.php + src/`；RSA-2048/SHA-256，核心内置公钥；校验 `apiVersion`/`coreVersion`/文件 sha256；负例（签名不符、缺 sig、manifest 与文件哈希不符、coreVersion 过低、非 tar）全部拒绝且不落盘 | T6-05 | 已完成（0.5.0 真跑）：正例验签通过；篡改内容 → `hash_mismatch 插件包内容校验失败`。签名私钥只在私有仓离线保管 |
| T6-13 | **插件管理页（历史；1.0.2 已从社区 UI 移除）**（**已实现**，`998e8e5`，0.5.0）：后台「插件」页上传/列表/卸载/重启提示；列表显示插件名、版本、所需 core 版本、签名校验状态；卸载提示保留授权与配置；重启后回到标准版行为 | T6-12、T6-09 | 已完成（0.5.0 真跑）：上传、列表、卸载与重启提示均可用。**1.0.2：移除侧栏「插件」菜单与 `/admin/plugins` 页面及 `/plugins/install`、`/plugins/remove` 路由（`/admin/plugins` 404）；插件扩展机制与 CLI/安装器保留** |
| T6-14 | **多插件冲突规则与依赖声明（后续，不阻塞 0.5.0）**：路由/控制动作/能力键注册冲突拒绝；插件依赖声明与安装顺序校验；缺依赖/冲突时拒绝安装并给明确错误 | T6-09 | 真实环境：否（单测）。两插件注册同键 → 拒绝；依赖缺失 → 拒绝；错误可定位到插件名 |
| T6-15 | **共享授权基础插件（后续）**：多个商用插件复用同一授权基础能力（插件间依赖声明） | T6-14、T6-12 | 未实现 |
| T6-16 | **一键安装脚本（已实现，`7c3593f` + `d092269`)**：`shared/install/install.sh`，**零参数即可标准安装**（`sudo ./install/install.sh`；subsystem 从包目录推断，prefix/端口/PHP 自动）；支持 `--prefix/--port/--php/--runtime-package/--skip-runtime/--no-site/--check/--dry-run`；完整安装需 root、非 root 打印 sudo 命令；`--check` 非 root 只读、`--dry-run` 无副作用；INSTALL.md 改「一条命令 + 手动备选」 | T4-08、T4-09、T4-73 | **已完成（WSL 干净前缀真跑）**：零参数 `rc=0`、`PASS=8 FAIL=0`、service active/enabled、`/health` 200；`--no-site` 不再假 FAIL；`--supervisor none --run-as tvata` 安装 rc=0 且非 root 启停正常；零参数 dry-run 正确推断 subsystem/prefix/port/php/supervisor；`--check` 非 root 通过；幂等；公开树 core **539/0** |
| T6-17 | **可选托管与直接启停（已实现，`4af6d25` + `d092269`)**：`bin/start.sh`/`stop.sh`/`status.sh`（pid 文件、不依赖 systemd、非 root 可运行，要求前缀与 `var/` 可写）；`install-service.sh --supervisor systemd\|systemd-user\|none`（默认 systemd）；独立 `uninstall-service.sh`（移除 unit 不删数据）；`install.sh --supervisor auto\|systemd\|systemd-user\|none` 与 `--run-as <用户>`（**0.6.2 起：默认 `none`**，`0dcda6e`，见 0.6.2 项 1） | T6-16、T4-08 | **已完成（真跑）**：`none`/直接启停在无 systemd 前缀 `start.sh` 起 `transcoderd`、`/health` 200、`stop.sh` 干净退出（非 root tvata 一次）；**unit 开机自启**（补 `WantedBy=` 后 `is-enabled=enabled`）；**停机后立即可重启**（同主机原 pid 已退出时租约立即接管，fencing token 递增）；`uninstall-service.sh` 移除 unit 保留数据。**未覆盖**：`systemd-user` 缺 user systemd/linger 真机；服务收 TERM 偶发 SEGV（frankenphp，未修，重启可靠性由租约接管兜底） |

## 0.6.1 修复（已发布）

> 基线：**0.6.0 已发布（2026-12-13，tag `v0.6.0`，包 `277,071 字节/131 条目`，core 794）**。0.6.1 只**清 0.6.0 登记的已知限制并修发版验证中发现的两个问题**，不新增对外能力；已提交 `1189f4c`（三项限制）与 `9af1a53`（隔离人工恢复、发布未发布语义）并真机验证，core **832**。**0.6.1 已发布（2026-12-13，tag `v0.6.1`）；包元数据以 `CHANGELOG.md` 为准**（本节只记任务与验收，不重复版本状态）。

| ID | 任务 | 依赖 | 验收 |
|---|---|---|---|
| T6-18 | **multi-pass 收敛修复（已实现，0.6.1 已发布）**：根因 = pass1 的 `-an` 使两遍输出流集合不同；音频起点早于视频时 `-r`（CFR）在 pass2 补帧、pass1 不补，帧数差 1–2 帧导致 x264 mbtree 统计不足（`Incomplete MB-tree stats file` / `2pass curve failed to converge`，退出码 187）。修复 = **pass1 不再 `-an`**，两遍输出流一致（代价：pass1 多一次音频编码）。**仍默认关闭；仅文件型单输出**，直播/多输出拒绝（422 + 明确原因，不静默降级） | T6-03 | 真实环境：是（真实出流 + 文件型两遍编码）。同一素材**连续 20 次** 2pass 全部成功：退出码 0、无 187、末帧收敛、产物 `ffprobe` 可解析且参数与单遍一致；默认配置下直播任务不使用 multi-pass；直播任务显式请求 multi-pass → 422 且提示「仅支持文件型单输出」；多输出任务同拒绝 |
| T6-19 | **雪碧图周期刷新（已实现，0.6.1 已发布）**：新增 `sprite.refresh`（`off` 默认 / `60s` / `5m`），运行期按周期重生成雪碧图；**同频道最多一个 sprite 批处理**（重叠触发不堆积，串行执行）；失败走原退避、**不判 DEGRADED**、不影响主任务；`off` 时行为与 0.6.0 **完全一致** | T6-04 | 真实环境：是（真实出流）。`off`：只生成一次、无周期任务；`60s`/`5m`：周期内更新、旧批次不残留；**实测（10s 间隔）**：`generated_at` 每 10–11 秒更新一次，每次刷新产生 `task.batch.refresh` 事件；重叠触发只跑一个、其余串行；制造失败 → 事件留痕、主任务仍 `RUNNING`、频道不进入 DEGRADED；重启后周期任务恢复、配置回读一致 |
| T6-20 | **按需转码冷启动（已实现，0.6.1 已发布）**：空闲停止时清理该频道 HLS/DASH 输出目录**根下**的 playlist 与切片（**不递归**；`preview/` 与雪碧图产物保留）；**普通停止（操作员手动停止）不清空**；空闲期请求播放地址 → **404**（不再返回过期列表），该请求经**站点访问日志**唤醒频道，约 **2–4 秒**后重试 → **200** 且 `EXT-X-MEDIA-SEQUENCE` 全新；正在播放的客户端每 1–2 秒拉列表算活动，不会被空闲停止 | T6-02 | 真实环境：是（真实 daemon + 按需频道 + curl/播放器）。空闲停止后直接 GET 播放地址 → 404；2–4 秒内重试 → 200 且 playlist 无过期切片、`EXT-X-MEDIA-SEQUENCE` 已推进；手动停止后产物仍在（不清空）；`preview/` 与雪碧图产物在空闲清理后仍存在；播放中客户端（1–2s 轮询）连续多分钟不被空闲停止；连续多次「空闲 → 唤醒」稳定复现。**已知限制**：首个请求是 404，播放器需重试；返回 `503 + Retry-After` 需站点片段（`shared/install`）参与，本轮未做 |
| T6-21 | **安装包携带许可与归属文件**（**已实现（已验证），0.6.1 已发布**，`0bce15a`）：标准版包内包含 `LICENSE`（Apache 2.0）与 `NOTICE`，安装后前缀内可查 | T6-08、T4-73 | 真实环境：是（干净前缀解包 + 安装）。包内实际文件含 `LICENSE` 与 `NOTICE`；解包后可读；安装后 `<prefix>/LICENSE`、`<prefix>/NOTICE` 存在且与仓库版本 sha256 一致。**0.6.0 已发布包按负责人决定不重做，本项随 0.6.1 发版** |
| T6-22 | **隔离任务的人工恢复（已实现，0.6.1 已发布）**：`QUARANTINED` 且 `next_attempt_at` 为空的记录会永久卡住（熔断门取 `PHP_INT_MAX`）。① 新增控制动作 `task.retry` + CLI `bin/tvatask retry <频道> [角色]` + API `POST /api/v1/channels/<name>/actions/retry` + 管理台「重试」按钮：清 `attempts`/`next_attempt_at`/`next_restart_at`/`stall_since` 与 pid 标记，写 `task.retry` 事件并立即 reconcile；**任务在跑时返回 `running`、不误杀**。② 迁移为历史 `QUARANTINED` 且 `next_attempt_at` 为空的行补「迁移时间 + 900s」窗口，写 `task.quarantine.backfill` 事件，**幂等**。③ **`restart` 不清隔离**（避免绕过熔断），返回 `quarantined=true` + `retry_hint` | T3-03、T1-09~T1-12 | 真实环境：是（真实 daemon）。构造 `QUARANTINED`/`attempts=5`/`next_attempt_at=NULL` → `tvatask retry` 后约 **1.2 秒** 进入 `RUNNING`，事件序列 `task.retry` → `task.started`；API 与 UI 按钮各跑一次，结果一致；任务运行中调用 retry 返回 `running` 且进程未被杀；`restart` 对隔离任务返回 `quarantined=true`+`retry_hint`，仍不拉起；迁移后历史空窗口行不再永久卡死，重复执行迁移不重复写 `task.quarantine.backfill` |
| T6-23 | **发布入口的「未发布」语义（已实现，0.6.1 已发布）**：`/live/<id>/` 的 404 属**未发布**的预期行为，不是 `install-site` 缺块——发布映射由管理员在「服务访问」发布后**动态插入**站点片段。推导出的入口标「未发布」（`published=false`、`status=unpublished`），**不计入异常**（`errors=0`），行内显示「发布后生效」并提供一键发布按钮；服务访问页顶部提示；频道详情发布地址旁提示「需在服务访问发布后生效」；`INSTALL.md` 新增发布说明节（**默认不自动发布**（历史；2026-12-25 起新建频道默认自动发布）、两种发布方式、`curl` 期望 200、404 排查口径） | T4-45 | 真实环境：是（真实站点片段 + curl）。原始片段 `publish-map` 区块=0、`handle_path /live` 路由=0，`/live/<id>/` 404；发布后 **3 秒** 返回 200；删除发布入口 **4 秒** 后 404；重新发布 **3 秒** 后 200；发布前页面该入口显示「未发布 / 发布后生效」且 `errors=0`、不产生告警；一键发布后状态转已发布并可正常 `curl` 200；`curl` 404 时的排查口径指向「未发布/未发布映射」而非安装缺块。**默认不自动发布是取舍**（历史口径；2026-12-25 起新建频道默认自动发布）（对外暴露应是显式动作），文档写明「未发布时 `/live` 404 是预期，不是故障」 |

## 0.6.2 变更（已发布）

> 基线：**0.6.1 已发布（2026-12-13，tag `v0.6.1`）**。本批 6 项改动**已随 0.6.2 发布（2026-12-17，tag `v0.6.2`，包 `307,581 字节/134 条目`，core 944、root 947）**；**版本状态、包名/sha/tag 与测试数以 `CHANGELOG.md` 与发布说明为准**（本节只记任务与验收）；全部状态为「已实现，0.6.2 已发布」。

| 项 | 内容 | 提交 | 验收 |
|---|---|---|---|
| 1 安装默认不装 systemd | `install.sh --supervisor` 默认 `none`：不写 unit、不启服务，结束提示 `bin/start.sh\|stop.sh\|status.sh`；显式 `systemd\|systemd-user\|auto` 才装；`none` 模式冒烟非 strict（health WARN）；记录 PHP 路径到 `var/state/php-path`，`start.sh` 优先使用并先检查 `var/run`；存在 unit 时 `stop.sh`/`status.sh` 给提示；`upgrade.sh` 无 unit 时用 `start.sh`/`stop.sh`；INSTALL 模板 install → `start.sh`，systemd 作可选最后一步 | `0dcda6e` | 真实环境：是（干净前缀）。零参数安装后无 unit、服务未启动、提示 `start.sh`；`--supervisor systemd\|systemd-user` 才生成 unit；`none` 模式冒烟 health 为 WARN 不判失败；`start.sh`/`stop.sh`/`status.sh` 正常起停；`upgrade.sh` 在无 unit 前缀下成功升级与回滚 |
| 2 HLS 过期切片自动删除与默认输出路径 | HLS 参数统一加 `delete_segments` 与 `-hls_delete_threshold`；新增 `outputs[].deleteThreshold`（1–100，默认 3；0 拒）；保留窗口 ≈ `list + threshold`；新建向导默认输出改 `<paths.media>/hls/<频道名>`（`<prefix>/var/media/...`），不再写死 `/data/streaming`，后台可改 `target` | `fe53b04` | 真实环境：是（真实出流）。连续运行时切片数稳定在 `list + threshold`、旧切片被删；断流重启多留约 `threshold` 个（由周期兜底清理）；新建频道默认 target 落在 `var/media/hls/<name>` 下且可改；`deleteThreshold=0` 被 422 拒绝 |
| 3 过期切片周期兜底清理 | 运行设置 `segment_sweep_seconds`（默认 300s，0/off 关闭）；daemon 周期 `cleanup.segments`，**启动先跑一次**；保留窗口 = `max(60, (list_size + delete_threshold) × segment_duration)` 秒 | `a2cbeef` | 真实环境：是。只扫 `hls`/`dash` 输出；被 playlist/manifest 引用的**永不删**；未引用且 mtime 超窗才删；`init.mp4` 永不删；已停止频道的过期清单一并清；运行中不删清单；事件 `storage.sweep`；`segment_sweep_seconds=0` 时无周期任务 |
| 4 preview / 雪碧图保留期清理 | `preview.retention`（默认 6h，off/0 关闭）生效；并入 `cleanup.segments`（各自异常隔离）；`todo.preview_retention` 已移除 | `b08145b` | 真实环境：是。只删过期图片（按 mtime），非图片/子目录/软链不动；雪碧图**每个扩展名永远保留最新一份**；`segment_sweep_seconds=0` 只关切片兜底、预览仍按 300s 清理；事件 `storage.preview_sweep` |
| 5 启动快速起播 `hls.initTime` | 频道级键，默认 `1s`，off/0 关闭，0–60 秒；仅 `0 < initTime < segment` 生效；生效时 `-hls_init_time` + `-force_key_frames` 分段表达式（前 `list` 个按 init、之后按 segment）；显式 `video.gop` 保留、`copy` 只加 `init_time`；**ffmpeg 8.0.1 的 `append_list` 不支持 `hls_init_time`，所以生效时去掉 `append_list`**（重启后 playlist 以 epoch 序号重写），`hls.initTime off` 恢复原行为 | `5879e57` | 真实环境：是（真实出流）。segment=6/list=3：关闭时集齐 3 条切片 **18.65 秒**，开启后 **3.91 秒**；`off` 时 `append_list` 与 `MEDIA-SEQUENCE` 行为与旧版一致；`initTime ≥ segment` 时不生效（无 `-hls_init_time`） |
| 6 tmpfs 存储配额与保护（T4-46） | `storage.type=disk\|tmpfs`；tmpfs 必须 `storage.maxBytes>0`（否则 422）；新增 `storage.root`（默认派生 `<media>/<channelId>`）与 `storage.maxAge`（off 默认 0）；5s 热检查：≥80% `storage.warn`、≥90% 跨频道清理未引用旧切片到 88%（`storage.high`/`storage.cleaned`）、≥95% 按 priority 升序暂停低优先级频道（`PAUSED`、`storage.pause`/`storage.emergency`）并在回落后 `storage.resume`；准入 `capacity = floor(挂载总量×90% / 本频道 maxBytes)`；系统页内存盘卡片、向导 storage 字段；`tasks` 增 `storage_max_age`/`priority`，`channels` 增 `storage_paused`/`storage_paused_at` | `9396244` | 真实环境：是（root 下真实 tmpfs 用例，core 947）。不删 playlist 引用/最新切片、5s 内写入、`init.mp4`、雪碧图；创建超限 → 422，启动 → `PAUSED` + `storage.admission_denied`；暂停后回落实测自动 `storage.resume`。**限制**：不检查 inode；依赖 Linux `/proc/mounts`；95% 暂停按 `maxBytes` 估算；保护只识别任务行 |

## 0.6.3 修复（已发布）

> 修复 0.6.2 安装包内管理台按钮全部失效。**0.6.3 已发布（2026-12-17，tag `v0.6.3`，包 `307,669 字节/134 条目`，core 947）**；版本与验收元数据以 `CHANGELOG.md` 为准；0.6.2 已被 0.6.3 取代。

| ID | 任务 | 提交 | 验收 |
|---|---|---|---|
| UI 热修 | **`app.js` 语法错误导致管理台按钮全部失效（0.6.2 包）**：`publish-publish` 的 click 监听在非 `async` 箭头函数里使用 `await`，浏览器解析整份脚本抛 SyntaxError，所有由 `app.js` 处理的按钮（启停/发布等）无反应；改为 `async` 并加窄断言（该监听必须 async） | `7593bf0` | 真实环境：是（发版验收，Chief 实跑）。0.6.2 包内 `app.js`：`node --check` 失败；0.6.3 包内通过；新装（默认不装 systemd）→ `start.sh` → `/health` 200；0.6.2→0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`；测试 core **947**（WSL 默认用户，root 未单独跑）。**遗留**：窄断言只防这一模式，JS 语法检查（有 node 时 `node --check`）拟加入发版验收与 B 批测试 |

## 运行输出：完整命令 / 完整输出 / 输出记录设置（T4-77/T4-78/T4-79 已实现并经真实站点验收；T4-79 已验证（真实站点，W109，`b47f17d`）；2026-12-18 调整）

> 用户需求（2026-12-18 调整）：0.6.3 找不到 ffmpeg 全部日志的输出文件与正式命令行；日志可能被抑制/只按低级别输出，而分析流异常**大部分时候需要完整日志**。要求能**设置并保存全部 ffmpeg 输出**，包括**指定最大程度的输出级别**，并可获得**实际完整命令和日志**用于分析。入口放**高级模式**（实际很常用，不再按低频折叠处理）：高级模式新增「运行输出」tab，简单模式经「高级信息」进入。设计/界面/行为见 01 §3.7、03 §5.4.1、04 §3.9；任务 T4-77~T4-79。**当前状态**：T4-77 后端 `e1b1411`、T4-78 UI `b4aa621` 已发布（0.7.0）；W105 真实页面冒烟通过；**W109（2026-12-20，干净 worktree `b47f17d` + 独立真实站点 18791/18792 + 真实 daemon/ffmpeg + Windows 无头 Edge 159 真实点击）确认 T4-79 已验证（真实站点，W109）：全量验收、浏览器点击走查与 D1 凭据脱敏修复全部通过，无新缺陷**；`b47f17d` 测试 WSL 1197 / root 1201。**D1 修复（`b47f17d`）**：带凭据输入源 URL 的只读展示统一脱敏（频道列表文本/title/data-search、总览紧凑行、详情头部、输入源 tab、服务访问页与内嵌 `publish-init` JSON、事件/计划错误/告警、转码与配置诊断 argv、源池 URL、兼容模式列表）；可编辑表单与后端 API 语义不变、仍回显/返回原始值（编辑能力所需，属有意设计）；磁盘原始实例日志按设计保留原文。**技术诊断例外**：仅「运行输出」视图可显示实际 ffmpeg 命令、参数、原始日志与服务器日志文件位置；其他页面保持中性词。

| 项 | 对应入口 / 内容 | 任务 |
|---|---|---|
| 完整命令 | 高级模式「运行输出」页选中运行的完整实际命令（含最终级别与全部参数，凭据隐藏、可复制）；「运行实例」每行「指令」与同目录 `.cmd` 为快捷入口；历史未记录给说明并链接「当前计划指令」 | T4-77 数据/接口、T4-78 UI |
| 完整输出 | 「运行输出」页查看/下载从第一行到最后一行的全部输出（不截断、分块、跳首尾、运行中刷新、显示服务器日志文件位置与是否完整记录）；「日志」tab 可打开同一视图；空/已清理/未开启完整记录给说明 | T4-77 数据/接口、T4-78 UI |
| 输出记录设置 | 全局：日志级别（error/warning/info/verbose/debug/`trace` 最高，默认由 warning 调为 info）、保存完整输出（默认开）；频道高级配置覆盖：`log.ffmpegLevel`/`log.fullOutput`（继承/具体值）；「最大程度记录」= 开 + `trace`，保存后滚动重启生效，提示磁盘占用 | T4-77 数据/接口、T4-78 UI |
| 退出原因 | 「运行输出」/「日志」顶部异常退出摘要 + 原因面板；异常状态徽标链接；运行实例退出列 / 事件行跳转；正常停止不出现异常摘要 | T4-77 数据/接口、T4-78 UI |

## 外部进程可见性与预期核对（待排期，未实现；2026-12-18 用户要求）

> 用户需求（2026-12-18）：系统应能显示当前需要运行的**所有外部进程**（例如 ffmpeg 转码）；可在频道详情显示当前涉及的进程，不正常时据此判断原因；另有一个**整体视图/设置**显示“应该有转码但没有的进程”，用于判断是否正常；均在**高级模式**。设计/数据见 01 §3.17，界面见 03 §5.4.2/§5.8.2，行为见 04 §3.9.1；任务 T4-92~T4-94（未实现，待 C/D 批完成后排期）。未实现前不显示入口（不置灰占位、不给假数据）。

| 项 | 内容 | 任务 |
|---|---|---|
| 进程快照与核对 | supervisor 登记全部外部进程（转码/预览/雪碧图/质量/源预检/抓包解析/hooks）与当前快照 `runtime_processes`；应有转码按期望态+计划角色得出；实际按登记身份+`/proc` 复核（防 PID 复用）；状态 运行中/应有未运行/意外残留/按需短进程；启动宽限 + 连续 2 周期缺才判缺失；daemon 离线/快照过期 → 无法核验；`process_audit` 默认开、`process_audit_interval` 默认 1s（1–10s） | T4-92 |
| 频道详情「进程」 | 高级模式新 tab（简单模式经「高级信息」）：概要、应有转码进程 vs 实际、应有未运行原因、其他外部进程、意外/残留；PID/PGID、启动时间/时长、脱敏命令、跳运行输出/退出原因/重试；只读，不杀进程；5s 刷新/隐藏暂停 | T4-93 |
| 系统页「外部进程」总览（高级模式） | 全局概要（应有/运行/应有未运行/意外/短进程）、默认突出“应有未运行”列表、意外/残留、全部列表筛选、跳频道「进程」；核验开关/间隔在运行设置 | T4-93 |
| 验收与回归 | 真实 daemon + 真实 ffmpeg；正常停止/窗口外/按需空闲/暂停不算缺失；kill/失败/退避/隔离/多频道/短进程/意外/残留/PID 复用/快照过期/核验开关与间隔/脱敏/页面检查/测试数 | T4-94 |

## 夜间通用重启与频道质量监控（待排期，未实现；2026-12-18 用户要求）

> 用户需求（2026-12-18）：supervisor 应在夜间重启转码服务（属于频道质量监控的一部分），可定义**整体重启时间**；也可以针对每个频道定义额外的质量监控，避免丢包带来质量漂移；某些频道可能每几小时就需要重启（避免 PID/时间戳/码率漂移）；质量检测需要额外处理日志、分析切片（例如切片尺寸变化）。因此**缺省情况下通用重启是必要的**，单频道质量检测或定期重启是**可选的**。设计见 01 §3.15/§2.7.11，界面 03 §5.4.3，行为 04 §4.6；任务 T4-95~T4-97（未实现，待排期）。

| 项 | 内容 | 任务 |
|---|---|---|
| 全局夜间通用重启（默认开） | 默认 04:00 开始、错峰 30m；运行中的频道每天滚动重启一次；跳过暂停/窗口外/按需空闲/退避/隔离/启动中/停止中并记原因；不计失败/不熔断/保留数据；系统设置可改时间/错峰；频道显示下次计划重启 | T4-95 |
| 频道级定期重启（可选） | `inherit`（默认继承全局）/`off`/`interval`（1–24h，常用 2/4/6/12h，默认 6h，带抖动）；适合少数需每几小时重启的频道；旧固定间隔/显式 off 兼容 | T4-95 |
| 频道可选质量监控（默认关） | 检查项扩展：原生流/时间戳/连续性/解码/切片完整性 + **切片大小变化**（相对滚动基线 warn 20%/bad 40% 可配）+ **日志丢包/损坏**（额外日志处理；建议开完整输出，否则标注可能不完整）；低优先级、不二次拉源；结果入质量样本 | T4-96 |
| 质量触发重启（可选，默认仅告警） | `quality.action=alert` 默认只告警；显式 `restart` 时连续 2 次 warn 或 bad、冷却 30m 才滚动重启；事件 `restart.quality`，不计失败/不熔断/不改配置；不运行/暂停/退避/隔离跳过 | T4-96 |
| UI 与验收回归 | 系统运行设置/频道高级配置/健康与质量页展示策略、下次重启、新指标与最近质量重启；真实环境回归、多频道、旧配置兼容、页面文案与测试数回填 | T4-97 |

## 内存优先输出与 tmpfs 初始化（已发布（0.7.0））

> 用户需求（2026-12-17）：0.6.2 已支持内存（tmpfs）保存 HLS，但不是推荐项；要求把**内存盘作为 HLS/DASH 输出的推荐默认**，配置时自动查找系统 tmpfs（通常 `/dev/shm`，容器中可能是其它挂载），在 tmpfs 内初始化服务子目录（额外配置与初始化任务）；已有目录清理策略对内存输出更严格（缩短间隔）；并补充 ffmpeg 可用的 HLS 输出选项。设计与取舍见 01 §2.7.12，界面见 03 §5.3/§5.8.1，用户行为见 04 §3.5/§3.13；**任务 T4-80~T4-84 已发布（0.7.0，提交 `2fef0f9`；WSL 1024 / root 1028，含 4 条真实 tmpfs 用例，Chief 实跑；真实环境证据由开发回报）**。0.6.3 包内仍是 0.6.2 行为（历史），0.7.0 起包含 B 批。**产品确认口径**：快速创建内存默认配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）、`storage.maxAge 10m`、`deleteThreshold 1`；无 tmpfs 或 `storageMode:"disk"` 时默认磁盘 `<media>/hls/<id>`、`deleteThreshold 3`；新增 `preview.path`、`POST /api/v1/system/tmpfs/cleanup`、`tasks.preview_dir` 列；旧频道级 `storage.type=tmpfs` 兼容映射 memory 并沿用 0.6.2 目录/校验；`hls.flags` 用逗号/空格分隔字符串；`storage.tmpfs.serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 本轮仅 config/env 可改，**运行设置页可编辑未实现**（后续并入运行设置批次）。

| 项 | 内容 | 任务 |
|---|---|---|
| tmpfs 探测与服务目录初始化 | 读 `/proc/mounts` 找可写 tmpfs（`/dev/shm` 优先，另含其它挂载）；保存配置时初始化 `<mount>/<serviceRoot>/<channelId>/`；启动复检/自动重建；挂载丢失明确报错不静默改磁盘；系统页卡片与 API/doctor | T4-80 |
| 输出存储配置重设计 | 输出级 `outputs[].storage.mode=memory\|disk`（新配置默认内存盘/推荐，旧配置 disk 兼容）；配额与可用容量校验、422 错误码；向导默认与回退提示；预览/雪碧图默认落磁盘；服务访问页只读展示 | T4-81 |
| 内存输出更严清理 | 兜底清理 15s（可配 5–60）、热检查 1s（可配 1–5）、`deleteThreshold` 默认 1、窗口下限 15s；启动前先扫；停止/禁用/删除清空内存输出目录；预览/雪碧图默认磁盘；挂载异常保护 | T4-82 |
| ffmpeg HLS 输出选项补齐 | 默认 `temp_file`、`independent_segments`；可选 `program_date_time`；拒绝 `split_by_time`/`single_file`/`iframes_only`/`round_durations`/`second_level_*`/`-hls_segment_size`/加密相关（422 列出可用项）；`initTime` 去 `append_list` 规则保持 | T4-83 |
| 验收与回归 | 真实环境端到端回归、清理间隔实测、页面文案检查、测试数与文档状态回填 | T4-84 |

## 快速配置与高级配置（已发布（0.7.0））

> 用户需求（2026-12-17）：新建频道流程过于复杂；应拆成**快速配置**（默认，只填频道名、频道 ID 自动/手动、输入地址、编码配置、描述）与**高级配置**（其余项在高级配置中修改指定）。界面见 03 §5.3.1/§5.3.2，设计见 01 §2.6.4，行为见 04 §4.1/§4.2；**任务 T4-85~T4-86 已发布（0.7.0，提交 `a245f77`；WSL core 987 / root 991，Chief 实跑；真实环境证据由开发回报）**。0.6.3 包内仍是旧新建表单（历史），0.7.0 起包含 A 批。**输出存储内存盘优先已随 B 批（`2fef0f9`）实现**：有推荐 tmpfs 时快速创建默认 memory（配额 `min(1GiB, 可用×50%)`、下限 `min(16MiB, 可用×80%)`、`maxAge 10m`、`deleteThreshold 1`）；无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<id>`、`deleteThreshold 3`。0.7.0 前 B 批中间态测试 WSL 1024 / root 1028（Chief 实跑）。

| 项 | 内容 | 任务 |
|---|---|---|
| 快速配置 | 5 项：频道名、描述（可选 ≤200 字；2026-12-24 移到频道名下方：已实现（代码+单测）；真实运行/浏览器未验证）、频道 ID（自动生成/重新生成/手填，创建后不可变）、输入地址（一个主源 URL）、编码配置（默认或已有参数）；服务端自动补默认（HLS 单输出、内存盘优先按 T4-81、切片 10s/列表 6（2026-12-24 新建默认改 10s：已实现（代码+单测）；显式配置优先）、默认启用并自动启动（2026-12-28 改，实现中/未验证）、默认自动发布（2026-12-25 改，实现中/未验证）） | T4-85 |
| 高级配置 | 原完整步骤式表单保留；从快速配置「展开高级配置」带入 5 项；编辑时快速修改只改基础字段、不重置高级配置 | T4-85 |
| 描述字段 | `#description` 可选 ≤200 字，仅展示、不参与计划与摘要、变更不触发重启；详情/列表返回；`PATCH /api/v1/channels/{name}/basic` 与 `POST /channels` 快速载荷 | T4-85 |
| 验收与回归 | 真实环境快速/高级/快速编辑/预检失败/旧配置兼容/页面文案/`tests/run.php` 实测 | T4-86 |

## 服务访问缺省路径与存储根映射（已验证（真实站点，W105，2026-12-20，`bd4481e`））

> 用户需求（2026-12-17）：服务访问里可设置**缺省路径**，支持根目录视频 URL（频道 `abc` → `/abc/playlist.m3u8`）；可把**内存文件系统目录**设为根服务路径或其它前缀的服务路径；可增加 `/live` 等直播前缀（`/live/abc/playlist.m3u8`）；频道**高级配置**也可指定其它输出路径，不输出服务访问设置的服务路径。配置模型/接口见 01 §2.9，界面见 03 §5.6，行为见 04 §3.6；**任务 T4-87/T4-88/T4-98 已实现并真实站点验收通过（W105：2026-12-20，干净 worktree `bd4481e` + 独立真实 FrankenPHP 站点 18791/18792；提交 `b373412`、`6726dbf`、`d6814de`、`a67586a`、`bd4481e`；W104 修复 R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 均复验通过）**，可标「已验证（真实站点，W105）」；C 批提交时测试 WSL 1076 / root 1080，当时主分支 `bd4481e` 1181 / root 1185（0.7.0 最终发布 `58fd17a` 1201 / root 1212；发布准备 `11e4a02` 1197 / root 1201）。**实现补充**：`publish.port` 专用流端口片段（只提供流、`/admin*` 拒绝，`publish.stream_site_fragment` 可覆盖路径，沿用 validate→restart→selftest→rollback）；`publish.defaultPath/root/aliases`；`pathMode=follow|custom`（follow 默认输出跟随服务访问缺省根，快速创建不询问路径；旧频道无 pathMode 不迁移）；`service_access`（`followsDefault/inServiceRoot/prefix/root/rootType/exposed/url/effectiveMaxBytes/derivedMaxBytes`）；follow 内存根缺 `storage.maxBytes` 运行时派生默认配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`，不写回 tvlist，显式优先、显式 0 422、custom 内存仍要求显式配额）；发布状态 `mapping_state` 三态提示；`POST /api/v1/publish/path-check`。**W92 真实站点验收发现并修复的缺陷（`a67586a`）**：专用片段 validate 加 `--adapter caddyfile`；专用片段 `access_filter` 实例名改 `tva_stream_<key>` 避免与主站点冲突；专用片段末尾 `respond 404` 兜底；缺省路径/额外前缀父子重叠校验（如缺省 `/a/b` + 额外前缀 `/a` 拒绝）。后续 W103/W104 复测修复（`bd4481e`）与 W105 真实站点验收均通过；**T4-88/T4-98 已验证（真实站点，W105）**。**限制/口径**：旧 `publish.mode=dedicated-port` 不自动转为新 `publish.port`（旧 entry 保留）；新映射入口默认 `intranet`，同频道/同目录旧 entry 沿用其 access/allow/deny；`storageMode:"disk"` 回退为 custom 目录；`service_access` 只覆盖 HLS/DASH；旧 per-entry 发布不更新 `mapping_state`；专用流片段目录需 Caddyfile import（W105 已验证）；页面走查已通过（W105；T4-79 浏览器点击走查 W109 也已通过）。旧 `publish.mode` 与 `/live/<id>.m3u8`、`/live/<id>/` 保留兼容别名。

| 项 | 内容 | 任务 |
|---|---|---|
| 缺省路径与存储根 | `publish.defaultPath` 默认 `/`（支持根目录 URL `/abc/playlist.m3u8`；可设 `/live`）；`publish.root` 可设为内存盘目录（推荐，T4-80/81）或磁盘/自定义目录；校验安全/可写/配额/内存盘规则 | T4-87 |
| 额外前缀 | `publish.aliases[]`（如 `/live` → 同一或另一根）；单频道多前缀 URL 同时生效，重复/重叠/保留名 422 | T4-87 |
| 默认输出与高级覆盖 | HLS/DASH 输出默认 `<缺省根>/<频道ID>/`；高级配置自定义到映射根外 → 不生成 URL、不暴露并标注；落在某个根下按该前缀暴露 | T4-87 |
| 修改影响与兼容 | 修改映射前二次确认并列受影响频道与新旧 URL；发布/应用/探针覆盖多前缀；旧模式与旧路径兼容；未发布 404 属预期 | T4-87 |
| 验收与回归 | 真实环境 curl 验证根 URL、`/live`、多前缀、内存盘根、自定义输出不暴露、旧配置兼容、页面文案与测试数 | T4-88 |

## 简单服务模式与频道详情基本视图（已发布（0.7.0））

> 用户需求（2026-12-17）：把**简单服务模式**与**复杂高级配置**分开，最常用的是简单模式；按此重新规划频道添加与管理。频道详情**优先显示最基本情况**：切片情况、缓存大小、更新情况、更新历史记录，然后才是更复杂的信息。设计见 01 §2.6.3，界面见 03 §5.2/§5.4，行为见 04 §3.1/§4.1；**任务 T4-89~T4-91 已发布（0.7.0，提交 `a245f77`；WSL core 987 / root 991，Chief 实跑；真实环境证据由开发回报）**。0.6.3 包内仍是旧界面（历史），0.7.0 起包含 A 批。简单模式不删除高级/诊断能力：原标签页收在「高级信息」折叠；**运行输出 T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109），可从异常状态链接与「高级信息」进入**。

| 项 | 内容 | 任务 |
|---|---|---|
| 简单/高级模式 | 默认简单模式；列表基础列 vs 完整列；新建/编辑 5 项 vs 完整表单；详情基本视图 vs 11 标签页；切换只改呈现、不改后端/配置 | T4-89 |
| 详情基本视图 | 顺序 切片情况 → 缓存大小 → 更新情况 → 更新历史记录；缺失显示「—」/空态、不编造；5s 刷新 | T4-90 |
| 更新历史数据 | 新增 `stream_update_history` + `service-summary`、`update-history` 接口；更新/异常/重启/清理/暂停恢复/切源各记一条；保留 24h/500 条；写入不阻塞 | T4-90 |
| 验收与回归 | 真实出流、停更/断流、重启/清理、保留清理、模式切换不丢配置、诊断入口可达、文案与测试数 | T4-91 |

## M7 明确不做

- 参数继承/模板组合（v1 只做 `name@N` 不可变版本）。
- 多输出可视化编排、复杂滤镜画布。
- 旧 `/streams/op/api/*` 兼容层（按需另立）。
- 多节点/边缘转码、分布式调度。
- DRM、SCTE-35、多租户、NLE。
- 可选：接入简洁的外部监控器；复杂监控交给专业体系，不作为运行依赖。

---

## 建议顺序
1. **T0-01 → T0-07**：先把契约、配置与 ffmpeg 能力清单跑通（不碰进程）。
2. **T1-01 → T1-14**：运行时 MVP（含租约、排队、digest/adopt、预检、控制平面、Scheduler、定期重启），用一条 HLS 频道验证。
3. **T2-01 → T2-07**：单输入单输出转码能力，与 v2026 diff。
4. **T2-08 → T2-13**：多输入、多输出、执行模式、映射/滤镜/透传与矩阵验证。
5. **T2-15 → T2-27**：编码参数版本化、GPU 校验、水印、合并、HLS 连续性、服务访问、健康采样与预览图。
6. **T3-01 → T3-11**：分协议源探测、防抖切换、运行期健康、受限重写、深度质量、清理与孤儿回收。
7. **T4、T5**：API、Schema 表单与 digest 冲突、desired×observed、部署、legacy 适配、监控告警。
8. **T6**：P2 能力按开关补齐，不进入默认路径。
9. 每完成一个里程碑，做一次“状态库 + 进程组 + 日志”对账。

## 完成定义（DoD）

- 配置：tvlist 可解析、可校验、可 dry-run；版本引用可追溯。
- 运行时：无 PID 权威、无 `eval`、无 shell 拼接、无孤儿；租约唯一写者。
- 控制面：CLI/HTTP 只经控制 socket 写入；transcoderd 停止时返回 503，无并发双写。
- 插件：新增流/协议只需新增插件与注册一行。
- 发布：HLS/DASH 子路径/独立端口可用；IP/CIDR 规则可回滚。
- 健康：stall 可计算并展示 24 小时曲线；指定频道可开启深度质量检查。
- 清理：tmpfs 有配额与热清理；日志按 7 天/500MB 清理；预览图按保留期清理。
- 预览：预览图按配置间隔生成，尺寸/格式/保留可调。
- 部署：单机一键安装、可升级、可回滚。
- 监控：`/health`、`/metrics`、`/alerts`、`/alert/check` 可用；spug 轮询可触发告警。
- 验收：M4 的故障演练四项全部通过；HLS 重启后 MEDIA-SEQUENCE 连续。

---

## 待验证清单（环境不具备 / 需换机）

> 口径：**这里只列“已有代码或已有验收要求、但当前环境验不了 / 只验了一部分”的项**。整块功能未实现的，如果也卡在同一环境（如 T4-51/52），一并列上但写清“未实现”。补验后请把结果回填到对应任务行，并加日期与证据。

| 项 | 为什么验不了 | 已验到哪一步 | 换什么环境能验 |
|---|---|---|---|
| T4-49 GPU 厂商识别与硬件编码（NVENC / QSV / VAAPI / AMF / VideoToolbox） | 本机无 GPU：`/dev/dri`、`nvidia-smi`、`rocm-smi`、`vainfo` 全无 | 设备级探测与降级已验（`bf457de`）：`vendors()` 返回 `nvidia`/`intel-qsv`/`vaapi` 均 `absent`（理由「当前机器未检测到该厂商的 GPU 设备」）、`cpu=verified`，UI 对 absent 置灰并标「（当前机器不可用）」；**真实厂商识别与硬编实跑未验** | 有 NVIDIA（NVENC）或 Intel（QSV/VAAPI）或 AMD（AMF/VAAPI）的 Linux 机器；需装驱动与 `vainfo`/`nvidia-smi`，用 `ffmpeg -encoders` 交叉验证 |
| T4-38 抓包主路径（`capture:udp`） | 本机无 `tcpdump` 与 `tshark` | 只验“缺工具时明确报错、`probe:stream` 在 tshark 缺失时降级”；真实网卡抓 UDP→生成频道未验 | 有 root、`tcpdump`、`tshark` 的 Linux，且有一张能收到组播/单播 UDP 的网卡 |
| T4-40/T4-41 硬件编码器实跑（含水印叠加在硬编路径） | 同上，无 GPU 设备 | 软件编码（x264）路径与真实水印抽帧已验；硬编未跑 | 同 T4-49 的 GPU 机器；需真出流 + `ffprobe` 确认编码器与分辨率 |
| T4-35 ABR 双档 HLS 出流与客户端选档 | 当前只做了 Windows 单测/argv 断言，未在 Linux 起真频道 | ABR 主从配置、`-var_stream_map`/`-master_pl_name` 的 argv 与单测已过；真实出双档、`master.m3u8` 被播放器正确选档未验 | Linux + 真实 ffmpeg；再加一个 HLS 播放器（hls.js/ffplay）与弱网（`tc netem`）观察切档 |
| ABR 多码率在弱网下的切档 | 需要可控带宽与真实播放器；当前环境两者都没有 | 未验 | Linux + `tc netem`（限速/丢包）+ hls.js 或 ffplay 观察播放器切档日志 |
| T4-45 root-compat / dedicated-port 发布路径 | **部分实现**（`/live/<channel_id>/` 最小映射已做）；root-compat、`/<id>/playlist.m3u8`、专用流端口未实现 | `/live` 最小闭环与真实探针已验；其余未验 | Linux + Caddy/frampp 站点片段可写、可 reload；需能改 `caddy.d` 并验证 18101 专用端口 |
| T4-51 / T4-52 专用流端口与两层访问策略 | **未实现**（依赖 T4-45/47）；且需第二站点与真实客户端 IP | 未验 | 同 T4-45；另需两个来源 IP（或 `curl --interface`）验证流/管理策略互不影响 |
| T4-53 事件表“库文件大小”快照 | 验收要求 COUNT + 库文件大小，当前只采到计数与增量 | 计数与增量已验（+177 → +0、+47 → +1） | 任意 Linux 运行环境，停写后取 `stat`/`du` 两次即可，无需特殊硬件 |
| T4-55 旧“文档写法”配置的迁移提示 | 开发只报了“422 + 可用键”，旧写法（`options.*`）的迁移提示文案未实测 | 422 字段级错误与可用键已验 | 任意环境走真实 HTTP validate 即可，不需要媒体设备 |
| T4-56 image2 真实出图 + `ffprobe` 认 `mjpeg` | 只验了 argv（`-c:v` 一次、无码控参数）；真起频道出图未做 | argv 已验 | Linux + ffmpeg/ffprobe，10s 出图即可；无需 GPU |
| T4-61 钩子 fatal 退避后的 8s 事件增量 | 退避逻辑已提交，缺修复后的实测计数 | BACKOFF/QUARANTINED 行为已验；8s 内 `start_blocked` 增量未测 | Linux + 真 daemon；脚本需在 ext4 且设 `TVA_HOOKS_DIR`（drvfs 下 0777 会被拒） |
| T4-63 无日志/空日志时 0 字节快照 | 提交未带测试，也未真跑 | 代码判空后跳过并记 `incident.skipped(log_missing)`；真跑未验 | 任意 Linux 运行环境，造“日志文件不存在”和“日志为空”两种场景 |
| T5-05 spug 真实联调 | 没有可用的 spug 实例 | 接口语义按代码核对 + `/health` 200/503 已真跑（`bf457de`），`09-operations.md` 已写配置步骤；未与真实 spug 跑通 | 一套 spug（或兼容的 HTTP 监控），按 `09-operations.md` 配两条监控并触发一次告警/恢复 |

