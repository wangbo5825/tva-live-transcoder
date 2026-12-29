# 11 版本与许可：标准版 + 商用插件

> 状态：**1.0.2 已发布（2026-12-29，tag `v1.0.2`）**——标准版 `live-transcoder-1.0.2-linux-x86_64.tar.gz`，**458,929 字节**，**146 条目 / 125 文件 / 21 目录**，sha256 `aa3c469aac3589449d0b7ac80ae65d71b008e364d200b38a2c0feee1cb00780a`，`VERSION=1.0.2`、`MANIFEST version: 1.0.2` / `edition: standard`；**移除社区版插件管理 UI（侧栏「插件」菜单与 `/admin/plugins`，扩展机制保留）**，系统页版本卡改为中性版本信息（移除 edition 与「无需额外插件解锁」）；**分工口径**：社区版包含全部直播流管理功能，商用版仅保留授权管理、集群管理（多服务器）与更多模块集成；测试口径见 `CHANGELOG.md` [1.0.2]（QA W18：1314 passed / 13 failed，均为已知环境项；待带 /dev/shm 与正常 rename 环境复跑确认全绿）。
>
> **1.0.1 已发布历史（2026-12-29，tag `v1.0.1`）**——标准版 `live-transcoder-1.0.1-linux-x86_64.tar.gz`，460,208 字节 / 146 条目 / 125 文件 / 21 目录，sha256 `084c6a9a40dc44b71d06363c0f2c7d692fbf3d1499583c3a8b64b365f0362aea`，`VERSION=1.0.1`、`MANIFEST version: 1.0.1 / edition: standard`；**移除社区核心商用能力置灰（核心能力全部开放）**；测试口径见 `CHANGELOG.md` [1.0.1]（本机沙箱 1313 passed / 9 failed，均为已知环境项；待带 /dev/shm 与正常 rename 的环境复跑确认全绿）。**已发布历史**：1.0.0（2026-12-29，tag `v1.0.0`，`live-transcoder-1.0.0-linux-x86_64.tar.gz`，463,851 字节 / 148 条目 / 127 文件，sha256 `0f1fd679ef3299c76c7fd1789e1e56860184ecc5ce58627eb55b763701d39532`，`VERSION=1.0.0`、`MANIFEST edition: standard`）已含服务访问 4 标签/多行 ACL、访问控制与默认发布静态根、双管理端口、主机曲线等，但**仍含商用能力置灰**（测试口径 1297 passed / 12 failed 为历史）。以下 0.7.0 及更早内容为历史：**0.7.0 已发布（2026-12-20，tag `v0.7.0`）**——标准版 `live-transcoder-0.7.0-linux-x86_64.tar.gz`，`393,697 字节 / 141 条目 / sha256 3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`；`MANIFEST` `edition: standard`、`files: 119`（实际 120 个文件，含 MANIFEST 之后生成的 INSTALL.md）；包内含 `LICENSE`（sha256 `a254def42cf676c65ff954665ad7eb8cba3002a1f77558ac6cac088b708bfe79`）/`NOTICE`（sha256 `8e4c923ffb3d06b6abc40c62b829b71f0cc3a186aa7545fd8dfdbebe7131bbbc`），无 `plugins/`、`maintain/`、`*.pem`/`*.key`/`*.tpkg`，`bin/` 8 个文件 755，包内 VERSION 0.7.0；发版验收（WSL 独立前缀/站点端口 18795–18798，未动共享 8080/18100 与社区服务器）：全新安装 0.7.0 `PASS=7 WARN=1 FAIL=0`、`verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`，`--run-as` 非 root 新装 verify 8/0/0，0.6.3→0.7.0 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 WARN=0 FAIL=0`、再升级通过；R1 修复 `58fd17a`（`--run-as` 非 root 下 root 启停自动降权、status/stop 区分 EPERM/ESRCH），W114 用新包 `3ec0c508…` 复验通过；测试 core **1201**（WSL 默认用户）、root **1212**（含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例，提交 `58fd17a`），`/usr/local/php84/bin/php` 实跑，`node --check` 通过。0.7.0 包含 **A 批**（T4-85/86/89/90/91，`a245f77`，WSL core 987 / root 991；0.7.0 前中间态，下同）、**B 批**（T4-80~T4-84，`2fef0f9`，WSL core 1024 / root 1028）、**C 批**（T4-87/T4-88/T4-98，`b373412`/`6726dbf`/`d6814de`/`a67586a` + W92 修复 + W103/W104 修复 `bd4481e`，T4-88/T4-98 **已验证（真实站点，W105，2026-12-20，干净 worktree `bd4481e` + 独立真实站点 18791/18792）**）、**D 批**（T4-77 `e1b1411` / T4-78 `b4aa621` / T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`），含 D1 只读展示凭据脱敏修复 `b47f17d` 与真实浏览器点击走查）、`b81eb2e` 的 `bin/` 可执行位；A/B/C/D 均包含在 0.7.0 包内。**上一版 0.6.3（2026-12-17，tag `v0.6.3`，`live-transcoder-0.6.3-linux-x86_64.tar.gz`，307,669 字节 / 134 条目 / sha256 4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`，`MANIFEST edition: standard`、`files: 112`，core **947**）已被 0.7.0 取代，包事实作为历史保留**；0.6.3 修复 0.6.2 控制台按钮全部失效（`7593bf0`）。0.6.2（tag `v0.6.2`，307,581 字节/134 条目/core 944、root 947，发版验收 24/24 项）及更早包/tag 冻结。**未实现**：LL-HLS（ffmpeg 8.0.1 无低延迟参数）、按客户端能力选档（依赖多档输出，ABR 属商用插件，一期不做）、外部进程可见性（T4-92~T4-94）、夜间重启与质量监控（T4-95~T4-97）；**已发布批次的限制**：`storage.tmpfs.serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 仅 config/env 可改、运行设置页编辑未实现，旧频道级 `storage.type=tmpfs` 沿用 0.6.2 目录/校验；旧 `publish.mode=dedicated-port` 不自动转新 `publish.port`；旧频道无 `pathMode` 不迁移；`storageMode:"disk"` 回退 custom；`service_access` 只覆盖 HLS/DASH；旧 per-entry 发布不更新 `mapping_state`。**保留限制**：multi-pass 默认关闭且仅文件型单输出、雪碧图 `sprite.refresh` 无间隔下限、按需首请求 404、`systemd-user` 未真机；**0.6.2 新增限制**：tmpfs 不检查 inode、依赖 Linux `/proc/mounts`、95% 暂停按 `maxBytes` 估算、保护只识别任务行、`hls.initTime` 生效时去掉 `append_list`。**版本状态与测试数以 `CHANGELOG.md` 和发布说明为准**。
> **分发形态**：公开仓只发**标准版**；**社区版包含全部直播流管理功能**（1.0.1 起核心能力全部开放）；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成（插件实现、版本与校验值不在公开文档）。标准版不含授权门禁，装完即用。
> 许可模式：**社区版（标准版）Apache License 2.0，可商用** + **商用插件（授权管理、集群管理与更多模块集成）按单独商业协议分发**。
> 本文件是**版本差异的唯一准据**；其它文档只引用，不重复细节。

---

## 1. 许可

> **许可变更（0.6.0）**：自 0.6.0 起**社区版（标准版）改为 Apache License 2.0**；**0.5.3 及更早的已发布包仍按当时的 PolyForm Noncommercial 1.0.0 分发**——许可变更不回溯，历史包不重新授权。

### 1.1 社区版（标准版，Apache 2.0）

- 许可：**Apache License, Version 2.0**，SPDX 标识 `Apache-2.0`；版权方**北京雅视互动科技有限公司**；许可文本见仓库根 `LICENSE`，归属声明与第三方组件许可见 `NOTICE`。
- 允许：**商业与非商业**的使用、修改、分发（含商用部署与对外提供服务），保留 `LICENSE` 与 `NOTICE` 声明即可，**不强制公开衍生源码**。
- 附条件（Apache 2.0 §4）：随分发保留版权、许可与 `NOTICE`；修改过的文件需注明变更；不得以商标暗示官方背书（见 1.3）。
- 专利：Apache 2.0 §3 授予贡献者专利许可，并含专利诉讼终止条款。
- 无担保：按 “AS IS” 提供，不承诺适销性、特定用途适用性与无侵权（§7）。
- 再分发：允许以不同名称再分发，但不得暗示由版权方背书。

### 1.2 商用版（闭源插件，单独商业协议）

商用插件按单独商业协议分发（以合同为准）。**社区版包含全部直播流管理功能**（1.0.1 起核心转码/发布/管理能力全部开放）；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成，不再承担直播流管理功能门禁。

- **授权管理**：设备指纹、离线授权、激活与门禁（私有仓实现）；
- **集群管理**：多服务器部署与管理（私有仓，按合同提供）；
- **更多模块集成**：其他业务模块/插件按合同集成（私有仓）；
- **闭源修改权**：可修改并闭源，不承担公开衍生源码义务；
- **支持与升级**：合同期内的插件版本升级与支持渠道；
- **建议 30 天生产试用**：试用不靠代码内写死的宽限期，而由签发端发一张带到期时间的授权（签发、格式与校验见私有仓商用文档）。

商用授权联系见 `README`。

### 1.3 贡献、商标与担保

- **外部贡献**：按 **CLA**（含 DCO `Signed-off-by`）提交；贡献者明确授权项目方以社区（Apache 2.0）/商用（闭源）双许可分发其贡献。未满足者不接受合入。
- **商标**：Apache 2.0 **不授予**商标、名称、Logo 使用权（“TVATA” 及标识属北京雅视互动科技有限公司）；商用宣传需另行书面许可。
- **担保**：社区版按 Apache 2.0 §7 无担保；商用版支持范围以合同为准。

## 2. 版本矩阵

**状态口径**：

- **已实现**：代码在公开仓已落地并验证到文档所述程度。
- **部分实现**：主体已落地，但仍有明确缺口（表中注明）。
- **待实现**：代码尚未落地。
- **商用插件**：仅保留授权管理、集群管理（多服务器）与更多模块集成；社区版包含全部直播流管理功能，核心能力在公开仓全部开放（1.0.1 起，不再有置灰，见第 5 节）。

