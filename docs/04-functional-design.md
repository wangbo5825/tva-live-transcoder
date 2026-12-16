# 直播转码子系统功能设计

> 设计：[01-design.md](01-design.md) · UI：[03-ui-design.md](03-ui-design.md) · 版本与许可：[11-editions.md](11-editions.md)
> 范围：只覆盖直播转码；不含分发、录制、点播、CDN。

---

## 1. 角色与使用方式

- **管理员（单角色）**：本机或受控 IP 访问，负责频道配置、启停、排障、告警处置。
- **外部系统**：spug 轮询告警接口；旧 CMS 可通过兼容层调用（后续）。
- 使用方式：Web 管理台为主，CLI 为等价能力与自动化入口；所有 UI 动作都有对应 CLI/API。

## 2. 功能地图

```
频道管理   CRUD / 复制 / 启停 / 删除 / 导入导出
配置       schema 校验 / 能力校验 / dry-run / diff / 原子写
输入       多输入 / 源池 / 主备切换 / 手动控制
转码       编码参数 / GPU 策略 / 水印 / 合并为转码单元
输出       多输出 / ABR / 参数选择 / 执行模式 / 预览图
发布       服务访问 / 子路径映射 / 独立端口 / IP 访问控制
运行时     reconcile / 状态机 / 进程组 / 退避 / 熔断 / 定期重启
自愈       健康探针 / stall / 切源 / 孤儿回收 / 清理
质量       24 小时健康曲线 / 深度质量检查（按频道）
预览       预览图输出 / 尺寸 / 间隔 / 保留
清理       日志保留 / 切片 / 预览图 / tmpfs 配额
可观测     日志 / 事件 / 指标 / 告警
系统       能力清单 / 路径端口 / 诊断 / 升级回滚
兼容       legacy tvlist / legacy 插件适配
兼容界面   旧版绿色界面（迁移用，最小功能子集）
```

## 3. 功能明细

### 3.1 频道管理

- 新建：频道名、插件类型、初始配置；默认停用，确认后启用。
- **频道 ID**：创建时按频道名自动生成（小写字母+数字，默认 8 位、最长 12 位、全局唯一、不可变）；生成规则见 01 4.5。URL/发布路径一律用 ID，不用频道名；纯中文/符号名回退 `ch` 前缀；改名不改 ID；仅创建时可显式指定 `#id`，后缀冲突自动递增；保留名 `admin/api/assets/legacy/live` 不可用。**B 档已实现（`254017b`，已验证）**：创建时可显式填 ID 或点「重新生成」（规则只在服务端），**创建成功立即落库**（不依赖 reconcile）；已存在的 ID 永不被覆盖，编辑时改 ID 返回 422 `channel_id.immutable`；格式/保留名/重复分别是 `channel_id.invalid`/`.reserved`/`.taken` 422 字段级；tvlist 里的 `#id` 仅作人工备注、不回读，权威在状态库；列表显示 `#<id> · 类型`，详情显示「频道 ID」与「发布地址 `/live/<id>/`」可复制。**C 档未实现**：改名、旧 ID 保留历史。
- **极简模式**：插件类型选 `hls` 时，一路输入、一种编码参数、一个 HLS 输出；目标按服务访问路径、切片/列表用默认；高级字段隐藏，生成标准 tvlist，可切回完整模式。
- 编辑：表单或原始 tvlist；保存前校验与 dry-run；展示 diff。
- 复制：复制配置，频道名必须不同，默认停用。
- 删除：置 `REMOVED` → 等待所有实例 STOPPED/FAILED/QUARANTINED/REMOVED 且 pid 判死 → 归档 tvlist → 清理产物 → 清源池；超时保持文件并返回可重试错误。
- 启用/停用：只改期望状态，不删除配置。
- 生命周期：全局默认定期重启间隔（off/6h/12h/24h），频道可覆盖；低质量源可设更短间隔，统一加抖动。
- 状态：同时展示 `desired_state` 与 `observed_state`；聚合取最差 observed，并显示运行计数。
- 导入/导出：tvlist 文本导入导出；导入必须通过校验。

### 3.2 配置与校验

- 统一解析：`#type`、`#key value`、裸行源、点号路径的多值与数组。
- schema 校验：必填、类型、范围、枚举、正则、跨字段互斥、条件必填。
- 能力校验：format/container/encoder/filter/protocol 与 ffmpeg 能力清单比对，未知值给出候选。
- dry-run：生成每个进程的 argv、产物、健康与策略；不启动进程。
- 预检：dry-run 输出 `preflight` 结果；fatal 失败阻断保存/启动，非 fatal 显示警告，未实现能力进入 `todos`。
- 快照与 diff：`plan_snapshots` 落库；编辑时对比当前与待保存计划。
- 原子写：写 `.staging` → 校验 → rename；失败不覆盖原文件。
- 并发编辑保护：读取 `config.digest`，保存带 `if_digest`；不一致返回 409 并展示字段级 diff，用户选择覆盖（`force`）或放弃。
- 写路径：UI/CLI 通过 `var/run/transcoder.sock` 提交保存命令，由守护进程统一校验、写盘并触发 reconcile；管理器未运行返回 503。
- 保存后显示“等待滚动重启”，轮询到 digest 更新且 observed 回到 RUNNING。

### 3.3 输入管理