### 2.1 标准版（公开仓）

| 能力 | 任务/证据 | 状态 |
|---|---|---|
| 任务运行时（Planner/Supervisor/租约/fencing/reconcile/自愈） | T1-01~T1-14（`M1` 已落地） | 已实现 |
| 定期重启、GOP 跟随切片、启动依赖门控 | T1-13、T2-25（已落地） | 已实现 |
| 控制面与 CLI（`tvatask`、控制 socket） | T1-09~T1-12（已落地） | 已实现 |
| SQLite/WAL/迁移 | T1-04（已落地） | 已实现 |
| 插件框架（内置 transcode；扩展点见 T6-05） | T1-08、T2-01；`cbb3385` 骨架、`dda4fd7` 未注册路径 404；1.0.1 移除能力目录 | 已实现 |
| 单码率 CPU HLS | T2-01~T2-07、T4-35（`3b24b9b` 单码率 `playlist.m3u8`） | 已实现 |
| image2 图片序列输出 | T4-35（`0d533bb`）、T4-56（`c6cdf0e`） | 已实现 |
| 编码参数编辑器（preset/profile/GOP/码控/响度） | T4-40（`2c32eeb`） | 已实现 |
| 静态文字水印 | T4-41（`2c32eeb`，文字部分） | 已实现 |
| 标准 HLS 发布映射 | T4-45（`7f7f65b` 最小 `/live/<id>/`；0.6.1 `9af1a53`） | 已实现（最小映射）：**发布是独立步骤、默认不自动发布**；未发布入口标 `unpublished`、`errors=0`，`/live` 404 属预期。**1.0.0：访问控制（流/管理 allow/deny）与默认发布静态根视图属核心能力；独立流端口 `publish.port` 与证书管理已移除，固定 18100 HTTP / 18443 HTTPS 双管理端口** |
| 频道 CRUD、日志、配置 | T4-03/04/13/14（已落地） | 已实现 |
| 登录/改密/API token | T4-16/17/23/50b（已落地） | 已实现 |
| 频道 ID | T4-31（`30b894f` + B 档 `254017b`） | 已实现（B 档）：创建可指定、创建即落库、不可变、`#id` 仅备注；**C 档（改名/旧 ID 历史）未实现** |
| 运行设置：转码日志级别 | T4-76（`3dc8296`） | 已实现：五档、默认 `warning`、非法值 422/读盘回落 |
| 运行输出（完整命令 / 完整输出 / 输出记录设置 / 退出原因；2026-12-18 调整） | T4-77/T4-78/T4-79 已发布（0.7.0，`e1b1411`/`b4aa621`；T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`）） | 后端：trace 最高/默认 info、`log_ffmpeg_full` 默认开、频道级覆盖、原样全量输出（不传 `-hide_banner`/`-nostats`）、`task_runs` 记录 argv/exit_reason/log_level/log_full、脱敏 `.cmd`、runs/run 详情/分块日志/exit-summary/完整输出 API、日志保留规则（提交时 WSL 1144 / root 1148）；UI：高级模式「运行输出」tab、完整命令/完整输出查看下载、输出记录设置（最大程度记录/恢复继承）、异常退出原因面板、运行实例/日志/事件快捷入口、系统页 trace 与「保存完整输出」开关（提交时 WSL 1168 / root 1172；W105 真实页面冒烟通过；**W109 真实站点 + 无头 Edge 159 真实浏览器点击走查通过**）；D1 只读展示凭据统一脱敏（`b47f17d`，可编辑表单与后端 API 语义不变）；0.7.0 最终发布（`58fd17a`，R1 修复）1201 / root 1212（发布准备 `11e4a02` 与 `b47f17d` 时点 1197 / root 1201）。**T4-79 已验证（真实站点，W109）** |
| 外部进程可见性与预期核对（高级模式；2026-12-18 新增） | T4-92~T4-94（规划） | 未实现（待排期）：频道详情「进程」tab 显示当前涉及的全部外部进程（应有转码/运行/应有未运行/意外残留/按需短进程，PID/启动时间/脱敏命令/原因）；系统页「外部进程」总览显示应有但未运行的转码进程与意外残留；核验开关/间隔；数据与口径见 01 §3.17，界面见 03 §5.4.2/§5.8.2，行为见 04 §3.9.1 |
| 夜间通用重启与频道质量监控（2026-12-18 调整） | T4-95~T4-97（规划） | 未实现（待排期）：全局夜间重启默认开（04:00、错峰 30m）对运行中频道滚动重启；频道可覆盖继承/关闭/自定义 1–24h 间隔；频道可选质量监控（默认关；新增切片大小变化、日志丢包/损坏检测）；质量触发重启默认仅告警、可显式开启（连续 2 次 warn 或 bad、冷却 30m）；见 01 §3.15/§2.7.11、03 §5.4.3、04 §4.6、14 文档 |
| 内存优先 HLS/DASH 输出（输出存储 / tmpfs 探测与初始化 / 更严清理 / HLS 选项） | T4-80~T4-84（`2fef0f9`，0.7.0 已发布） | 已发布（0.7.0）：`outputs[].storage.mode=memory\|disk`（新配置有推荐 tmpfs 时默认 memory，旧配置未写=disk，频道级 `storage.type=tmpfs` 兼容映射）；tmpfs 探测与服务目录初始化/重建/清理；内存要求 maxBytes>0 且 ≤80% 可用，422 `storage.tmpfs.*`；`preview.path` 默认磁盘、tmpfs 预览 retention ≤30m；内存 `deleteThreshold` 默认 1、15s 兜底/1s 热检查、停止清空；`hls.flags` 默认 `temp_file`+`independent_segments`、可选 `program_date_time`、拒绝项 422；系统页探测卡与 `GET/POST /api/v1/system/tmpfs*`、doctor；测试 WSL 1024 / root 1028。限制：serviceRoot 等仅 config/env 可改、运行设置页编辑未实现；旧频道级映射沿用 0.6.2 目录/校验 |
| 频道快速配置/高级配置分层与描述字段（简单模式入口） | T4-85~T4-86（`a245f77`，0.7.0 已发布） | 已发布（0.7.0）：新建默认仅填 5 项并自动补默认，可展开高级配置带入已填项；`#description` 仅展示、不改摘要、不触发重启；`PATCH /api/v1/channels/{name}/basic` 带 `if_digest`、只改基础字段不重置高级配置；快速创建输出存储内存盘优先已随 B 批 T4-81 发布（0.7.0，`2fef0f9`：有推荐 tmpfs 时默认 memory，否则磁盘）；界面见 03 §5.3.1/§5.3.2，设计见 01 §2.6.4 |
| 服务访问缺省路径与存储根映射（根 URL / 额外前缀 / 内存盘根；默认输出跟随服务访问 + 目录归属/类型提示） | T4-87~T4-88、T4-98（0.7.0 已发布；**已验证（真实站点，W105，2026-12-20，`bd4481e`）**；提交 `b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`） | **已验证（真实站点，W105）**：`publish.defaultPath/root/aliases`；旧模式与旧 `/live` 兼容；`pathMode=follow|custom`，默认输出跟随服务访问缺省根；`service_access` 含 `followsDefault/inServiceRoot/prefix/root/rootType/exposed/url/effectiveMaxBytes/derivedMaxBytes`；高级配置/编辑显示目录归属与类型（服务访问子目录/缺省或额外前缀/内存盘或磁盘/自定义目录用户管理不暴露）；follow 内存根缺 `maxBytes` 运行时派生默认配额（不写回 tvlist）；发布状态 `mapping_state` 三态提示；`POST /api/v1/publish/path-check`；W105 在干净 worktree `bd4481e` 打临时包 + 独立真实 FrankenPHP 站点 18791/18792 复测，R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 与页面走查通过；0.7.0 前中间态 `bd4481e` 1181 / root 1185（0.7.0 最终发布 `58fd17a` 1201 / root 1212；发布准备 `11e4a02` 1197 / root 1201）。**0.7.0 曾含 `publish.port` 专用流端口，1.0.0 已移除**（见 CHANGELOG 1.0.0）；**限制（0.7.0）**：旧 `publish.mode=dedicated-port` 不自动转新映射；旧频道无 pathMode 不迁移；`service_access` 只覆盖 HLS/DASH；0.7.0 下旧 per-entry 发布不更新 mapping_state。**1.0.0 核心口径**：流/管理两类全局 IP allow/deny 列表、默认发布静态根视图属核心能力；无独立流端口、无证书管理（证书由管理员维护，默认自签） |
| 简单服务模式/高级模式与频道详情基本视图（切片/缓存/更新/更新历史） | T4-89~T4-91（`a245f77`，0.7.0 已发布） | 已发布（0.7.0）：默认简单模式仅改界面呈现（偏好存浏览器），列表基础列、5 项新建、详情基本视图；高级模式恢复完整列/表单/11 标签页；详情按 切片情况 → 缓存大小 → 更新情况 → 更新历史记录 展示，新增 `stream_update_history`（24h/500 条）与 `service-summary`、`update-history` 接口；运行输出 T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109），简单模式经「高级信息」可达「运行输出」与原日志/运行实例页；WSL core 987 / root 991（Chief 实跑） |
| fMP4 输出 | T6-01（`b443f0e`） | 已实现（已验证）：`hls.segmentType=fmp4` 开关化、默认仍 TS；**LL-HLS 未实现** |
| 按需转码 | T6-02（`7d45184` + 冷启动 `1189f4c`） | 已实现（已验证）：无请求不占编码。**0.6.1 起**：空闲停止清理输出根下 playlist/切片（不递归，保留 `preview/` 与雪碧图）、手动停止不清；空闲期请求 → 404，经访问日志唤醒，2–4 秒后重试 → 200 且 `EXT-X-MEDIA-SEQUENCE` 全新。限制：首请求 404 需播放器重试、`503+Retry-After` 未做、依赖访问日志可读；**按客户端能力选档未实现** |
| 响度归一化 | T6-03（`b443f0e`） | 已实现（已验证）：`audio.loudness=off/ebu/dialnorm` |
| multi-pass | T6-03（`b443f0e` + 收敛修复 `1189f4c`） | **已实现（0.6.1 起）**：根因（pass1 `-an` 使两遍输出流集合不同 → 帧数差 1–2 → mbtree 统计不足、退出码 187）已修复；同一素材连续 20 次全过。默认关闭、**仅文件型单输出**，直播/多输出 422 拒绝。0.6.0 已发布包仍为旧行为 |
| 缩略图/雪碧图、源预检 ffprobe | T6-04（`3df2cde` + 周期刷新 `1189f4c`） | 已实现（已验证）：缩略图/雪碧图产物可生成，源预检不匹配直接失败。**0.6.1 起**：`sprite.refresh`（`off` 默认 / `60s` / `5m`）周期刷新，同频道最多一个批处理、失败走原退避且不判 DEGRADED。限制：间隔无下限保护、管理台暂无入口、损坏帧跳过 |
| 一键安装（零参数）、可选托管与直接启停 | T6-16（`7c3593f`/`d092269`）、T6-17（`4af6d25`） | 已实现（已验证）：WSL 干净前缀 `PASS=8 FAIL=0`、unit 开机自启、停机后立即可重启；`systemd-user` 缺真机 |
| 系统页 5.8（工具路径/诊断/转码能力/GPU 卡） | T4-48/19/49（`797172e`/`42f82a9`/`e77bb5b`/`b2038a1`） | 已实现（验证范围见 02 对应任务行） |
| shared 安装脚本多子系统支持 | `097342a`、`a508882` | 已实现：install/upgrade 按子系统解析（供录制子系统复用该安装体系） |
| 安装包许可与归属文件（`LICENSE`/`NOTICE`） | T6-21（`0bce15a`） | 已实现（已验证，0.6.1 已发布随包）；0.6.0 已发布包按负责人决定不重做 |
| 测试信号与本地文件源 | T4-24/25（`c090973`） | 已实现 |
| `/health`、`/metrics`、`/alert/check` | T5-04、T4-68（`bf457de`） | 已实现（不含授权字段；该字段属商用插件） |
| 基础质量显示（质量列/健康卡） | T4-27（`793f952`） | 已实现 |
| 主机资源采集 | `HostSampler` 进 `/metrics` | 部分实现：无历史采样/图表（`shared/monitor` 未引入） |
| 安装/升级/回滚/`doctor`/`verify` | T4-08/09/73（0.3.1 `8964c7d`）；0.6.1 起 `LICENSE`/`NOTICE` 随包并由安装器部署（`e7455e4`）；**0.6.2 已发布：`install.sh --supervisor` 默认 `none`（`0dcda6e`）** | 已实现 |
| 数据保留 | T4-60（`43ae6a2`）；T6-07 `d28feb9` | 已实现：标准版事件 7 天；质量样本 7 天；健康样本 3 天（原设计） |
| 频道数 | 不设上限 | 已实现（标准版无频道上限，不限频道） |
| 并发 | 不单独限制，跟随频道数 | 已实现（无独立并发限制） |