- 多输入：`inputs[]`，每输入独立 URL、协议、格式、输入选项、探测参数、`-ss/-t`、解码加速。
- **输入类型**：网络流 / 本地文件 / 测试信号（`kind=url|test`）。
- **协议识别**：填 URL 自动按 scheme 识别；下拉选协议时只改 URL 的 scheme，保留主机/端口/路径/参数；以 ffmpeg `-protocols` 能力为准，支持大多数协议。
- **协议高级参数**：按协议给默认与校验——通用 `-re`、probesize/analyzeduration、`-ss/-t`、超时/重连；RTSP `rtsp_transport`；UDP/RTP 缓存与 `overrun_nonfatal`；HTTP 重连/UA；文件 `stream_loop`。
- **多输入关系**：`inputs[].role` 区分视频/音频/数据；输出用 `map` 引用。主备用 `failover.mode=failover`；无主备用 `sequential`——每次启动/断线重连按 `ordinal` 顺序尝试直到出数据；`off` 只用第一路。
- **PID 选择**：TS 输入可解析节目/PID，选指定视频/音频流；存 `inputs[].streams[]`，计划映射为流索引；映射失败报错（见 3.16）。
- **测试信号**：ffmpeg lavfi 生成，`pattern` 支持 `smptebars`（彩条，默认）/`testsrc2`/`testsrc`/`color`；默认 `1280x720@25`、叠加 `drawtext` 时间码、1kHz 正弦音频；`duration=0` 表示无限；无需真实源，用于冷启动、联调、验收演示。
- **本地文件测试源**：支持绝对路径与 `file://`；`loop=true` 时 `-stream_loop -1` 连续输出，避免播完退出。
- 预检：`kind=test` 检查 lavfi 解复用器/源滤镜/drawtext/字体；本地文件检查存在、可读、非目录；失败 fatal 并给出字段。
- 源池：主/备/多源，按 `priority DESC, ordinal ASC` 选择；记录 `active_source_id`、`failover_count`、`source_down_since`。
- 分协议探测：RTSP OPTIONS/DESCRIBE、RTMP 握手、HLS `#EXTM3U/#EXTINF`、HTTP 实际字节、UDP/SRT 标记 skipped。
- 探测预算：单轮默认 2000ms，且不超过租约 TTL/2；非阻塞 + 严格 deadline。
- 手动控制：切换、禁用、恢复；操作写事件。
- 防抖：确认窗口、回切抑制、每源独立指数退避、全源不可用隔离并到期重置。
- 运行期判定：断流切源；冻帧只降级；启动宽限避免旧 playlist 误判。
- 切源事件：from/to、reason、probe_ms、downtime_ms、down_since、switched_at。

### 3.4 编码参数与合并

- 命名编码参数：定义可复用的视频/音频/滤镜/GPU 参数，供多个输出引用。
- 参数管理：新建、编辑（生成新版本）、复制、删除（被引用时禁止）、查看引用关系。
- 版本化：`name@N` 显式钉版本，版本文件不可变；裸名自动钉到最新版并写回；切换版本只影响该频道并触发滚动重启。
- 批量切换：切换版本的频道下拉含「全部频道」，等价于“所有引用该参数的频道/输出”；二次确认后逐频道执行并报告结果，部分失败不回滚已成功项。
- GPU 策略：`auto/off/force` + 厂商/设备/降级链；能力三态 `verified/detected/absent`；厂商下拉只列检测到的厂商；`force` 不可用保存前报错。
- 输出选择：每路输出通过 `profile` 引用参数；输出级只覆盖容器/目标/切片/复用器选项。
- 合并判定：输入映射 + 参数摘要（编码参数/滤镜/水印/实际硬件编码器）相同 → 合并为一个转码单元。
- 合并执行：一个转码单元只编码一次，通过多输出/tee 分发到不同容器与目标。
- 合并结果：`tvatask plan` 输出转码单元、输出数量、进程数与节省的重复编码；UI 展示“转码单元 → 输出”。
- 拆单元：编码参数、滤镜、输入映射或实际硬件编码器不同则必须独立编码；不静默合并。
- 执行模式：`encode-unit`（默认，按参数合并）、`per-output`（强制分开）、`single-process`、`auto`。
- 水印：独立选项，支持**图片与文字**，可多条组合；图片支持静态/多文件轮换/随机位置/轮换+随机，文字支持内容/字体/字号/颜色/背景框/位置/时间窗。**水印只属于编码参数（全局 profile 或频道 `profiles[]`）**；tvlist 的 `outputs.N.watermark.*` / `overlay.watermark` 不生效，校验返回 422 + 字段级错误 + 迁移提示，不静默忽略。
- **编码参数编辑器**：GPU 厂商用友好显示名（NVIDIA (NVENC)、AMD (AMF)/AMD (VAAPI)、Intel (QSV)/Intel (VAAPI)、Apple (VideoToolbox)、CPU），驱动名放括号；视频/音频编码器下拉选择（能力三态）；码控/分辨率/帧率之外，提供 preset（ultrafast…veryslow；硬编 p1–p7）、profile、level、GOP、tune、x264/x265 参数。
- 水印属于编码参数的一部分，在转码单元内只叠加一次；水印不同必须拆单元。
- 水印校验：文件存在、格式可解码、overlay 滤镜可用；plan 阶段报错，不静默跳过。
- 增强能力（0.6.1 已发布）：**fMP4 输出、按需转码、响度归一化、缩略图/雪碧图、源预检 ffprobe、multi-pass 两遍编码已实现**；**LL-HLS 未实现**（当前 ffmpeg 无低延迟参数，选择时明确提示不支持，不静默降级）；**按客户端能力选档未实现**。P2 全部开关化、默认关闭，不改变默认 HLS 行为。multi-pass 与雪碧图周期刷新、按需冷启动属 0.6.1 已发布能力能力，对外口径以 `CHANGELOG.md` 为准。
- **加密流（P2 · 待讨论）**：HLS AES-128/CENC/DRM 先登记需求，密钥管理与播放器兼容后续讨论；本版不实现。
- 非目标：SCTE-35、多租户、分布式转码、NLE。

### 3.5 输出管理