### 2.2 商用插件（私有仓，另行分发）

> 社区版包含全部直播流管理功能（1.0.1 起核心转码/发布/管理能力全部开放）；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成，实现细节、安装包与校验值不在公开文档。

| 能力 | 状态 |
|---|---|
| 授权管理（设备指纹、离线授权、激活与门禁） | 私有仓保留 |
| 集群管理（多服务器） | 商用版范围（私有仓，按合同提供） |
| 更多模块集成（其他业务模块/插件） | 商用版范围（私有仓，按合同提供） |
| GPU 硬编、ABR 多码率、多输入、图片/动态水印、运行期钩子、质量历史与快照、批量操作、兼容模式等 | **1.0.1 起社区版全部开放**，不再由商用插件提供，也不再置灰 |
| 访问控制（流/管理 IP allow/deny）与默认发布静态根 | **1.0.0 起属核心能力**（社区版） |
| 独立流端口 `publish.port`、服务访问证书管理 | 1.0.0 已移除（证书由管理员维护、默认自签；固定 18100 HTTP / 18443 HTTPS 双管理端口） |
| 加密流（HLS AES-128/CENC/DRM）、RBAC、HA | 未实现（后续规划；不属于当前商用版范围） |

> 插件与标准版共用同一套数据：配置（tvlist）、状态库 schema、发布目录布局保持一致。
> **频道数不区分版本**：标准版不限频道；商用授权里的频道上限只是许可元数据，默认不限，不再用频道数区分免费/付费。

## 3. 分发与构建

### 3.1 仓库与产物

- **公开仓库 `tva-live-transcoder`**：只放**标准版**（运行时、控制面、Web、单码率 CPU HLS、安装脚本、许可与文档），GitHub 发布。**完全不含授权代码与商用实现**，也不得出现任何商用插件代码或商用构建脚本——构建期“排除”不能替代私有仓库，因为 `git clone` 就能拿到全部历史。
- **私有仓库（商用插件）**：以 **git submodule** 引用公开仓库的 release tag（`core@<tag>`）；内含商用插件实现、授权与签发工具、离线密钥、插件与商用整包构建脚本。客户只拿标准版包与按客户发放的商用插件包，不给仓库权限。
- **构建**：标准版由公开仓库 CI 出包；商用插件按插件版本单独构建；商用整包 = 标准版 + 预装插件（便利交付）。商用插件声明所需标准版最低版本，版本不匹配拒绝安装。

**公开产物**：

- **标准版**：`live-transcoder-<ver>-linux-x86_64.tar.gz`（0.5.0 起不再以 `-community` 作为对外名；0.4.0 已发布的 `-community` 包保留名称）。
- **商用插件包与商用整包**：由私有仓构建与分发，公开文档不记录包名、大小与校验值。

**当前 1.0.2 产物（已发布，2026-12-29，tag `v1.0.2`）**：

- 标准版：`live-transcoder-1.0.2-linux-x86_64.tar.gz`，**458,929 字节 / 146 条目 / 125 文件 / 21 目录**，sha256 `aa3c469aac3589449d0b7ac80ae65d71b008e364d200b38a2c0feee1cb00780a`，`VERSION=1.0.2`、`MANIFEST version: 1.0.2 / edition: standard`（MANIFEST 记录 files 124；实际 125 个文件，含 MANIFEST 之后生成的 INSTALL.md）；`bin/` 8 个文件 0755；无 `plugins/`、`maintain/`、`*.pem`/`*.key`/`*.tpkg`。
- 1.0.2 在 1.0.1 基础上移除社区版管理台插件管理 UI（侧栏「插件」菜单、`/admin/plugins` 页面、`/plugins/install` 与 `/plugins/remove` 路由；插件扩展机制与插件注册页面保留），系统页版本卡改为中性版本信息，并更新社区/商用分工口径；其余功能与限制同 1.0.1。测试口径见 `CHANGELOG.md` `[1.0.2]`（本机沙箱，均已知环境项；待带 `/dev/shm` 与正常 rename 的环境复跑确认全绿）。

**上一版 1.0.1 产物（已发布，2026-12-29，tag `v1.0.1`）**：

- 标准版：`live-transcoder-1.0.1-linux-x86_64.tar.gz`，**460,208 字节 / 146 条目 / 125 文件 / 21 目录**，sha256 `084c6a9a40dc44b71d06363c0f2c7d692fbf3d1499583c3a8b64b365f0362aea`，`VERSION=1.0.1`、`MANIFEST version: 1.0.1 / edition: standard`（MANIFEST 记录 files 124；实际 125 个文件，含 MANIFEST 之后生成的 INSTALL.md）；`bin/` 8 个文件 0755；无 `plugins/`、`maintain/`、`*.pem`/`*.key`/`*.tpkg`。
- 1.0.1 在 1.0.0 基础上仅移除社区核心商用能力置灰（能力目录、Provider 接口、页面 `data-caps`/`data-cap`、JS 锁定与 `cap-*` 样式）；GPU/ABR/多输入/图片与动态水印/hooks/质量历史/批量/兼容模式等核心能力全部开放；其余功能与限制同 1.0.0（含 1.0.0 已移除 `publish.port` 与证书管理、固定 18100/18443 双管理端口、访问控制与默认发布静态根）。测试口径见 `CHANGELOG.md` `[1.0.1]`（本机沙箱 1313 passed / 9 failed，均为已知环境项；待带 `/dev/shm` 与正常 rename 的环境复跑确认全绿）。

**上一版 1.0.0 产物（已发布，2026-12-29，tag `v1.0.0`；仍含商用能力置灰）**：

- 标准版：`live-transcoder-1.0.0-linux-x86_64.tar.gz`，**463,851 字节 / 148 条目 / 127 文件**，sha256 `0f1fd679ef3299c76c7fd1789e1e56860184ecc5ce58627eb55b763701d39532`，`VERSION=1.0.0`、`MANIFEST version: 1.0.0 / edition: standard`。
- 内容：服务访问 4 标签 + 多行 ACL、访问控制与默认发布静态根、固定 18100/18443 双管理端口、移除 `publish.port` 与页面证书管理、总览主机资源曲线、新建频道默认启用/启动/自动发布；**仍含商用能力置灰**。功能与限制以 `CHANGELOG.md` `[1.0.0]` 为准；测试口径 1297 passed / 12 failed（历史）。

**历史 0.7.0 产物（已发布，tag `v0.7.0`，2026-12-20；已由 1.0.0 取代）**：