- 多输出：`outputs[]`，每路独立类型、容器、目标、编码参数、滤镜、复用器选项、HLS 参数。
- **输出命名**：自动生成 `main`、`second`…，可改为 `hls`/`dash` 等；名称只用于显示与标签，不进 URL。
- 参数选择：每路输出通过**下拉选择**已有 `profile`（可新建）；不再手填 `name@N`。相同参数的多路输出自动合并编码。
- **目标与协议**：HLS/DASH 默认目标为 `<paths.media>/hls/<频道名>`（0.6.2 未发版起落在 `<prefix>/var/media/...` 下，不再写死 `/data/streaming`；可自定义但提示访问风险）；推流填 URL；文件填路径；图片序列填目录/模板。输出形式以 ffmpeg 能力清单为准。
- **HLS 过期切片与快速起播（0.6.2，未发版）**：HLS 输出统一带 `delete_segments` 与 `-hls_delete_threshold`，`outputs[].deleteThreshold` 取 1–100（默认 3，0 不允许），保留窗口约 `list + threshold`；断流重启会多留约 `threshold` 个切片，由周期兜底清理。`hls.initTime` 默认 `1s`（`off`/0 关闭，0–60 秒，仅 `0 < initTime < segment` 生效）——开启后从启动到集齐播放列表切片更快（实测 segment=6/list=3：关 18.65 秒 → 开 3.91 秒）；**代价是生效期间去掉 `append_list`**，重启后 playlist 以 epoch 序号重写，`hls.initTime off` 恢复旧行为。显式 `video.gop` 保留，`copy` 输出只加 `init_time`。
- ABR：`abr.ladder[]` 定义档位；用 `master=true` 主输出 + `rendition=<name>` 子档形成“主输出+子档”关系；生成 master playlist。**当前实现（`53ed74b`）**用 `abr.enabled` + `abr.renditions.M.profile` 的单进程 `-var_stream_map` 形式生成 `master.m3u8`，`outputs[].master/rendition` 尚未实现。
- 执行模式：`encode-unit`（默认，按参数合并）、`per-output`、`single-process`、`auto`；不兼容时明确报错，不静默合并。
- 流映射：`map` 选择输入/流类型/索引，支持多音轨、多字幕、数据流。
- 转封装：`copy` 视频/音频，支持 HLS/DASH/FLV/RTMP/SRT/UDP-TS/文件。
- 预览：为 HLS 输出生成预览 URL；无输出时说明原因。
- **图片序列/预览图**：在编码参数里定义图片系列（尺寸/格式/质量/间隔），在输出中添加 `kind=image2` 输出；`preview.*` 作为便捷开关映射到同一输出；不参与编码合并。UI 输出步骤可见该类型。
- HLS 连续性：默认强制 `append_list + omit_endlist + epoch`（**0.6.2 起 `hls.initTime` 生效时去掉 `append_list`**）；重启/切源不清理目录；切片文件名避免同秒撞名；预览显示 MEDIA-SEQUENCE 与 ENDLIST 状态。
- 发布：HLS/DASH 输出可配置服务访问（frampp 子路径/独立端口）与 IP/CIDR 访问控制。

### 3.6 服务访问与发布

- 发布对象：HLS/DASH 文件型输出；FLV/RTMP/SRT/UDP 等推流目标不走此发布。
- 服务路径必须完整配置：根路径 `/` 或前缀 `/live`（可配）或独立端口，不能留空；输出目标默认引用它，自定义目录需提示访问风险。
- 存储支持 `/dev/shm` 等 tmpfs：设置容量/保留期，5s 热检查与 80/90/95% 清理；按配额估算可用频道数上限，创建/启动时准入，满则拒绝新发布并暂停低优先级频道。
- 管理面与媒体分离：所有管理页面/API 挂 `/admin`（如 `/admin/signin`、`/admin/channels`）；根路径与 `/live` 只放媒体。
- 发布模式：
  - `root-compat`：单码率 `/<id>/playlist.m3u8`，ABR `/<id>/master.m3u8`，DASH `/<id>/manifest.mpd`；兼容旧平台，默认推荐。
  - `live-path`：单码率 `/live/<id>.m3u8`，ABR `/live/<id>.m3u8`（master）+ 子档 `/live/<id>-<rendition>.m3u8`，DASH `/live/<id>.mpd`；前缀可配。
  - `dedicated-port`：独立静态文件端口（如 `18101`），root 指向输出目录。
  - `none`：仅本地文件消费，不对外暴露。
- 命名与保留名：单码率统一 `playlist.m3u8`，只有 HLS ABR 用 `master.m3u8`；`admin/api/assets/legacy/live` 不能作为频道 ID 或流名。
- URL 生成：单码率 HLS 用 `playlist.m3u8`，ABR 用 `master.m3u8`，DASH 用 `manifest.mpd`；状态库保存最终 URL，UI 可预览/复制。路径使用频道 ID，禁止把中文/符号频道名直接放进 URL。
- **发布是独立步骤（0.6.1 起）**：站点片段的发布映射由管理员在「服务访问」**显式发布**后动态插入，**默认不自动发布**（对外暴露应是显式动作，这是我们的取舍）。发布前 `/live/<id>/` 的 **404 属「未发布」预期，不是 `install-site` 缺块、也不是故障**：推导出的入口显示「未发布 / 发布后生效」，`published=false`、`status=unpublished`，**不计入异常**（`errors=0`、不告警），并提供一键发布按钮；服务访问页顶部与频道详情的发布地址旁都有对应提示。实测：发布后约 3 秒 200，删除入口约 4 秒后 404，重新发布约 3 秒后 200。
- 映射生命周期：输出启用创建、输出关闭清理、频道删除清理；映射关系可查询。
- 安全：子路径唯一、禁止路径穿越/符号链接逃逸/目录列表；端口来自分配表，冲突禁止保存。
- 端口边界：管理端口（默认 18100）提供 `/admin` 与管理 API；专用流端口（默认 18101，可配）只提供流，拒绝 `/admin*`。
- 访问控制（两层）：`access.stream` 作用于管理端口流路径 + 专用流端口；`access.admin` 只作用于 `/admin` 与 API，默认 intranet、可 public/custom。两者独立，管理被拒不影响流。
- 策略管理：`public/intranet/custom` 均可管理（新建/编辑/复用/查看引用）；intranet 网段可编辑，custom 维护 allow/deny IP/CIDR，deny 优先。
- 访问测试：先选策略域（流/管理），只输入 IP，返回 allowed/denied 与命中规则；测试不需要填 allow/deny，也不修改规则。
- 应用与回滚：优先用 `caddy-access`；插件缺失时在自有站点片段生成等价 Caddy `remote_ip` 规则（apply → validate → reload → 失败回滚），效果一致。两者都不可用才阻断发布，apply 明确失败、不写“已生效”。
- 状态与探针：入口状态由实际探针（HEAD/GET manifest、规则生效检查）判定，不以频道运行状态推断；**「未发布」不计为 error**（`status=unpublished`、`errors=0`），探针真失败才标 error 并告警。
- 审计：发布模式、路径/端口、访问规则变更记录操作者、时间与摘要。
- 探针：定期 HEAD/GET manifest，失败标记 error 并触发告警。

### 3.7 任务运行时

- reconcile：配置 → 计划 → 与期望/观测状态对比 → 启动/停止/重启。
- 状态机：PENDING/STARTING/RUNNING/DEGRADED/FAILED/BACKOFF/QUARANTINED/STOPPED/ORPHANED，**0.6.2 增 `PAUSED`**（存储/内存盘紧急暂停，原因可见，资源回落自动恢复）。
- 启动：argv 数组 + setsid 进程组；记录身份三元组；准备目录与锁。
- 停止：TERM 进程组 → 宽限 → KILL；幂等。
- 重启：只重启变化角色；不默认清理产物。
- 退避/熔断：指数退避 + 抖动；窗口超限进入隔离，可手动恢复。**人工恢复（0.6.1 起）**：管理台「重试」按钮 / CLI `tvatask retry <频道> [角色]` / API `POST /api/v1/channels/<name>/actions/retry`，清失败计数与下次重试时间后立即重启；任务在跑时只提示 `running`、不误杀。**`restart` 不会清隔离**（避免绕过熔断），会返回 `quarantined=true` 并给出重试提示。
- 租约/fencing：只有租约持有者可写库/拉起；接管递增 fencing token；旧 token 写入拒绝。
- 并发与排队：全局/驱动/频道三级上限；超限按 priority 排队；单轮拉起数受限；不抢占运行中任务。
- configDigest：配置变化按 digest 滚动重启；supervisor 重启后 adopt 存活实例，不重复拉起。
- 定期重启：到期触发 `restart.scheduled`，不计失败、不触发熔断；启动/退避/隔离中跳过。
- 周期作业：Scheduler 执行健康采样、日志轮转、热/冷清理、预览图、质量检查；不占常驻进程槽。
- 计划权威：运行时只做占位符渲染与源 URL/兼容编码器替换，不重新拼命令；参数不兼容时重新 plan 并记录事件。
- 并发：全局/频道/角色单例上限，防止重复拉起；batch 不占常驻槽。
- **按需转码（观众请求才启动，0.6.1 起）**：空闲超时停止任务，并清理该频道 HLS/DASH 输出目录**根下**的 playlist 与切片（不递归；`preview/` 与雪碧图产物保留）；**操作员手动停止不清空**产物。空闲期间请求播放地址返回 **404**（不是过期列表）；该请求经**站点访问日志**唤醒频道，约 **2–4 秒**后重试返回 **200**，并拿到全新的 `EXT-X-MEDIA-SEQUENCE`。正在播放的客户端每 1–2 秒拉一次列表，算活动，不会被空闲停止。**已知限制**：首次请求是 404，播放器必须重试；返回 `503 + Retry-After` 需要站点片段（`shared/install`）参与，0.6.1 未做；依赖站点访问日志可读，旧站点片段需重装才有 `log` 指令。
- **雪碧图周期刷新（0.6.1 起）**：`sprite.refresh` 取值 `off`（默认，与 0.6.0 完全一致）/ `60s` / `5m`。同频道最多一个 sprite 批处理，重叠触发不堆积（串行）；刷新失败走原有退避，**不把频道判为 DEGRADED**，不影响主任务。**间隔没有下限保护**，配得过小会连续串行执行、占用 CPU。真机实测（10s 间隔）：`generated_at` 每 10–11 秒更新一次，每次刷新产生 `task.batch.refresh` 事件。
- **multi-pass（0.6.1 起）**：默认关闭；仅允许**文件型单输出**任务，直播与多输出请求返回 422 并说明原因。收敛问题的根因（两遍输出流集合不一致导致帧数差 1–2 帧、x264 mbtree 统计不足）已修复：pass1 不再丢音频、两遍输出流一致；同一素材连续 20 次全过。代价是 **pass1 多一次音频编码**，属预期。

### 3.8 健康与自愈

- 探针：进程、输出新鲜度（playlist/切片增长）、TCP/HTTP、ffprobe。
- **质量评估多方法**（与进程状态并列的独立维度）：HLS 用 `segment-lag`（最后切片更新时间差）÷切片时长得 `factor`；默认 `≥1.0×` warn、`≥2.0×` bad、`≥3.0×` critical；恢复为逐级滞回（critical→bad `<2.25×`、bad→warn `<1.5×`、warn→ok `<0.8×`，各连续 2 次）。DASH 用 `manifest-lag`，文件用 `growth-lag`，推流用 `progress-lag`+TCP，预览用 `artifact-lag`；进程层判存活。
- 聚合：频道质量取最差输出；`unknown` 表示无产物/未采样/冷启动宽限，不算故障。`warn` 展示、`bad` 告警、`critical` 才自愈。
- **长期质量历史**：1 分钟/1 小时聚合（`health_aggregates`），保留 7d/90d；图表窗口 24h/7d/30d/90d，默认 24h；在 warn/bad/critical 切换、重启、切源处打点，点选跳到事件与故障日志；断档显示 `no data`。
- 频道列表必须直接展示质量徽标与数值（lag 与倍数），支持筛选/排序；详情“健康”页给指标曲线、阈值与长时间窗口。
- stall（未更新时长）仍保留为通用指标；HLS 优先用相对切片时长的 `factor` 判定。
- 健康曲线：10s 采样、1 分钟聚合保留 7 天，页面展示 24 小时 stall/码率/状态/重启。
- 深度质量检查：按频道开启；检查流存在、时间戳单调、连续性/丢包、解码错误、切片完整性；默认不二次拉源。
- 源切换：健康失败 → 切换源 → 重启实例 → 抑制回切。
- 孤儿回收：身份校验失败/无主进程按策略终止并记录。
- 清理：过期切片、旧日志、临时文件；磁盘配额；与重启解耦。

### 3.9 日志与事件

- 日志：实例级、角色级；尾部查看、跟随、下载；默认保留 7 天且单频道 ≤500MB；轮转、压缩、敏感字段脱敏。
- **ffmpeg 日志**：stdout/stderr 全量写入实例日志；默认 `-loglevel warning`，全局可按 T4-76 调到 `info/verbose/debug`（排障用）；**按频道单独设级别未实现**。
- **转码日志级别（运行设置，T4-76 已实现 `3dc8296`）**：`log_ffmpeg_level` 五档 `error/warning/info/verbose/debug`，**默认 `warning`（与改动前一致）**；值经 `RuntimeContext::logFfmpegLevel` 进入转码 argv；`info` 及以上保留 `Input #0` 输入流分析与每秒统计，**用于判断节目源状态**；预览图进程固定 `error`；非法值保存返回 422 `settings.invalid`，读盘非法值静默回落 `warning`。页面标签用「转码日志级别」（过 T4-50 技术栈断言），配置键/API 仍为 `log_ffmpeg_level`。**按频道单独设级别未实现**（当前只有全局运行设置）。
- **故障日志快照**：异常（非计划退出、spawn 失败、熔断、质量 critical、切源失败）时抓取当次实例日志**首 50 行 + 末 200 行**，连同原因/退出码写入 `incident_logs`；每频道保留 50 条或 30 天；UI 可展开首尾、下载完整日志，API `/channels/{name}/incidents`。敏感字段脱敏。
- 事件：启动、停止、失败、重启、切源、熔断、恢复、配置变更；可按频道/类型/时间过滤。
- 审计：控制动作记录操作者、时间、对象、结果。