- 标准版：`live-transcoder-0.7.0-linux-x86_64.tar.gz`，**393,697 字节 / 141 条目**，sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`，`MANIFEST edition: standard`（`files 119`；实际 120 个文件，含 MANIFEST 之后生成的 INSTALL.md），包内 VERSION 0.7.0，含 `LICENSE`（Apache 2.0，sha256 `a254def42cf676c65ff954665ad7eb8cba3002a1f77558ac6cac088b708bfe79`）与 `NOTICE`（sha256 `8e4c923ffb3d06b6abc40c62b829b71f0cc3a186aa7545fd8dfdbebe7131bbbc`），无 `plugins/`、无 `maintain/`、无 `*.pem`/`*.key`/`*.tpkg`，`bin/` 8 个文件 755，包内 `app.js` 与仓库一致且 `node --check` 通过。
- 内容：A 批（T4-85/86/89/90/91，`a245f77`）、B 批（T4-80~T4-84，`2fef0f9`）、C 批（T4-87/T4-88/T4-98，`b373412`/`6726dbf`/`d6814de`/`a67586a` + W92 修复 + W103/W104 修复 `bd4481e`，T4-88/T4-98 已验证（真实站点，W105））、D 批（T4-77 `e1b1411` / T4-78 `b4aa621` / T4-79 已验证（真实站点，W109，`b47f17d`），含 D1 只读展示凭据脱敏修复）、`b81eb2e` bin 可执行位。
- 发版验收（WSL 独立前缀/站点端口 18795–18798，未动共享 8080/18100 与社区服务器）：全新安装 0.7.0（root、`--supervisor none`）rc=0、安装冒烟 `PASS=7 WARN=1 FAIL=0`（WARN 为启动前 health 503，属预期）、`start.sh` 后 health 200、`verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`；`--run-as` 非 root（tvata）+ `--supervisor none` 新装 rc=0、verify 8/0/0，root 执行 `start.sh` 自动降权（进程/pid/日志/socket 属运行用户），非 root status rc=0、stop 可停；0.6.3→0.7.0 升级 `--check` `PASS=11 WARN=2 FAIL=0`、升级 rc=0 `PASS=18 WARN=3 FAIL=0`（生成备份、旧 PID 退出、VERSION 0.7.0、health 200、verify 8/0/0、LICENSE/NOTICE 更新、无 `.upgrade-*` 残留）；回滚 `--rollback` rc=0 `PASS=10 WARN=0 FAIL=0`（VERSION 0.6.3、health 200、verify 8/0/0、LICENSE/NOTICE 恢复 0.6.3、进程/pid 属运行用户，用 0.7.0 包内 `upgrade.sh`）、再升级通过；systemd 模式在 11e4a02 包上 W112 验证（unit active、health 200、verify 8/0/0；W114 未重复，R1 修复未改 systemd 分支）；EPERM：root 进程 + 非 root status rc=0 标出「由其他用户 root 运行」，非 root stop rc=4 不删 pid 且进程仍活，root stop 正常。**R1 修复 `58fd17a`**：W112 在 11e4a02 包发现 P1（`--run-as` 非 root + 脚本启停时 root 跑 upgrade/rollback/start.sh 仍以 root 起 daemon、非 root status 误报 stopped rc=3、stop 删 pid 但进程继续），修 start.sh 自动降权、upgrade.sh svc_start/svc_stop 按前缀属主降权、status/stop 区分 EPERM/ESRCH、stop 无权限 rc=4 不删 pid；W114 用新包 `3ec0c508…` 复验 R1-a/b/c 与 root 回归全通过。**已知边界**：回滚到 0.6.3 后前缀恢复旧 0.6.3 的 start.sh/status.sh/stop.sh，回滚后直接以 root 执行旧 `bin/start.sh` 仍按旧行为起 root 进程；用 0.7.0 的 upgrade.sh 启停/回滚则按运行用户降权；验收报告已记录，不修旧包。
- 测试：WSL core **1201 passed / 0 failed**（默认用户）、root **1212 passed / 0 failed**（含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例，`/usr/local/php84/bin/php` 实跑，提交 `58fd17a`）；`node --check public/assets/app.js` 通过。0.7.0 发布准备时点（`11e4a02`）为 1197/1201。
- 0.6.3 已被 0.7.0 取代；0.6.2 已被 0.6.3 取代。

**上一版 0.6.3 产物（已发布，tag `v0.6.3`，2026-12-17；已被 0.7.0 取代）**：

- 标准版：`live-transcoder-0.6.3-linux-x86_64.tar.gz`，**307,669 字节 / 134 条目**，sha256 `4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`，`MANIFEST edition: standard`（`files 112`），包内含 `LICENSE`（Apache 2.0）与 `NOTICE`，无 `plugins/`、无 `maintain/`、无 `*.pem`/`*.key`/`*.tpkg`。
- 修复：0.6.2 包内 `app.js` 的 click 监听在非 `async` 函数里使用 `await`，浏览器解析整份脚本抛 SyntaxError，管理台按钮全部失效；`7593bf0` 改为 `async` 并加窄断言。0.6.2 已被 0.6.3 取代。
- 发版验收（Chief 实跑）：全新安装（默认不装 systemd，`--supervisor none`）rc=0、`start.sh` → `/health` 200；0.6.2 → 0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0` 回 0.6.2；`node --check` 0.6.3 包内 `app.js` 通过、0.6.2 包内失败（复现）。
- 测试：core **947 passed / 0 failed**（WSL 默认用户；root 数未单独跑）。
- 0.7.0 前逐批中间态（均已包含在 0.7.0 包内）：**A 批**（T4-85/86/89/90/91，`a245f77`）：WSL core **987**、root **991**（Chief 实跑）；**B 批**（T4-80~T4-84，`2fef0f9`）：WSL core **1024**、root **1028**（含 4 条真实 tmpfs 用例；Chief 实跑）；**C 批**（T4-87/T4-88/T4-98，`b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`）：W105 真实站点验收通过（2026-12-20，独立站点 18791/18792），T4-88/T4-98 **已验证（真实站点，W105）**；**D 批** T4-77/T4-78/T4-79（`e1b1411`/`b4aa621`；T4-79 W109，`b47f17d`，含 D1 凭据脱敏修复）；0.7.0 发布准备 `11e4a02` 为 WSL core **1197**、root **1201**，最终发布（R1 修复）`58fd17a` 为 WSL core **1201**、root **1212**（`/usr/local/php84/bin/php` 实跑，含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例）。

**上一版 0.6.2 产物（已发布，tag `v0.6.2`，2026-12-17；已被 0.6.3 取代）**：

- 标准版：`live-transcoder-0.6.2-linux-x86_64.tar.gz`，**307,581 字节 / 134 条目**，sha256 `5e7ce6e1017e0d57c70549826c12931d971ed1eee88859901ac67c3d87285b18`，`MANIFEST edition: standard`（`files 112`），包内含 `LICENSE`（Apache 2.0）与 `NOTICE`，无 `plugins/`、无 `maintain/`、无 `*.pem`/`*.key`/`*.tpkg`。
- 发版验收（Chief 实跑，24/24）：默认安装不装 systemd（`--supervisor none`）rc=0、`VERSION 0.6.2`、无 unit、无守护进程、提示 `start.sh`；`start.sh` → `/health` 200；`stop.sh` 后无进程（租约过期后 health 报 daemon 离线）；显式 `--supervisor systemd` 创建 unit、active、`/health` 200；0.6.1 → 0.6.2 升级（无 unit，经 `start.sh`/`stop.sh`）`PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0` 回 0.6.1；`LICENSE`/`NOTICE` 安装后在前缀中存在。
- 测试：core **944 passed / 0 failed**，root 下含真实 tmpfs 用例 **947**。
- 历史：0.6.1（`v0.6.1`，285,403 字节/133 条目/sha `f3226263…9bf251`，core 832；含 `LICENSE`/`NOTICE` 随包并由安装器部署 `e7455e4`）、0.6.0（`v0.6.0`，277,071 字节/131 条目/sha `87b0587c…ac03d3b`，core 794；发版验收：新装 `PASS=8`、0.5.3→0.6.0 升级 `PASS=21 WARN=3`、回滚 `PASS=10`、`--no-site` `PASS=17 WARN=4`）、0.5.3（`v0.5.3` → `62214da`，224,650/118/sha `68bab7f6…a6176769`：FIX-4 非 root 跑 `verify.sh` 的目录检查改 WARN/SKIP、站点片段注释按是否启用访问控制区分）、0.5.2（`v0.5.2` → `71a4323`，224,230/118/sha `d4397eb7…59e136`）、0.5.1（`0cb5cca`，`/admin` 与频道详情 404、安装后启动 daemon 修复）、0.5.0（`v0.5.0` → `2785d62`，223,340/118/sha `10111f11…36cfa`）、0.4.0（`v0.4.0` → `a212fdb`，217,253/115/sha `fdb725dd…0101c8`）。0.6.1 起 `LICENSE`/`NOTICE` 随包分发并由安装器部署到前缀（`e7455e4`）。

### 3.2 安装行为