### 3.10 监控与告警

- 复用 `shared/monitor`：采集 host CPU/load、内存、磁盘/inode、网络 rx/tx/错误/丢包、GPU（可选）、任务进程组资源。
- 规则引擎：默认规则 + `config/monitor.php` 阈值；告警状态持久化。
- 接口：`/health`、`/metrics`、`/alerts`、`/alert/check`；spug 定期轮询。
- 通知：由 spug 负责，本系统不实现短信/邮件/IM。

### 3.11 系统与诊断

- 转码能力：版本、协议、解复用器、复用器、编码器、滤镜、硬件加速；可刷新。
- **工具路径**：ffmpeg、ffprobe、tcpdump、tshark、ip 可配置并可检测（存在/可执行/版本）；ffmpeg/ffprobe 缺失阻断核心功能，其余缺失只禁用对应工具。
- **GPU 检测**：探测 NVIDIA/AMD/Intel/Apple/None（nvidia-smi/rocm-smi/vainfo/lspci + ffmpeg 交叉验证），输编码器与三态；结果缓存可重检；编码参数厂商下拉据此过滤。
- 运行设置：路径、端口、日志保留、采样间隔、并发上限、Token 轮换；**0.6.2 增 `segment_sweep_seconds`（默认 300 秒，0 关闭）与预览/雪碧图保留期（默认 6h，off/0 关闭）**。
- 诊断：supervisor 状态、SQLite 完整性/大小、孤儿进程、`doctor` 结果、诊断包导出。
- **服务托管与启停（0.6.2 未发版）**：安装默认不装系统服务（`--supervisor none`），装完用包内 `bin/start.sh`/`stop.sh`/`status.sh` 启停，结束提示这三个脚本；需要开机自启时安装时显式指定 `--supervisor systemd`（或 `systemd-user`/`auto`）。`start.sh` 优先使用安装时记录的 PHP 路径（`var/state/php-path`），启动前检查运行目录；存在服务单元时 `stop.sh`/`status.sh` 提示用服务命令；`upgrade.sh` 在没有服务单元时改用 `start.sh`/`stop.sh` 启停。
- **内存盘（0.6.2 未发版）**：系统页显示挂载点、容量、使用率与保护状态（正常/预警/清理/暂停）。
- 升级/回滚：`shared/install/upgrade.sh` 完成 `VACUUM INTO` 快照、配置/旧代码/manifest 备份、只替换 `bin/src/public/shared`（0.4.0 起含 `plugins`，回滚时备份/旧目录无 `plugins` 则移除，`a212fdb`）、迁移、冒烟、起服务与失败自动回滚；支持 `--rollback`/`--restore-channel`/`--check`/`--list-backups`；单频道可回滚。
- 版本号：`VERSION` 采用 SemVer（当前 **0.6.2 未发版**；0.1.0 首版、0.2.0 无授权版、0.3.0 授权版由 0.3.1 安装修复版取代、0.4.0 社区/商用双版本、0.5.0 标准版 + 插件包、0.5.1/0.5.2 安装与访问控制修复、0.5.3 verify 与站点注释修复、0.6.0 安装简化/系统页/P2 能力、0.6.1 三项限制与隔离恢复/发布语义/许可随包、0.6.2 安装默认不装 systemd/HLS 过期切片与快速起播/周期清理/tmpfs 保护），升级只允许递增，回滚按完整版本号恢复。
- **版本形态与分发**：**社区版（标准版）采用 Apache License 2.0，允许商业与非商业使用、修改、分发**；**商用版为闭源插件、按单独商业协议分发**；功能矩阵、构建产物、许可与分发口径以 [11-editions.md](11-editions.md) 为准；**0.6.0 已发布（2026-12-13，tag `v0.6.0`）**：社区版装完即用；商用插件包由私有仓另行分发、需激活后使用商用能力；`install-site.sh` 可选 `--manage-allow`/`--access-rules-file` 注入 `/admin*` 访问控制；同源升级/回滚同步刷新 `install/`；**0.5.3 及更早的已发布包仍按当时的 PolyForm Noncommercial 1.0.0 分发（不回溯）**；商用能力置灰已落地（`d28feb9`）。

### 3.12 兼容

- legacy tvlist：`#type hls/timeshift/streampush` 映射到 `transcode` 默认参数。
- legacy 插件：`LegacyPluginAdapter` 托管旧 start/stop/status；进程/日志/停止由运行时接管。
- 旧 API：按需提供 `/streams/op/api/*` 适配层（后续），不进入内核。

### 3.13 资源清理与临时存储

> **0.6.2 未发版**：本节涉及的 `storage.root`/`maxAge`、80/90/95 保护与暂停、落周期兜底/保留期清理规则为 0.6.2 未发版行为，发布前对外按 0.6.1 口径。

- 存储类型（0.6.2 未发版）：`disk` 或 `tmpfs`；tmpfs 必须设置 `storage.maxBytes>0`（否则保存 422）；新增 `storage.root`（默认派生 `<media>/<频道ID>`）与 `storage.maxAge`（off 默认 0）。
- 监控：`StorageGuard` 每 5s 检查使用率（**不检查 inode**），阈值 80/90/95%：≥80% 预警、≥90% 跨频道清理未引用旧切片到 88%、≥95% 按优先级暂停低优先级频道，回落后自动恢复；保护 playlist 引用的切片、最新切片、5s 内写入、`init.mp4`、雪碧图。
- 清理顺序：旧预览图 → 过期切片（不删当前 playlist 与最新切片）→ 旧日志/临时文件。
- **过期切片周期兜底（0.6.2 未发版）**：`segment_sweep_seconds` 默认 300 秒（0 关闭），启动先跑一次；只扫 HLS/DASH 输出；被 playlist/manifest 引用永不删；未引用且超过窗口才删；`init.mp4` 永不删；已停止频道的过期清单一并清；运行中不删清单；窗口 = `max(60, (list_size + delete_threshold) × segment_duration)` 秒。
- **预览与雪碧图保留期（0.6.2 未发版）**：`preview.retention` 默认 6h（off/0 关闭），只删过期图片（按 mtime），非图片/子目录/软链不动；雪碧图每个扩展名永远保留最新一份；并入同一周期任务、各自异常隔离。
- critical 仍不足：告警并按策略暂停低优先级频道；禁止写满内存盘。**准入**：可创建频道数 = `floor(挂载总量×90% / 单频道 maxBytes)`，创建超限 422，启动时暂停并说明原因。
- 日志：按大小轮转、按年龄清理；与转码重启解耦，清理失败写事件。
- 限制：不检查 inode；`/proc/mounts` 依赖 Linux；95% 暂停按 `maxBytes` 估算；保护只识别任务行。

### 3.14 兼容模式（旧版绿色界面，迁移用）

- 目的：便于从 old 迁移的用户沿用熟悉界面，只提供最小功能集；**不作为主要界面**，不承载新功能。
- 入口：新管理台底部「兼容模式（旧版界面）」→ `/admin/legacy`；复用新登录会话 + CSRF，不引入 old 的 `inc/auth.php`。
- 功能子集（只覆盖转码频道）：频道列表；新增/编辑（原始 tvlist 文本）；删除（归档）；单频道启停；全部启停；日志尾部。
- 不提供：快照画廊、分组、P2P/STUN/CDN、旧 `/streams/op/api/*`、**改密码页面**（老界面只英文提示回新界面修改）、旧版 Clean。
- 语义：旧 tvlist 可直接粘贴保存并启动；写操作经 `ControlClient` 走控制面，不直写库/tvlist；只读走 SQLite/tvlist；频道名与路径按新规则校验。
- 视觉：从 old 复制 `streams/op/html/images/style.css` 与 gif/jpg 到 `public/legacy/assets/`（只复制不修改 old）；子页面可简化，不要求与原系统逐像素一致。
- 验收：见 02-tasks.md T4-20/21/22。
- **落地状态（2026-12-07）**：已实现，提交 `41b9b1a`；实现方 Linux 端到端通过。

### 3.15 修改密码与密码重置

- **新界面修改密码**：入口在顶栏用户名下拉或系统页「账号」，路由 `GET|POST /admin/account/password`；表单为旧密码、新密码、确认新密码。
- 校验：服务端用 `AdminUserStore::verify` 校验旧密码；新密码与确认一致、长度 ≥ 8；失败统一提示「旧密码不正确」，不泄露其它细节。
- 写入：经控制面 action `user.passwd`（守护进程校验并写凭据文件、记审计）；成功后 `auth_version` 递增，当前会话失效，提示重新登录。
- **CLI 重置**：`bin/tvatask user:passwd [--stdin]`；守护进程未运行时也可直接写凭据文件，覆盖忘记密码场景。
- **登录页提示**：密码框旁「?」图标，点击显示重置命令 `bin/tvatask user:passwd`，不含任何口令。
- 兼容模式老界面不提供改密码，只放英文提示与返回新界面链接。
- 安全：明文口令不落盘、不写日志、不进 argv（用 `--stdin`/交互）；操作写审计。
- 验收：见 02-tasks.md T4-23。
- **落地状态（2026-12-07）**：已实现，提交 `41b9b1a`；需重启守护进程加载新 action `user.passwd`。

### 3.16 频道生成工具（配置期一次性）

- **网卡 UDP 捕获**：CLI/向导触发，由守护进程执行 `tcpdump` 抓指定时长；列出 UDP 会话（src/dst/port/包数），选一路后重组 TS、ffprobe 解析节目/流，生成输入 URL 草稿与建议频道名（优先 TS service_name）。
- **TS 解析与 PID 选择**：解析节目/PID/类型/编码/语言；建频道时可选视频/音频 PID，保存为 `inputs[].streams[]`；计划阶段把 PID 映射为流索引，映射不到报错。
- 依赖：`tcpdump` 必需，`tshark` 可选；缺 tshark 时降级为只列会话并明确提示。
- 安全：只在守护进程（root）执行，Web 只提交命令；带超时与输出上限；草稿默认停用，需预检后启用；临时抓包确认后清理。

### 3.17 运行期钩子（外挂脚本）

- 频道级 `hooks[]`：`phase`（pre_start/post_start/pre_stop/post_stop）、`script`、`args[]`、`timeout`、`fatal`。
- 只由 `transcoderd`/`Supervisor` 在启动/停止流程执行，HTTP/Web 不执行脚本；argv 直传，不经 shell。
- 典型用途：设置路由、mount 文件系统、准备目录/权限；与内置 `prepare` 分工，顺序 prepare → pre_start hooks。
- 安全：脚本限于 `config/hooks/`（或 `hooks.dir`），root 属主 0750，禁止路径穿越/符号链接逃逸；参数校验；执行记审计。
- 失败：fatal 阻止启动并写事件+日志快照；非 fatal 记警告；超时终止进程组（默认 10s）。
- 钩子写入计划与快照，变更触发滚动重启。

## 4. 关键流程

### 4.1 新建频道

1. 填写基本信息（频道名 + 自动生成的频道 ID）→ 输入（可直接填 URL、从网卡捕获或解析流选 PID）→ 编码参数 → 输出（选择参数）→ 执行/容错（含运行期钩子）。
2. 系统按输入映射与参数确定编码单元；仅在冲突或无法合并时提示原因。
3. 校验 + dry-run；查看转码单元、argv 与产物。
4. 保存（默认停用）→ 查看 diff。
5. 启用 → reconcile 拉起 → 状态 RUNNING → 预览验证。

### 4.2 编辑配置

1. 读取当前 tvlist 与计划摘要。
2. 表单修改或高级模式编辑原始文本。
3. 校验 + dry-run + diff；确认后原子写。
4. reconcile 仅重启变化的 role；事件记录配置变更。

### 4.3 故障切换

1. 健康探针失败达到阈值 → DEGRADED。
2. 按源池顺序探测下一个源；成功则切换并重启实例。
3. 写 `source.switch` 事件；抑制回切。
4. 全部源失败 → FAILED/QUARANTINED；触发告警。

### 4.4 告警处置

1. spug 轮询 `/alert/check` 发现非 200。
2. 管理员进入监控页查看 `/alerts` 明细与资源曲线。
3. 按提示处理（停频道、切源、清理磁盘、扩容）。
4. 告警恢复后状态自动 resolved；历史保留。

### 4.5 升级回滚