- **标准版**：**完全不含授权代码**（不是运行时关闭）；不需要授权码，装完即用；频道数不限制。
- **商用插件**：在标准版之上集成（安装包与激活流程见私有仓商用文档）；仅保留授权管理、集群管理（多服务器）与更多模块集成，未激活不影响社区版直播流管理功能。
- **卸载插件**：保留插件配置与授权状态；重启后回到标准版行为。管理台不再提供插件安装/卸载入口（1.0.2 移除），由部署/构建侧使用 `bin/tva-plugin` 等运维通道管理。
- **升级**：标准版与商用插件独立升级；插件声明所需标准版最低版本，不匹配拒绝安装；升级插件不改变标准版 `VERSION`；`upgrade.sh` 的代码目录含 `plugins`，回滚时备份/旧目录无 `plugins` 则移除升级装入的插件（`a212fdb`）。
- **兼容**：`config/`、`var/`、发布目录与状态库在标准版↔商用插件之间保持兼容。
- **0.6.0 安装简化（已发布；`7c3593f`/`4af6d25`/`d092269`/`42a8ebe`）**：`shared/install/install.sh` **零参数即可标准安装**（`sudo ./install/install.sh`；subsystem 从包目录推断，prefix/端口/PHP 自动），串起环境检查→初始化→运行时→服务→站点→健康检查；完整安装默认仍用 root（系统目录、systemd、站点重载），非 root 只允许 `--check`，`--dry-run` 无副作用。**不强制 systemd**：`--supervisor auto|systemd|systemd-user|none`；`bin/start.sh`/`stop.sh`/`status.sh` 直接启停（不要求 root，要求前缀与 `var/` 可写），`install-service.sh`/`uninstall-service.sh` 作为可选服务安装/删除；**unit 开机自启**（`WantedBy=` 修复）与**停机后立即可重启**（同主机原 pid 已退出时租约立即接管）已真跑验证。**`--no-site` 安装/升级不再被健康检查误判为失败并自动回滚**（`42a8ebe`：健康步骤 SKIP，不自动回滚）。`systemd-user` 缺真机环境、服务收 TERM 偶发 SEGV（无碍重启，租约接管兜底）列待验证。
- **0.6.2 安装默认（已发布，`0dcda6e`）**：`install.sh --supervisor` 默认 `none`——不写 unit、不启服务，结束提示 `bin/start.sh|stop.sh|status.sh`；显式 `systemd|systemd-user|auto` 才装；`none` 模式冒烟非 strict（health WARN）；PHP 路径记 `var/state/php-path` 供 `start.sh` 优先使用；`upgrade.sh` 无 unit 时用脚本启停；INSTALL 模板 install → `start.sh`。另见 02 的 0.6.2 小节（HLS 过期切片删除/默认输出路径/`hls.initTime`、周期清理、tmpfs 保护 T4-46）。**验证（24/24）**：默认安装 rc=0、无 unit、无守护进程、提示 `start.sh`；`start.sh` → `/health` 200；`stop.sh` 后无进程；显式 `--supervisor systemd` unit active、`/health` 200；0.6.1→0.6.2 无 unit 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`；`LICENSE`/`NOTICE` 安装后在前缀存在。
- **0.6.0 验证状态（Chief 实跑）**：全新安装（含站点）`PASS=8 WARN=0 FAIL=0`；0.5.3 → 0.6.0 升级 `PASS=21 WARN=3 FAIL=0`，回滚 `PASS=10 FAIL=0`；`--no-site` 安装升级 `PASS=17 WARN=4 FAIL=0`；公开树 core **794 passed / 0 failed**（WSL）。
- **0.5.3 验证状态**：`verify.sh` 非 root 执行时目录检查改 WARN/SKIP（不再误判 FAIL）、站点片段注释按是否启用访问控制区分；`v0.5.3` → `62214da`，标准版 224,650/118/sha `68bab7f6…a6176769`；公开树 core 538（合并 0.5.2 后未变）。
- **0.5.2 验证状态（服务器复验 + 公开树测试）**：0.5.1 在社区服务器复验六项全过、升级 PASS=17 WARN=3 FAIL=0；0.5.2 修 `/admin` 与频道详情 404、`install-service.sh` enable 后 `systemctl start`、`install-site.sh --manage-allow/--access-rules-file`（非白名单 `/admin*` 403）、`verify.sh` 非 root 降级 WARN、favicon data URI；`upgrade.sh` 升级/回滚同步替换 `install/`；公开树 core **538 passed / 0 failed**。
- **0.5.0 验证状态（历史）**：标准版新装无授权门禁；安装商用插件后需激活才能使用商用能力；卸载插件回标准版。

### 3.3 公开仓库内容清单与私有边界

**形态**：公开仓库为 monorepo，**全新历史**；已本地导出到 `tva-live-transcoder`，首个提交 `ce0992d`「live-transcoder 0.5.0 (standard edition, PolyForm Noncommercial 1.0.0)」，**103 个文件**，**尚未推送 GitHub**。

**公开仓库实际内容**：

```text
tva-live-transcoder/
  README.md
  docs/                  （01 设计 / 02 任务 / 03 UI / 04 功能设计 / 11 版本与许可 / AGENTS）
  LICENSE                （Apache License 2.0）
  NOTICE                 （版权方与第三方组件许可声明）
  CLA.md                 （DCO + 再许可授权）
  ABOUT.md               （项目背景：沿用原 TVATA 流媒体服务器架构）
  CHANGELOG.md           （版本变更、验证结果与已知限制；版本状态以它和发布说明为准）
  09-operations.md
  .gitignore / .gitattributes
  live-transcoder/
    bin/ src/ public/ config/ tests/ VERSION
  shared/
    install/*.sh、install/edition.php.tmpl、README.md
```

**留在私有仓（不进公开仓库）**：

- 商用插件实现、授权与签发工具、离线密钥、插件与商用整包构建脚本；
- 授权专有文档（10-license）与商用插件自身文档；
- 本地运行数据、验证产物、打包产物。

**边界规则**：公开树 core 测试 0.6.0 发版基线 **794 passed / 0 failed**，0.6.1 发版验收 **832 passed / 0 failed**（2026-12-13，Chief 通报的 WSL 实跑）；**0.6.2 发版验收：944（root 947）；0.6.3 发版验收：947**；**0.7.0 发布验收：1201 passed / 0 failed（root 1212，`58fd17a`）**；0.7.0 前逐批中间态：A 批 987 / root 991（`a245f77`）、B 批 1024 / root 1028（`2fef0f9`）、C 批 1076 / root 1080（`b373412`/`6726dbf`/`d6814de`/`a67586a`，真实站点验收 W105 通过）、D 批 T4-77 1144 / root 1148、T4-78 1168 / root 1172、W104 修复 1181 / root 1185（`bd4481e`）、T4-79 D1 修复 1197 / root 1201（`b47f17d`）、0.7.0 发布准备 1197 / root 1201（`11e4a02`）→ R1 修复与 0.7.0 最终 1201 / root 1212（`58fd17a`）；从公开树可构建标准包，包内无插件/密钥；许可文本见仓库 `LICENSE`，版权与第三方组件声明见 `NOTICE`，版权方为**北京雅视互动科技有限公司**。

## 4. 标准版限制的声明口径

- **数据保留 7 天**：标准版的保留期策略（T6-07）；这只是声明值，**改源码即可绕过**。
- **并发**：不单独限制，跟随频道数（每个频道自身的输出仍按现有模型）。
- **频道数**：**不限制**（2026-12-10 取消原 20 频道上限，见第 7 节）。
- 不做假限制：公开核心里的硬限制可改常量绕过；与其做“看起来能挡”的假限制，不如如实声明。我们不宣称不可破解，也不做加密/混淆对抗。

## 5. 版本 UI 差异（1.0.1 起：无置灰）

**现行口径（2026-12-29 起）**：社区版包含全部直播流管理功能（1.0.1 起**核心能力全部在社区版开放，不再有置灰**）；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成。便利项通过正常入口使用，不再出现「商用版」标签、锁定卡片或升级提示。**1.0.2** 起社区版管理台不再提供插件管理页/侧栏「插件」入口（`/admin/plugins` 404），插件扩展框架与插件注册页面保留。

### 5.1 现行规则

- 能力目录与置灰机制已移除：删除 `src/Kernel/CapabilityCatalog.php` 与 `src/Contract/CapabilityProviderInterface.php`；`ExtensionRegistry` 不再提供 `capabilities()`/`capabilityStates()`；`HttpKernel` 不再向页面传 `caps`；页面无 `data-caps`/`data-cap`，`app.js` 无能力锁定逻辑，`app.css` 无 `cap-*` 样式。
- GPU 硬编、ABR 多码率、多输入、图片/动态水印、运行期钩子、质量历史与快照、批量操作、兼容模式等核心能力在社区版可直接使用。**设备不具备时**（如无 GPU、编码器 `absent`）仍按当前机器能力禁用并显示「当前机器不可用」，这是运行环境限制，不是发行形态限制。
- 1.0.0 服务访问口径：**移除独立流端口 `publish.port` 与页面证书管理**（证书由管理员维护，默认使用本地自签证书；固定 18100 HTTP / 18443 HTTPS 两个管理端口提供同一站点）；**访问控制（流/管理两类全局 IP allow/deny）与默认发布静态根视图属于核心能力**。
- 批量切换版本：频道列表页提供到编码参数页的入口（`/profiles`），在编码参数的「切换版本」对话框中选择「全部频道」执行；不再有禁用的占位按钮。

### 5.2 历史：0.4.0–1.0.0 的置灰机制（1.0.1 已移除）

> 以下保留为历史决策记录，不再代表当前行为。

- **口径（2026-12-10，历史）**：标准版对商用能力「可见但置灰」，不是纯隐藏；公开核心维护能力目录，不含商用实现。
- **Phase 1（`db35d5f`，历史）**：服务端 `CapabilityCatalog` 输出 `data-caps`（全部 locked），页面显示「商用版」标签与 disabled 控件；未注册管理路径返回 404（`dda4fd7`）。
- **Phase 1.5（`d28feb9`，历史）**：前端 JS 读 `data-caps`，GPU 厂商/编码器、图片水印按钮对 locked 键输出 `disabled +（商用版）`；频道编辑页追加 ABR、多输入禁用卡片；点击置灰区按 `key` 用 `sessionStorage` 去重提示一次（2.6s 轻提示），悬停用 `title` 说明；系统页显示「标准版 + 商用能力」说明。
- **移除（1.0.1，2026-12-29）**：删除能力目录、provider 接口、`data-caps`/`data-cap`、前端锁定 IIFE 与 `cap-*` 样式；详见 CHANGELOG `[1.0.1]` 的 Changed/Removed。

## 6. 落地任务与依赖

> 本表为历史任务记录（含 0.4.0–0.7.x 的双版本/置灰口径）；**能力目录与置灰机制已在 1.0.1 移除，核心能力全部在社区版开放**；**1.0.2 起管理台插件管理页/菜单移除，插件扩展机制保留**（见第 5 节与 CHANGELOG `[1.0.2]`）。

| 任务 | 内容 | 依赖 | 真实环境 |
|---|---|---|---|
| T6-05 | **插件框架扩展点**（**已实现，Phase 1**：`cbb3385` 插件骨架、`db35d5f` 能力目录与置灰、`dda4fd7` 未注册管理路径 404）：HTTP 路由/中间件注册、控制面 action 注册、health 扩展、页面注册、编码器提供者、输出策略、输入策略、发布策略、遥测提供者、生命周期钩子；插件契约带版本号与最低 core 版本；（0.4.0–0.7.x 曾含核心能力目录 `CapabilityCatalog` 与置灰渲染，见 §5.2；**1.0.1 已移除能力目录与置灰**） | T1-08、T2-01 | 已完成：扩展点可用且不破坏内置 transcode；公开核心产物经 `grep -R` 与构建检查确认无商用代码、无密钥；1.0.1 移除能力目录后核心能力全部开放 |
| T6-06 | **双版本构建（插件模式）**（**已实现，Phase 1**：`951f991` 双构建、`7d86899` 发布包固化 edition）：标准版剔除插件与全部授权代码；商用插件合入；两版同 VERSION，`MANIFEST` 带 `edition` | T6-05、T4-73 | 已完成（真跑）：标准版无 `plugins/`、无授权代码、`MANIFEST edition: standard`，装完即用；**1.0.1 起核心能力全部在社区版开放；社区版包含全部直播流管理功能，商用版仅保留授权管理、集群管理（多服务器）与更多模块集成**。**商用版构建与包细节在私有仓，不在公开文档** |
| T6-07 | **标准版 7 天数据保留**（**已实现**，`d28feb9`）：`Edition::eventRetentionSeconds()` 标准版 7 天、商用版 30 天；`Edition::qualityRetentionSeconds()` 两版 7 天；健康样本保留 3 天（原设计）；**不含频道数限制** | T6-06、T4-60 | 已完成（代码核对 + 单测断言） |
| T6-08 | **许可与分发文档**（0.6.0 更新）：`LICENSE`（Apache License 2.0 全文 + SPDX `Apache-2.0` + 版权方北京雅视互动科技有限公司）、`NOTICE`（归属与第三方组件许可声明）、`ABOUT.md`、`CLA.md`（DCO + 再许可授权）、README 声明（英文+中文）、公开/私有仓库分离 | 无 | 社区版许可改为 **Apache 2.0**，`LICENSE`/`NOTICE`/`CLA`/`ABOUT` 已落地（`6cd4a50`）；商用版仍为闭源、按单独商业协议；**0.5.3 及更早的已发布包仍按 PolyForm Noncommercial 1.0.0 分发、不回溯**；公开仓库已导出（`ce0992d`、103 文件），**待推送 GitHub** |
| T6-09 | **插件安装/升级与 core 版本校验**（**已实现**，`1c7a52c`，0.5.0）：插件包上传安装/升级、声明最低 core 版本，`apiVersion`/`coreVersion` 不匹配拒绝安装；原子安装保留上一版；插件列表可展示多个、安装互不覆盖；卸载保留授权与配置，重启回到标准版行为（**1.0.2 起管理台上传/卸载页面与路由移除；安装器、签名校验与 `bin/tva-plugin` CLI 保留**） | T6-05、T6-06 | 已完成（0.5.0 真跑）：标准版新装无插件目录；安装商用插件后需激活；卸载后重启回标准版；1.0.2 保留扩展机制与 CLI 安装/卸载 |
| T6-12 | **插件包签名与验签**（**已实现**，`1c7a52c`，0.5.0）：插件包格式 `manifest.json + manifest.sig + plugin.php + src/`；RSA-2048/SHA-256，核心内置公钥；校验 `apiVersion`/`coreVersion`/文件 sha256；负例（签名不符、缺 sig、manifest 与文件哈希不符、coreVersion 过低、非 tar）全部拒绝且不落盘 | T6-05 | 已完成（0.5.0 真跑）：正例验签通过；篡改内容 → `hash_mismatch 插件包内容校验失败`，现有插件不受影响。**签名私钥只在私有仓离线保管** |
| T6-13 | **插件管理页（历史；1.0.2 已从社区 UI 移除）**（**已实现**，`998e8e5`，0.5.0）：后台「插件」页完成上传/列表/卸载/重启提示；列表显示插件名、版本、所需 core 版本、签名校验状态；卸载提示保留授权与配置；重启后回到标准版行为 | T6-12、T6-09 | 0.5.0 历史已实现（真跑）；**1.0.2 移除侧栏「插件」菜单与 `/admin/plugins` 插件管理页及 `/plugins/install`、`/plugins/remove` 路由（`/admin/plugins` 返回 404）**；插件扩展机制保留（安装/卸载由 CLI/部署侧管理） |
| T6-14 | **多插件冲突规则与依赖声明（后续）**：路由/控制动作/能力键注册冲突拒绝；插件依赖声明与安装顺序校验；缺依赖/冲突时拒绝安装并给明确错误 | T6-09 | 未实现 |
| T6-15 | **共享授权基础插件（后续）**：多个商用插件复用同一授权基础能力 | T6-14、T6-12 | 未实现 |
| T6-16 | **一键安装脚本**（**已实现**，`7c3593f` + `d092269`)：`install.sh` 零参数标准安装、`--check/--dry-run`、非 root 打印 sudo、INSTALL.md 一条命令 + 手动备选 | T4-08、T4-09、T4-73 | 已完成（WSL 干净前缀）：零参数 rc=0、`PASS=8 FAIL=0`、service active/enabled、`/health` 200；`--no-site` 不假 FAIL；`--supervisor none --run-as` 非 root 启停正常 |
| T6-17 | **可选托管与直接启停**（**已实现**，`4af6d25` + `d092269`)：`bin/start.sh|stop.sh|status.sh`、`install-service.sh --supervisor systemd\|systemd-user\|none`、独立 `uninstall-service.sh`、`install.sh --supervisor auto` 与 `--run-as`（**0.6.2 已发布：`install.sh --supervisor` 默认 `none`**，`0dcda6e`） | T6-16、T4-08 | 已完成（真跑）：`none` 直接启停、unit 开机自启、停机后立即可重启（租约接管）；`systemd-user` 缺真机环境 |
| T6-10 | **Phase 1.5 前端置灰细化（历史，1.0.1 已移除）**：`app.js` 读取 `data-caps`，GPU 厂商/编码器按 locked 输出 `disabled +（商用版）`，图片水印按钮禁用，频道编辑页追加 ABR/多输入禁用卡片；点击提示一次，`title` 一行说明 | T6-05、T6-06 | 0.4.0–1.0.0 历史实现（代码核对）：置灰控件与卡片带「商用版」标签与 `disabled`；点击只出一次 2.6s 轻提示；未在浏览器逐项走查。**1.0.1 已连同能力目录、`data-caps` 与 `cap-*` 样式一并移除** |
| T6-11 | **商用插件测试套件独立**（**已实现**，`81a11df`）：商用断言拆到私有仓插件测试；标准版 `tests/run.php` 在无插件时独立全绿 | T6-05 | 已完成：标准版测试可独立运行，不依赖商用插件 |

> T6-05/T6-06 于 Phase 1 完成；T6-07/T6-10 于 Phase 1.5（`d28feb9`）完成；T6-11 于 `81a11df` 完成；T6-01~04 于 0.6.0 落地（`b443f0e`/`3df2cde`/`7d45184`），其中 **LL-HLS 未实现**、multi-pass 收敛问题已在 0.6.1 修复（`1189f4c`，已随 0.6.1 发布）。**0.6.1 已于 2026-12-13 发布（tag `v0.6.1`）**，后由 **0.6.2（2026-12-17，tag `v0.6.2`）** 取代；`0.6.1` 及更早包/tag 冻结。测试数：0.5.2 538 → 0.6.0 中间态 642/701/707/730/743/786 → 0.6.0 发版 **794** → 0.6.1 发版验收 **832** → **0.6.2 发版验收 944（root 947）** → **0.6.3 发版验收 947** → **A 批（`a245f77`，0.7.0 前中间态）987 / root 991** → **B 批（`2fef0f9`，0.7.0 前中间态）1024 / root 1028** → **C 批（`b373412`/`6726dbf`/`d6814de`/`a67586a`，0.7.0 前中间态）1076 / root 1080（真实站点验收 W105 通过）** → **T4-77（`e1b1411`，0.7.0 前中间态）1144 / root 1148** → **T4-78（`b4aa621`，0.7.0 前中间态）1168 / root 1172** → **W104 修复（`bd4481e`）1181 / root 1185** → **T4-79 D1 修复（`b47f17d`）1197 / root 1201 → 0.7.0 发布准备（`11e4a02`）1197 / root 1201 → **R1 修复与 0.7.0 最终（`58fd17a`）1201 / root 1212**；以 `CHANGELOG.md` 为准。

## 7. 决策记录

> 以下按日期保留历史决策；标注「历史」或早期日期的条目不再代表当前行为（尤其 2026-12-10 的置灰口径已由 2026-12-29 的 1.0.1 决定取代）。

- 2026-12-10：建立本文档；许可 A 案、版本矩阵、分发与限制口径定稿；T6-05~T6-08 登记为规划任务。（其中「许可 A 案（PolyForm Noncommercial）」已于 2026-12-13 被 Apache 2.0 取代，见末条；此条仅作历史记录。）
- 2026-12-10：**改为「标准版 + 商用插件」模式**——公开核心完全剔除授权代码与商用能力，商用逻辑全部进私有仓插件；商用版第一版为标准版+预装插件，后续支持插件单独安装/升级。
- 2026-12-10：**取消标准版 20 频道上限**（含原 `ChannelLimitProvider` 方案）。理由：公开核心里的硬限制可改常量绕过，是假限制；且会造成付费用户被限得比免费用户更低。标准版不限频道；商用授权的频道上限默认不限，仅作许可元数据，不再用频道数区分版本。
- 2026-12-10：**标准版商用能力采用「置灰 + 升级提示」而非纯隐藏**（见第 5 节）。公开核心只维护能力目录、不含商用实现；代价是界面不是“纯净无广告”，每新增商用能力需同步维护置灰项，此为负责人明确选择。
- 2026-12-10：**Phase 1 完成**（`cbb3385` 插件骨架、`951f991` 双构建、`db35d5f` 能力目录与置灰、`dda4fd7` 未注册管理路径 404、`7d86899` 发布包固化 edition）。
- 2026-12-10：**Phase 1.5 完成**（`d28feb9`）：前端 JS 置灰、标准版事件保留 7 天（商用版 30 天，质量两版 7 天）。
- 2026-12-10：**0.4.0 发布**（tag `v0.4.0` → `a212fdb`）：标准版 217,253/115/sha `fdb725dd…0101c8`；双版本新装与升级/回滚真跑通过；0.3.1 包与 tag 冻结。
- 2026-12-10：**0.5.0 分发方式定稿**：公开仓只发**标准版**（`live-transcoder-<ver>-linux-x86_64.tar.gz`）；商用能力由私有仓插件按客户分发；0.5.0 起标准版改名（0.4.0 的 `-community` 包保留名称）。
- 2026-12-10：**0.5.0 发布**（tag `v0.5.0` → `2785d62`）：标准版 `223,340/118/sha 10111f11…36cfa`（`MANIFEST edition: standard`）；0.4.0 及更早包/tag 冻结。
- 2026-12-10：**私有目录重排 + 公开仓库本地导出**：公开仓库导出到 `tva-live-transcoder`（全新历史，首个提交 `ce0992d`，103 文件，公开树 core 530 passed / 0 failed，可构建标准包），待推送 GitHub。
- 2026-12-10：**0.5.1 发布**（tag `v0.5.1` → `0cb5cca`）：`HttpKernel` knownPath 补 `/` 与 `/channels/<name>`、`install-service.sh` enable 后 `systemctl start`；社区服务器复验六项全过、升级 PASS=17 WARN=3 FAIL=0；公开树 core 535/0。0.5.0 冻结。
- 2026-12-10：**0.5.2 发布**（tag `v0.5.2` → `71a4323`）：FIX-3 站点片段可选注入 `/admin*` 访问控制、FIX-4 verify 非 root 降级 WARN、FIX-5 注释统一 `/api/v1/health`、FIX-6 favicon data URI、`upgrade.sh` 升级/回滚同步替换 `install/`；标准版 `224,230/118/sha d4397eb7…59e136`，测试 core 538；0.5.1 及更早包/tag 冻结。
- 2026-12-11：**0.6.0 安装简化完成（当时未发版，后随 0.6.0 发布）**：零参数 `install.sh`、直接启停与 supervisor、安装/租约修复（unit 开机自启、装完等健康 200、`--no-site` 非 strict、`--run-as` chown、停机后同主机 pid 退出即接管租约）；测试 core 539。
- 2026-12-12：**0.6.0 继续（当时未发版，后随 0.6.0 发布）**：系统页 5.8（工具路径、诊断、转码能力、GPU 卡）、频道 ID B 档、转码日志级别；测试 core 642。`systemd-user` 缺真机、服务收 TERM 偶发 SEGV 列待验证。
- （2026-12-10）：**0.5.3 发布**（tag `v0.5.3` → `62214da`）：标准版 `224,650 字节 / 118 条目 / sha256 68bab7f6adc95032c5bee1b3475ccb4db4c2baa8a185f9256b041675a6176769`；FIX-4 非 root 跑 `verify.sh` 时目录检查改 WARN/SKIP、站点片段注释按是否启用访问控制区分；取代 0.5.2，社区服务器运行在 0.5.3。
- 2026-12-13：**登记 0.6.1（当时未发版，后于 0.6.1 发布）**：清 0.6.0 遗留限制——multi-pass 收敛、雪碧图周期刷新、按需转码冷启动；另含包内 `LICENSE`/`NOTICE`（`0bce15a`）。任务 T6-18~T6-23，包名/sha/tag 见 0.6.1 已发布条目。
- 2026-12-13：**0.6.1 三项限制已修复（当时未发版，`1189f4c`）**：multi-pass 根因修复（pass1 不再 `-an`，两遍输出流一致；同一素材连续 20 次全过；仍默认关闭、仅文件型单输出、直播/多输出 422 拒绝）、雪碧图 `sprite.refresh` 周期刷新（`off` 默认 / `60s` / `5m`，同频道最多一个批处理、失败不判 DEGRADED）、按需转码空闲停止清理输出根下 playlist/切片（不递归、手动停止不清）且空闲期请求 404、经访问日志唤醒 2–4 秒后重试可取新列表；core **832**。
- 2026-12-13：**0.6.1 已发布**（tag `v0.6.1`，VERSION 0.6.1）：标准版 `live-transcoder-0.6.1-linux-x86_64.tar.gz` **285,403 字节 / 133 条目**、sha256 `f32262631668309cc7d4df0d8de5f0438aade015696c93c983b7a0af1f9bf251`、`MANIFEST edition: standard`（files 111），包内 `LICENSE`/`NOTICE` 并由安装器部署到前缀（`e7455e4`）；core **832 passed / 0 failed**（含 2 条许可部署断言）；发版验收 24/24：新装 `PASS=8`、0.6.0→0.6.1 升级 `PASS=21 WARN=3`、回滚 `PASS=10`、`--no-site` `PASS=17 WARN=4`；CLI 含 `retry` 子命令。**保留限制**：multi-pass 默认关闭且仅文件型单输出、雪碧图 `sprite.refresh` 无间隔下限、按需首请求 404、LL-HLS 未实现、按需能力选档未做、`systemd-user` 未真机。0.6.0 包/tag 冻结。
- 2026-12-13：**0.6.1 另修两处发版问题（当时未发版，`9af1a53`）**：① **隔离任务人工恢复**——`task.retry` 控制动作 + CLI `tvatask retry` + API `POST /api/v1/channels/<name>/actions/retry` + 管理台按钮；`restart` 不清隔离（返回 `quarantined=true`+`retry_hint`）；迁移为历史空窗口行补 900s（幂等）；实测 retry 后约 1.2 秒 RUNNING。② **发布「未发布」语义**——发布由管理员在「服务访问」显式执行、**默认不自动发布**；未发布时 `/live/<id>/` 404 属预期，入口标 `published=false`/`status=unpublished`、不计异常（`errors=0`），并给一键发布与「发布后生效」提示。core **832**。
- 2026-12-13：**社区版许可改为 Apache License 2.0**（`6cd4a50`）：`LICENSE` 换为 Apache 2.0 全文（SPDX `Apache-2.0`，版权方北京雅视互动科技有限公司），新增 `NOTICE`（归属与第三方组件声明）与 `ABOUT.md`，README 重写（英文在前、中文在后、去掉版本/测试状态、写明沿用原 TVATA 流媒体服务器架构），`CLA.md` 相应更新。**商用版仍为闭源插件、按单独商业协议**；商标不随许可授权。**0.5.3 及更早的已发布包仍按当时的 PolyForm Noncommercial 1.0.0 分发，不回溯变更**。许可文本以仓库 `LICENSE` 与 `NOTICE` 为准。
- 2026-12-17：**0.6.2 已发布**（tag `v0.6.2`，VERSION 0.6.2）：标准版 `live-transcoder-0.6.2-linux-x86_64.tar.gz` **307,581 字节 / 134 条目**、sha256 `5e7ce6e1017e0d57c70549826c12931d971ed1eee88859901ac67c3d87285b18`、`MANIFEST edition: standard`（files 112），包内含 `LICENSE`/`NOTICE`、并由安装器部署到前缀；无 `plugins/`、`maintain/`、`*.pem`/`*.key`/`*.tpkg`。内容：安装默认不装 systemd（`0dcda6e`）、HLS 过期切片删除与默认输出路径（`fe53b04`）、过期切片周期兜底清理（`a2cbeef`）、预览/雪碧图保留期清理（`b08145b`）、启动快速起播 `hls.initTime`（`5879e57`）、tmpfs 存储配额与保护 T4-46（`9396244`）。测试 core **944 passed / 0 failed**，root 下含真实 tmpfs 用例 **947**；发版验收 24/24：默认安装不装 systemd rc=0、无 unit、无守护进程、提示 `start.sh`，`start.sh` → `/health` 200，`stop.sh` 后无进程（租约过期 health 报 daemon 离线）；显式 `--supervisor systemd` unit active、`/health` 200；0.6.1→0.6.2 无 unit 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0` 回 0.6.1。**保留限制**：tmpfs 不检查 inode、Linux `/proc/mounts`、95% 按 `maxBytes` 估算、保护仅任务行、`hls.initTime` 生效时去掉 `append_list`；以及 0.6.1 的 multi-pass 默认关闭且仅文件型单输出、雪碧图无间隔下限、按需首请求 404、LL-HLS 未实现、按需选档未做、`systemd-user` 未真机。0.6.1 及更早包/tag 冻结。
- 2026-12-17：**0.6.3 已发布**（tag `v0.6.3` → `682bbce`，VERSION 0.6.3）：标准版 `live-transcoder-0.6.3-linux-x86_64.tar.gz` **307,669 字节 / 134 条目**、sha256 `4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`、`MANIFEST edition: standard`（files 112），包内含 `LICENSE`/`NOTICE`。修复 0.6.2 管理台按钮全部失效：`app.js` 的 `publish-publish` click 监听在非 `async` 函数里用 `await`，整份脚本语法错误；`7593bf0` 改为 `async` 并加窄断言。发版验收：新装（默认不装 systemd）→ `start.sh` → health 200；0.6.2→0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`；`node --check` 0.6.3 包通过、0.6.2 包失败。测试 core **947**（WSL 默认用户；root 未单独跑）。0.6.2 及更早包/tag 冻结；0.6.2 的用户应升级到 0.6.3。
- 2026-12-18：**A 批（T4-85/86/89/90/91）已实现（`a245f77`；随 0.7.0 发布）**：快速配置与 `#description`、`PATCH /api/v1/channels/{name}/basic`、简单/高级模式、频道详情基本视图与 `stream_update_history`（24h/500 条）、`service-summary`/`update-history` 接口；一并修复 tvlist 非 UTF-8 拆行（`\R` 把中文里的 0x85 字节当换行）。测试 WSL core **987 passed / 0 failed**、root **991**（Chief 实跑）；未包含在 0.6.3 包内（历史），0.7.0 起包含 A 批；快速创建的输出存储内存盘优先已随 B 批 T4-81 发布（0.7.0）。
- 2026-12-18：**B 批（T4-80~T4-84）已实现（`2fef0f9`；随 0.7.0 发布）**：输出级 `storage.mode=memory|disk`（新配置有推荐 tmpfs 时默认 memory，旧配置=disk，频道级 `storage.type=tmpfs` 兼容映射）；tmpfs 探测 + `serviceRoot` 服务目录（`storage.tmpfs.prepared`、启动复检/重建、挂载丢失 FAILED `storage.tmpfs.unavailable`、停止清空/重启保留/删除移除）；配额 ≤80% 与 422 错误码；`preview.path`（默认 `<media>/preview/<channelId>`，tmpfs 预览 retention ≤30m）；内存 `deleteThreshold` 默认 1、15s 兜底/1s 热检查；`hls.flags` 默认 `temp_file+independent_segments`、可选 `program_date_time`、拒绝项 422 `hls.flag.unsupported`；快速创建内存默认配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）；`GET/POST /api/v1/system/tmpfs*`（含 `cleanup`）、doctor 与系统页探测卡。测试 WSL core **1024**、root **1028**（含 4 条真实 tmpfs 用例；Chief 实跑）；未包含在 0.6.3 包内（历史），0.7.0 起包含 B 批。限制：`serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 仅 config/env 可改、运行设置页编辑未实现；旧频道级 `storage.type=tmpfs` 沿用 0.6.2 目录/校验。
- 2026-12-18：**C 批（T4-87/T4-88/T4-98）代码已实现（`b373412`/`6726dbf`/`d6814de`/`a67586a`；随 0.7.0 发布）**：服务访问「前缀→存储根」映射（defaultPath/root/aliases/port）、发布状态三态与旧模式兼容；`publish.port` 非 0 生成只含流的专用站点片段（`/admin*` 拒绝，validate→restart→selftest→回滚，`publish.stream_site_fragment` 可覆盖路径）；默认输出跟随服务访问（`pathMode=follow|custom`）、`service_access` 元数据（含 effectiveMaxBytes/derivedMaxBytes）、高级配置/编辑目录归属与类型实时提示、`POST /api/v1/publish/path-check`；follow 内存根缺 `storage.maxBytes` 运行时派生默认配额（`min(1GiB, 可用×50%)`，下限 `min(16MiB, 可用×80%)`，不写回 tvlist，显式优先、0 422、custom 内存仍要求显式配额）；映射变更受影响列表区分 follow/custom。测试 WSL core **1076**、root **1080**（C 批提交时点；0.7.0 最终发布 `58fd17a` 1201/root 1212，发布准备 `11e4a02` 1197/root 1201）。**真实站点验收已通过（W105，2026-12-20，`bd4481e`，干净 worktree + 独立真实 FrankenPHP 站点 18791/18792）：T4-88/T4-98 已验证（真实站点，W105）；W104 修复 R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 复验通过。**限制**：旧 `publish.mode=dedicated-port` 不自动转新 `publish.port`（旧 entry 保留）；新映射入口默认 intranet（旧 entry 沿用 access）；旧频道无 pathMode 不迁移；`storageMode=disk` 回退 custom；`service_access` 只覆盖 HLS/DASH；专用片段目录需 Caddyfile import（W105 已验证）；旧 per-entry 发布不更新 mapping_state。
- 2026-12-20：**D 批 T4-77 后端（`e1b1411`）与 T4-78 UI（`b4aa621`）已实现（随 0.7.0 发布）**：完整输出记录（`trace` 最高、默认 `info`、`log_ffmpeg_full` 默认开、不传 `-hide_banner`/`-nostats`）、`task_runs` argv/exit_reason/log_level/log_full、`.cmd`、runs/run 详情/分块日志/exit-summary API、日志保留规则（WSL 1144/root 1148）；高级模式「运行输出」tab、完整命令/完整输出查看下载、输出记录设置（最大程度记录/恢复继承）、退出原因面板、系统页 trace 与保存完整输出开关（WSL 1168/root 1172；W105 真实页面冒烟通过）；**W109（2026-12-20，干净 worktree `b47f17d` + 独立真实站点 18791/18792 + 真实 daemon/ffmpeg + Windows 无头 Edge 159 真实点击）确认 T4-79 已验证（真实站点，W109，`b47f17d`）**：全量验收与浏览器点击走查通过，D1 只读展示凭据统一脱敏修复通过（`RunOutput::sanitizeText` 复用 `IncidentRecorder::sanitize`；可编辑表单与后端 API 语义不变），无新缺陷；`b47f17d` 测试 WSL 1197 / root 1201。
- 2026-12-20：**W103/W104 复测修复（`bd4481e`）与 C 批真实站点验收通过（W105）**：R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 修复（详见 02 顶部），`b81eb2e` 修 `bin/` 可执行位；W105 在干净 worktree `bd4481e` 打临时包 + 独立真实 FrankenPHP 站点 18791/18792 复测，安装 `PASS=7 WARN=1 FAIL=0`，R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 与 T4-78 UI 冒烟全部通过；**T4-88/T4-98 可标已验证（真实站点，W105）**；0.7.0 前中间态 `bd4481e` 测试 WSL **1181** / root **1185**（0.7.0 最终发布 `58fd17a` 为 1201 / root 1212；发布准备 `11e4a02` 为 1197 / root 1201）。系统页「诊断信息」折叠（含服务地址/数据日志媒体目录/启动命令）按 03 §6.1 诊断例外处理，W105 核对概览无泄漏；**该时点版本仍 0.6.3（历史），0.7.0 已于 2026-12-20 发布**。
- 2026-12-20：**0.7.0 已发布（tag `v0.7.0`，2026-12-20，VERSION 0.7.0；不建 GitHub Release）**：A+B+C+D 批一起发布——A 批（T4-85/86/89/90/91，`a245f77`）、B 批（T4-80~T4-84，`2fef0f9`）、C 批（T4-87/T4-88/T4-98，`b373412`/`6726dbf`/`d6814de`/`a67586a` + W92 修复 + W103/W104 修复 `bd4481e`；T4-88/T4-98 已验证（真实站点，W105））、D 批（T4-77 `e1b1411`/T4-78 `b4aa621`/T4-79 已验证（真实站点，W109，`b47f17d`），含 D1 只读展示凭据脱敏修复）、`b81eb2e` bin 可执行位。标准版 `live-transcoder-0.7.0-linux-x86_64.tar.gz`（393,697 字节 / 141 条目，sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`，`MANIFEST edition: standard`、`files 119`，实际 120 个文件含 INSTALL.md，包内 VERSION 0.7.0，含 `LICENSE`/`NOTICE`，无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`，`bin/` 8 个文件 755）；发版验收（WSL 独立前缀/站点端口 18795–18798）：全新安装 0.7.0 `PASS=7 WARN=1 FAIL=0`、verify 8/0/0，`--run-as` 非 root 新装 verify 8/0/0，0.6.3→0.7.0 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 WARN=0 FAIL=0`、再升级通过，R1 修复 `58fd17a` 后 W114 复验通过；测试 WSL core **1201** / root **1212**（`58fd17a`，含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例；0.7.0 发布准备 `11e4a02` 时点 1197/1201）；0.6.3 已被 0.7.0 取代，0.6.3 包事实保留为历史。
- 2026-12-13：**0.6.0 已发布**（tag `v0.6.0`，VERSION 0.6.0）。落地：fMP4（`b443f0e`）、按需转码（`7d45184`）、响度归一化（`b443f0e`）、缩略图/雪碧图与源预检（`3df2cde`）、源池（`581a08b`）、安装收尾与 shared 多子系统（`c529d79`/`097342a`/`a508882`/`42a8ebe`）、插件与时序能力（`b32076e`/`a52fd8e`/`989fc8f`/`324b3bc`）、测试密钥（`e350d2f`/`99b5754`）；标准版 `live-transcoder-0.6.0-linux-x86_64.tar.gz` **277,071 字节 / 131 条目**、sha256 `87b0587c…ac03d3b`、`MANIFEST edition: standard`（files 109）；core **794 passed / 0 failed**（WSL 实跑，Chief 复跑）；新装 PASS=8、0.5.3→0.6.0 升级 PASS=21 WARN=3、回滚 PASS=10、`--no-site` PASS=17 WARN=4。**限制（如实登记）**：LL-HLS 未实现（ffmpeg 8.0.1 无 `-hls_part` 等参数）；multi-pass 实验性（约半数末帧 2pass 收敛失败、退出码 187、产物完整），默认关闭、不计入发布点（**0.6.1 已修复收敛根因**）；按客户端能力选档未实现（依赖多档输出，ABR 属商用插件，一期不做）；雪碧图启动时生成一次、管理台无入口；按需转码冷启动可能先拿旧 playlist、依赖访问日志可读、旧站点片段需重装才有 `log`；`systemd-user` 缺真机、服务收 TERM 偶发 SEGV。
- 2026-12-29：**1.0.1 移除商用能力置灰，核心能力全部在社区版开放**：删除 `CapabilityCatalog` 与 `CapabilityProviderInterface`，移除 `ExtensionRegistry` 的能力注册方法与 `HttpKernel` 的 `caps` 上下文、`View` 的 `capAttr/capLock/capBadge` 与 `data-caps`/`data-cap`、`app.js` 的锁定逻辑与 `app.css` 的 `cap-*` 样式；频道编辑页移除锁定卡片，系统页改为中性版本说明；频道列表的批量切换版本入口改为链接到编码参数页（通过「切换版本」选择全部频道）。GPU/ABR/多输入/图片与动态水印/hooks/质量历史/批量/兼容模式等核心能力在社区版直接可用；设备不可用时仍按机器能力禁用并标「当前机器不可用」。商用插件仅保留授权/激活与支持。历史：1.0.0 已移除 `publish.port` 与证书管理，访问控制与默认发布静态根自 1.0.0 起属核心能力，固定 18100/18443 双管理端口。`Edition` 仍保留 7 天/30 天事件保留期差异（未改）。
- 2026-12-29（1.0.2 已发布）：**社区版管理台移除插件管理页与侧栏「插件」入口**：删除 `View::plugins()`、`/admin/plugins` 页面与 `/plugins/install`、`/plugins/remove` 路由（`/admin/plugins` 返回 404）；保留 `ExtensionRegistry`、`PluginTrust`、`PluginInstaller`、插件加载/自动加载、中间件/页面/动作/健康扩展、`config/plugins.php` 频道插件注册与 enterprise 构建支持，插件注册页面（如 premium `/license` 激活页）不受影响。**分工口径（产品负责人决定）**：社区版包含全部直播流管理功能；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成。