1. `upgrade.sh` 用 `VACUUM INTO` 快照状态库，备份配置、旧代码与 manifest。
2. 只替换 `bin/src/public/shared`（0.4.0 起含 `plugins`，回滚时备份/旧目录无 `plugins` 则移除；`config`/`var` 原地，包内 config 只补新增不覆盖）→ 迁移 → 冒烟 → 起服务。
3. 任一步失败自动回滚；`--rollback` 恢复上一版本，`--restore-channel` 单频道恢复，`--check`/`--list-backups` 供运维检查。

### 4.6 健康巡检与定期重启

1. `StallMonitor` 每秒计算各输出 stall：超过 3s 降级，超过 10s 触发切源/重启。
2. 每 10s 写健康样本，1 分钟聚合并提供 24h 曲线；指定频道按间隔执行深度质量检查。
3. 到达 `next_restart_at` 时触发 `restart.scheduled`，按正常停止/启动执行，不计失败、不触发熔断。
4. 计划重启、质量异常、stall 越限均写事件并触发告警。
5. 质量状态切换写入事件与聚合桶；异常退出/熔断时抓取 ffmpeg 日志首尾快照，供事后定位。

### 4.7 存储与日志清理

1. `StorageGuard` 每 5s 检查磁盘/tmpfs 使用率（**不检查 inode**）。
2. 80% 预警、90% 跨频道清理未引用旧切片到 88%、95% 优先按优先级暂停低优先级频道，回落后自动恢复。
3. 清理顺序：旧预览图 → 过期切片（保留当前 playlist 引用与最新切片、5s 内写入、`init.mp4`、雪碧图）→ 旧日志/临时文件。
4. 日志按大小轮转、按 7 天/500MB 清理；预览图按保留期（默认 6h）清理、雪碧图每扩展名保留最新一份；失败写事件。
5. 周期兜底：`cleanup.segments` 默认 300 秒一次（启动先跑一次），清理未被引用的过期切片与过期预览图；`segment_sweep_seconds=0` 只关切片兜底。

## 5. 功能与接口映射

| 功能 | CLI | HTTP |
|---|---|---|
| 列出/查看频道 | `tvatask status` | `GET /channels`、`/channels/{name}` |
| 计划预览 | `tvatask plan` | `GET /channels/{name}/plan` |
| 启动/停止/重启 | `tvatask start/stop/restart` | `POST /channels/{name}/actions/*` |
| 新建/编辑/删除 | `tvatask channel:*` | `POST/PUT/DELETE /channels` |
| 源控制 | `tvatask source:*` | `POST /channels/{name}/sources/*/actions/*` |
| 日志/事件 | `tvatask logs` | `GET /channels/{name}/logs`、`/events` |
| 健康/质量/预览 | `tvatask health/quality:check/preview:list` | `GET /channels/{name}/health`、`/quality`、`/previews` |
| 监控/告警 | `tvatask metrics/alerts` | `/metrics`、`/alerts`、`/alert/check` |
| 能力/诊断 | `tvatask capabilities/doctor` | 系统页 |

## 6. 安全与权限

- **管理台登录（2026-12-07 复核：已落地，代码存在）**：用户名 + 密码表单登录；凭据存 `var/state/admin-user.json`（`AdminUserStore`），密码以 BCRYPT 哈希保存，明文不落盘/不写日志；改密递增 `auth_version` 使旧会话失效。暂单用户，未来少量系统管理员。运行态未验证。
- **改密与重置**：新界面提供「验证旧密码后修改」（`/admin/account/password`，经控制面 `user.passwd`）；CLI `user:init` 初始化、`user:passwd` 重置；登录页「?」提示重置命令。已落地（`41b9b1a`），路径 2026-12-08 起统一迁 `/admin`。
- API 鉴权：`Authorization: Bearer <token>`；token 与登录口令分离，由 `TVA_API_TOKEN` 或 CLI 轮换。
- 会话 + CSRF + frampp IP 控制；写操作校验登录态或 token；危险操作二次确认。
- 频道名、路径、URL、参数严格校验；禁止路径穿越与 shell 注入。
- 日志脱敏；Token 可轮换；操作审计。
- **所有用户可见文字不提技术栈**：页面/页脚/登录/提示/错误/帮助/导出摘要不出现 PHP、SQLite、ffmpeg/ffprobe、Caddy/frampp、MySQL/Redis、nvidia-smi 等名称与版本，统一用中性词（服务端、数据存储、转码引擎、站点服务、GPU 工具）。错误页不回显堆栈、绝对路径、SQL、表名；HTTP 头移除 `X-Powered-By` 与带版本 `Server`。系统设置的工具路径/诊断为管理员配置例外。
- 状态说明：登录/改密已落地（`AdminUserStore`、`user:init`/`user:passwd`）；开发者内容收敛 T4-19 已落地（`84cbc0d`），T4-19b 残留（概览 digest/spec_hash）亦已清（`ba30608`）。见 02 进度快照。

## 7. 非功能

- 单机、少量频道（建议 ≤ 200）；列表分页，状态查询走索引。
- 采样开销 < 1% CPU；自动刷新 5 秒；页面隐藏暂停。
- SQLite WAL；单写者；备份/恢复有命令。
- x86_64 / aarch64 均可运行；root 运行。

## 8. 功能验收清单

> **现状说明（2026-12-06 校准）**：本清单为**目标验收基线**，勾选框全部留空表示「尚未按本清单逐条验收」，不代表全部未实现。
> 已具备代码证据或 Linux 真实验证的条目见 [02-tasks.md 进度快照](02-tasks.md#进度快照2026-12-06-校准) 与 [03-ui-design.md 第 9 节](03-ui-design.md#9-原型设计-vs-实现现状2026-12-06-校准)；本机 Windows 无 PHP，凡运行态验收标「未验证」。
> 后续每完成一项验收，回填勾选并在 02/03 对应表格写证据，禁止只勾选不写证据。

- [ ] 编码参数可新建/编辑/引用；GPU 策略按能力清单校验。
- [ ] 编码参数按 `name@N` 钉住版本；编辑生成新版本；切换版本只影响该频道。
- [ ] GPU 三态 `verified/detected/absent` 展示正确；`detected` 不可 force，`absent` 保存前报错。
- [ ] 水印支持多文件、轮换、随机位置；不同水印拆分转码单元；plan 可复现。
- [ ] 相同参数的多输出合并为一个转码单元；不同参数独立编码；dry-run 显示合并结果。
- [ ] 频道 CRUD、复制、导入导出可用。
- [ ] 多输入、多输出、ABR、执行模式可配置并 dry-run。
- [ ] 计划预检可 dry-run；fatal 失败阻断启动并给出字段/路径，非 fatal 有警告。
- [ ] 切源/编码器降级只做受限重写；不兼容时重新计划并记录事件。
- [ ] 配置保存携带 `if_digest`；不一致返回 409，可覆盖或重新加载。
- [ ] UI/CLI 写操作均经控制 socket；transcoderd 停止时返回 503，不出现双写。
- [ ] 状态同时展示 desired 与 observed；保存后等待 reconcile 到 RUNNING。
- [ ] HLS 重启/切源后 MEDIA-SEQUENCE 连续，ENDLIST 状态正确，播放器不中断。
- [ ] 源探测按协议分派且受预算约束；切源有确认窗口、回切抑制与完整事件。
- [ ] supervisor 租约保证唯一写者；三级并发上限与排队生效。
- [ ] HLS/DASH 支持 frampp 子路径与独立端口发布；URL 可预览、可清理。
- [ ] 频道显示 stall 与 24 小时健康曲线；断流/冻帧判定符合阈值。
- [ ] 可开启/关闭定期重启，频道可覆盖；计划重启不计失败、不触发熔断。
- [ ] 指定频道可执行深度质量检查，结果可查并可告警。
- [ ] 预览图可按间隔生成、按保留期清理，尺寸/格式可配。
- [ ] tmpfs 输出有配额与热清理；使用率超阈值先清理、再告警/暂停。
- [ ] 日志按大小/年龄清理，最近 ffmpeg 日志可在 UI 查看。
- [ ] caddy-access 的 IP/CIDR allow/deny 生效；规则失败可回滚。
- [ ] 启停/重启/切源/熔断可用且状态可对账。
- [ ] 日志/事件/审计可查。
- [ ] 监控指标含网络；告警规则可触发/恢复；spug 轮询成功。
- [ ] P2 能力开关化且默认关闭（0.6.1）：fMP4、按需转码、响度归一化、缩略图/雪碧图、源预检、multi-pass 已落地；**LL-HLS 未实现**（明确报不支持）、按客户端能力选档未实现；multi-pass/雪碧图周期刷新/按需冷启动属 0.6.1 已发布能力。
- [ ] 升级/回滚与故障演练通过。
- [ ] 正式页面不含开发者内容（argv/plan JSON/digest 原文/内部路径）；未实现功能按 03 第 6.1 节隐藏或置灰，禁止可点无反应与假数据。
- [ ] 兼容模式可从新 UI 进入，列表/启停/新增编辑/删除/日志可用；旧 tvlist 可粘贴保存并启动；写操作走控制面；未修改 `../old`。
- [ ] 新界面可验证旧密码后修改密码，成功后旧会话失效；登录页「?」展示 CLI 重置命令；CLI 重置可用。
- [ ] 频道列表显示质量徽标与 HLS `lag/factor`；`≥1×/2×/3×` 分别 warn/bad/critical，恢复滞后生效；`unknown` 不误报；多种输出类型各有对应指标。
- [ ] 质量历史可按 24h/7d/30d/90d 查看；状态切换、重启、切源有标记，点击可定位事件与故障日志；断档显示 `no data`。
- [ ] 每次异常都有 ffmpeg 日志首尾快照（首 50/末 200 行），可展开与下载；完整日志按 7 天/500MB 轮转；无明文敏感信息。
- [ ] 一级页面无实现术语（SQLite/控制面/reconcile/if_digest/digest）；状态文案无“操作员”等无意义限定；错误提示含原因与下一步。
- [ ] 频道有独立 ID（4–12 位 `[a-z0-9]`，默认 8）；中文/符号名可生成且唯一；改名不改 ID；发布 URL 只含 ID，不含中文/符号/空格。
- [ ] 输入 URL 自动识别协议；下拉选协议只改 scheme；协议高级参数（-re/rtsp_transport/缓存/超时等）可配并生效。
- [ ] 多输入可指定视频/音频角色；无主备时顺序重试按 ordinal 逐个尝试。
- [ ] 输出名自动 `main`/`second` 可改；目标随类型；HLS ABR 主输出+子档关系正确；图片序列输出可生成预览图。
- [ ] 插件类型 `hls` 可用极简模式三步建频道，切回高级模式配置不丢。
- [x] 加密流已登记为下一步计划（P2·待讨论），本版不实现。
- [ ] 可从网卡抓 UDP 并生成频道草稿；TS 解析可选 PID 并保存生效；缺 tshark 时明确降级。
- [ ] 运行期钩子由 supervisor 执行（Web 不执行）；fatal 失败阻止启动；脚本路径越界被拒绝；超时终止。
- [ ] 频道生成工具与钩子都不在 Web 进程执行，操作有审计与超时。
- [ ] 编码参数厂商显示友好名、编码器可下拉；preset/profile/level/GOP 可配并生效。
- [ ] 水印支持图片+文字多条组合；缺字体/图片在保存前报错。
- [ ] 切换版本可选「全部频道」，一次切换所有引用该参数的频道/输出，结果逐条可见。
- [ ] 服务访问状态由真实探针判定（不以频道运行推断）；caddy-access 接入后 apply/回滚生效；未通过不得正式发布。
- [ ] 管理面全部在 `/admin` 下；根路径/`/live` 只提供媒体，不进入管理台；`admin` 等保留名不能做流 ID。
- [ ] 根路径兼容（`/<id>/playlist.m3u8`，ABR 才 `master.m3u8`）与 `/live/<id>.m3u8` 两种发布可用。
- [ ] 发布根可指向 `/dev/shm` tmpfs，按容量限制频道数；满时拒绝新发布/暂停低优先级。
- [ ] 访问策略可管理；测试先选流/管理策略域，只输 IP，按当前策略返回结果。
- [ ] 专用流端口只提供流并拒绝 `/admin*`；管理端口 `/admin` 不受流策略影响。
- [ ] 流访问与管理访问两套策略独立；管理默认仅内网、可设 public 且仍需登录。
- [ ] 系统可配置并检测 ffmpeg/ffprobe/tcpdump/tshark/ip 路径；ffmpeg/ffprobe 缺失阻断核心功能。
- [ ] GPU 检测识别厂商与编码器；编码参数厂商下拉只出现检测到的显卡。
- [ ] 界面与响应头不暴露 PHP/SQLite/ffmpeg/版本；错误页不回显堆栈与路径。
