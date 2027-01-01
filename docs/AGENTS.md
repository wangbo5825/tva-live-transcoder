# AGENTS.md — live-transcoder 开发说明与进度

> 面向在本仓库工作的 AI / 人类开发者。需求与设计文档见 [../README.md](../README.md)、[01-design.md](01-design.md)、[02-tasks.md](02-tasks.md)、[03-ui-design.md](03-ui-design.md)、[04-functional-design.md](04-functional-design.md)、[11-editions.md](11-editions.md)；运维接入（spug HTTP 监控）见 [../09-operations.md](../09-operations.md)。
> **最近更新：2027-01-01（1.0.5 已发布，commit `a3807310…`，tag `v1.0.5`；已部署测试系统，部署验收 PASS，退出码 0；daemon PID `3471708`）**：预览图生成配置与清理（高级配置「预览图」分组、手动清理、停止/停用/删除清理、共享目录保护与 `preview.path` 根绕过修复）；QA 复测 1461 passed / 11 failed（已知环境/时序项；1.0.5 断言 56/56 PASS）；发布包 `live-transcoder-1.0.5-linux-x86_64.tar.gz` 595,012 字节 / 131 文件，sha256 `f3c39444…e92288`；测试系统 1.0.5（daemon PID `3471708`）部署验收 PASS（清理路由未登录 401 / legacy 403、既有 afc1/Aodhd 与配置未变）；无管理员会话，登录后预览图配置/清理与真实浏览器未实测。
>
> **1.0.4 已发布历史（2026-12-31，commit `cf462d8c`，tag `v1.0.4`；已部署测试系统，部署验收 PASS）**：频道预览播放与预览图修复（简单模式详情「预览」卡片、高级「预览」真实播放器、随包本地 `hls.js 1.5.17` 与许可/NOTICE、管理面只读预览流/预览图代理、四级预览图目录解析）；QA 1405 passed / 11 failed（已知环境/时序项，预览断言 24 条 PASS）；发布包 `live-transcoder-1.0.4-linux-x86_64.tar.gz` 576,492 字节 / 151 条目，sha256 `fe7922b5…b8d50f`；测试系统 1.0.4（daemon PID `3734979`）部署验收 PASS：hls.js 资源 HTTP/HTTPS 200、预览路由未登录 401 / legacy token 403、afc1/Aodhd 与配置未变、未重载 Caddy；无管理员会话，登录后真实浏览器播放未实测。
>
> **1.0.2 已发布历史（2026-12-29，tag `v1.0.2`）**：移除社区版管理台插件管理 UI（侧栏「插件」菜单、`/admin/plugins` 页面、`/plugins/install` 与 `/plugins/remove` 路由、`View::plugins()`/`handlePluginUpload()`；插件扩展机制与插件注册页面保留）；系统页版本卡改为中性版本信息（标题「版本」、仅显示版本号）；分工口径：社区版包含全部直播流管理功能，商用版仅保留授权管理、集群管理（多服务器）与更多模块集成；发布包 `live-transcoder-1.0.2-linux-x86_64.tar.gz` 458,929 字节 / 146 条目 / 125 文件 / 21 目录，sha256 `aa3c469aac3589449d0b7ac80ae65d71b008e364d200b38a2c0feee1cb00780a`，`VERSION=1.0.2`、`MANIFEST version: 1.0.2 / edition: standard`；测试口径见 CHANGELOG [1.0.2]（QA W18：1314 passed / 13 failed，已知环境项；待带 /dev/shm 与正常 rename 环境复跑确认全绿）。
>
> **1.0.1 已发布历史（2026-12-29，tag `v1.0.1`）**：移除社区核心商用能力置灰（删除能力目录、Provider 接口、`data-caps`/`data-cap`、JS 锁定与 `cap-*` 样式，核心能力全部开放；`Edition` 7/30 天保留期差异未改）；发布包 `live-transcoder-1.0.1-linux-x86_64.tar.gz` 460,208 字节 / 146 条目 / 125 文件 / 21 目录，sha256 `084c6a9a40dc44b71d06363c0f2c7d692fbf3d1499583c3a8b64b365f0362aea`，`VERSION=1.0.1`、`MANIFEST version: 1.0.1 / edition: standard`；测试口径见 CHANGELOG [1.0.1]（本机沙箱 1313 passed / 9 failed，已知环境项；待带 /dev/shm 与正常 rename 的环境复跑确认全绿）。
>
> **上一版 1.0.0（已发布，2026-12-29，tag `v1.0.0`；仍含商用能力置灰）**：默认切片 10s（显式 segment 优先）；频道名仅允许 ASCII 安全字符与 tvlist/路径/前端同规则校验、描述位于频道名下方；新建频道默认启用并自动启动+自动发布+默认流访问放行（简单模式免手动启动/发布/应用；取消发布与按频道访问限制属高级例外）；频道操作/删除确认/409 重试/完整日志下载与级别下限修复；follow 输出统一最终 channel_id、删除/停止内存目录清理；总览主机资源 2×2 历史曲线；服务访问页 4 标签（发布入口/缺省路径与存储根/访问控制与协议/访问测试）与多行 ACL；18100 HTTP/18443 HTTPS 双管理端口；默认发布静态根视图免重载；流协议 HTTP/HTTPS/都支持；流/管理两类全局 IP allow/deny 列表（默认允许为空=全部允许、屏蔽优先）；移除服务访问证书管理与独立流端口（证书管理员维护、默认自签）；发布包 `live-transcoder-1.0.0-linux-x86_64.tar.gz` 463,851 字节 / 148 条目 / 127 文件，sha256 `0f1fd679ef3299c76c7fd1789e1e56860184ecc5ce58627eb55b763701d39532`，`VERSION=1.0.0`、`MANIFEST version: 1.0.0 / edition: standard`；核心测试 1297 passed / 12 failed（已知环境/时序项，w47 待发布机复核）；线上部署与真实站点/浏览器验收待回填，测试证据与已知限制见 CHANGELOG.md 1.0.0 与 docs/02 进度快照）。
>
> 历史更新（2026-12-20）：**0.7.0 已发布（2026-12-20，tag `v0.7.0`）**：标准版 `live-transcoder-0.7.0-linux-x86_64.tar.gz`，**393,697 字节 / 141 条目**，sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`，`MANIFEST edition: standard`（`files 119`，实际 120 个文件含 MANIFEST 之后生成的 `INSTALL.md`），包内含 `LICENSE`（sha256 `a254def42cf676c65ff954665ad7eb8cba3002a1f77558ac6cac088b708bfe79`）/`NOTICE`（sha256 `8e4c923ffb3d06b6abc40c62b829b71f0cc3a186aa7545fd8dfdbebe7131bbbc`），无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`，`bin/` 8 个文件 755，包内 VERSION 0.7.0；发版验收（WSL 独立前缀/站点端口 18795–18798，未动共享 8080/18100 与社区服务器）：全新安装 0.7.0（root、`--supervisor none`）rc=0、安装冒烟 `PASS=7 WARN=1 FAIL=0`、`start.sh` 后 health 200、`verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`；`--run-as` 非 root（tvata）新装 rc=0、verify 8/0/0、root 启停自动降权（进程/pid/日志/socket 属运行用户，W114 复验）；0.6.3→0.7.0 升级 `--check` `PASS=11 WARN=2 FAIL=0`、升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 WARN=0 FAIL=0`、再升级通过；systemd 模式在 11e4a02 包上 W112 验证（W114 未重复，R1 修复未改 systemd 分支）；**R1 修复 `58fd17a`**（`--run-as` 非 root + 脚本启停时 root 起 daemon、非 root status 误报、stop 删 pid 进程继续；修 start.sh 自动降权、upgrade.sh svc_start/svc_stop 按前缀属主降权、status/stop 区分 EPERM/ESRCH、stop 无权限 rc=4 不删 pid；W114 复验通过）；测试 WSL core **1201** / root **1212**（提交 `58fd17a`，含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例），`node --check` 通过。0.7.0 = A+B+C+D 批 + W103/W104 复测修复 + `b81eb2e` bin 可执行位 + D1 只读展示凭据脱敏修复 + R1 修复 `58fd17a`。**上一版 0.6.3 已被 0.7.0 取代**：`live-transcoder-0.6.3-linux-x86_64.tar.gz`，**307,669 字节 / 134 条目**，sha256 `4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`，`MANIFEST edition: standard`（files 112），core **947**（WSL 默认用户，root 未单独跑）；发版验收：默认不装 systemd 新装 → `start.sh` → `/health` 200、0.6.2→0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`、`node --check` 0.6.3 包通过/0.6.2 包失败；0.6.3 修复 0.6.2 管理台按钮全部失效：`app.js` 的 `publish-publish` click 监听在非 `async` 函数里使用 `await`，整份脚本语法错误（`7593bf0` 改为 `async` 并加窄断言）；0.6.2 已被 0.6.3 取代。**A 批已发布（0.7.0，`a245f77`）**：T4-85/86 快速配置与 `#description`、T4-89/91 简单/高级模式、T4-90 详情基本视图与 `stream_update_history`（24h/500 条）、`service-summary`/`update-history` 接口，并修 tvlist 非 UTF-8 拆行；WSL core **987**、root **991**（Chief 实跑）；**B 批已发布（0.7.0，`2fef0f9`）**：T4-80~84 内存优先输出、tmpfs 探测与目录、15s/1s 清理与 `preview.path`、HLS flags、系统页探测卡与 tmpfs API/doctor，WSL core **1024**、root **1028**（含 4 条真实 tmpfs 用例）；A/B 批均包含在 0.7.0 包内（0.6.3 包内不含，历史）；B 批限制：serviceRoot 等仅 config/env 可改、运行设置页编辑未实现，旧频道级 `storage.type=tmpfs` 沿用 0.6.2 目录/校验。**C 批已发布（0.7.0）并已验证（真实站点，W105，2026-12-20，`bd4481e`）**：T4-87/T4-88/T4-98 服务访问前缀→存储根映射、发布状态三态、`publish.port` 专用流端口、默认输出跟随服务访问（`pathMode=follow|custom`）、`service_access`（含 effectiveMaxBytes/derivedMaxBytes）、目录归属与类型提示/`path-check`、follow 内存根缺 maxBytes 运行时派生默认配额（不写回 tvlist）；W105 在干净 worktree `bd4481e` 打临时包 + 独立真实 FrankenPHP 站点 18791/18792 复测，R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 与页面走查通过（提交 `b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`）；限制：旧 `publish.mode=dedicated-port` 不自动转新 `publish.port`（旧 entry 保留）、新映射入口默认 intranet、旧频道无 pathMode 不迁移、storageMode=disk 回退 custom、service_access 仅 HLS/DASH、旧 per-entry 发布不更新 mapping_state。**D 批 T4-77/T4-78/T4-79 已发布（0.7.0，`e1b1411`/`b4aa621`；T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`））**：完整输出记录、trace/默认 info、`log_ffmpeg_full` 默认开、runs/run 详情/分块日志/exit-summary API、`.cmd`、日志保留规则，以及高级模式「运行输出」tab、输出记录设置、退出原因面板、系统页 trace/保存完整输出开关；W105 真实页面冒烟通过；W109 在干净 worktree `b47f17d` + 独立真实站点 18791/18792 + 真实 daemon/ffmpeg + Windows 无头 Edge 159 真实点击中完成全量验收与浏览器点击走查，D1 只读展示凭据统一脱敏修复通过（`RunOutput::sanitizeText` 复用 `IncidentRecorder::sanitize`；可编辑表单与后端 API 语义不变，磁盘原始实例日志保留原文），无新缺陷。0.7.0 最终发布（R1 修复）`58fd17a` 测试 WSL core **1201** / root **1212**（`/usr/local/php84/bin/php` 实跑；含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例），`node --check` 通过；发布准备 `11e4a02` 时点 1197/1201。**仍未实现**：外部进程可见性与预期核对（T4-92~T4-94）、夜间通用重启与频道质量监控（T4-95~T4-97）、LL-HLS、按客户端能力选档。旧记录（0.6.2 发布时）：**0.6.2 已发布（tag `v0.6.2`）**：标准版 `live-transcoder-0.6.2-linux-x86_64.tar.gz`，**307,581 字节 / 134 条目**，sha256 `5e7ce6e1017e0d57c70549826c12931d971ed1eee88859901ac67c3d87285b18`，`MANIFEST edition: standard`（files 112），包内含 `LICENSE`/`NOTICE`，无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`；测试标准版 core **944**，root 下含真实 tmpfs 用例 **947**（Chief WSL 实跑，发版验收 24/24 项）。0.6.2 内容：安装默认不装 systemd `0dcda6e`、HLS 过期切片删除与默认输出路径 `fe53b04`、过期切片周期兜底 `a2cbeef`、预览/雪碧图保留期 `b08145b`、启动快速起播 `hls.initTime` `5879e57`、tmpfs 存储配额与保护 T4-46 `9396244`。**保留限制**：tmpfs 不检查 inode、依赖 Linux `/proc/mounts`、95% 暂停按 `maxBytes` 估算、保护只识别任务行、`hls.initTime` 生效时去掉 `append_list`；外加 multi-pass 仍默认关闭且仅文件型单输出、雪碧图间隔无下限、按需首请求 404、`systemd-user` 未真机；**未实现**：LL-HLS、按客户端能力选档。上一版 0.6.1（`v0.6.1`，285,403 字节/133 条目/sha `f3226263…9bf251`，core 832；`LICENSE`/`NOTICE` 随包并由安装器部署 `e7455e4`）已被取代，0.6.1 及更早包/tag 冻结。版本状态以 `CHANGELOG.md` 与发布说明为准；`0.3.0` 不可用于真机；`0.2.0` 为无授权版；公开仓库已本地导出 `tva-live-transcoder`（首个提交 `ce0992d`、103 文件，待推送 GitHub））。

## 0. 工作区状态（2027-01-01，1.0.5 已发布并部署测试系统（commit `a3807310…`、tag `v1.0.5`，部署验收 PASS，退出码 0；daemon PID `3471708`）；1.0.4 已发布并部署（commit `cf462d8c`、tag `v1.0.4`，验收 PASS）；1.0.2 已发布 tag `v1.0.2`；1.0.1/1.0.0 已发布）

- **预览图生成配置与清理（2027-01-01 用户确认；1.0.5 实现完成；QA 复测通过（1461 passed / 11 failed 已知环境/时序项；1.0.5 断言 56/56 PASS）；最终包 595,012 字节（sha256 f3c39444…）；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`；备份 `releases/1.0.5/backup-20270101-080621`））**：高级配置（新建高级/编辑向导输出步骤）新增「预览图」分组：`preview.enabled`（默认关）、`interval` 60s、`size` 320x180、`format` jpg/png/webp、`retention` 6h（off/0 可关）、`path` 可选绝对路径（词法规范化后拒绝文件系统根（`/`、盘符根、UNC 根）与含 `..`；管理员信任本地路径，不强制限制在 media 根内）；启用需至少一个 HLS 输出（无 HLS 时后端预检警告 `preview.no_hls`，保存/校验展示警告详情、不阻断保存，不生成预览）；显式内存盘目录 retention ≤30 分钟或 off/0 均合法（仅 >30 分钟越限 422 `preview.retention.too_long_for_tmpfs`）；简单/快速配置不显示，不改已有频道默认值。保留独立 retention（不与 HLS list_size/deleteThreshold 合并），与 HLS 共用清理周期/过期判断；自动清理只删顶层图片、雪碧图每扩展名留最新；共享判定覆盖显式、内存盘默认、HLS 输出 preview/、旧默认及 follow 默认（含未运行/无任务频道），共用则跳过。手动 `POST /admin/api/v1/channels/{name}/previews/cleanup`（旧 /api/v1；仅管理员会话+CSRF；未登录 401、API Key/legacy token 403、管理 ACL；返回 deleted/bytes/reason；off/0 返回 deleted=0、reason=retention_off 并提示；共享 409 `preview.dir_shared`）；控制审计记录结果/跳过原因，实际删除写 `storage.preview_sweep`；简单/高级预览区提供「清理过期预览图」按钮、确认、空态与图库刷新；空态仅无图时显示未开启/无 HLS/等待生成提示；未开启但已有历史图片仍显示图库并附「预览图生成未开启（历史图片仍可查看）」提示。停止/停用（`desired_state=off`）清预览图（雪碧图每扩展名留最新）保留目录；删除频道清图片；仅系统派生空目录移除（显式 preview.path 保留）；共享/失败跳过且不阻断主流程；普通滚动重启/配置重载不触发；不改 HLS/预览播放器位置。详见 01 §6.2.5、03 §5.3.2/§5.4.5、04 §3.21、02 T4-99、CHANGELOG [1.0.5]；根绕过修复与回归：`normalizeExplicitPath`/`isFilesystemRoot`/`validExplicitPath` 根拒绝、`cleanPreviewDirectory` realpath 根防御、`resolveImageDir` 跳过根（测试 `tests/run.php:4537-4618`）；QA 与包事实已回填；部署验收 PASS（清理路由未登录 401 / legacy 403、既有 afc1/Aodhd 与配置未变、未重载 Caddy）；无管理员会话，登录后预览图配置/清理与真实浏览器未实测。
- **频道预览播放与预览图修复（2026-12-31 用户要求；1.0.4 已发布（commit `cf462d8c`、tag `v1.0.4`，已推送）并已部署测试系统（VERSION=1.0.4，部署验收 PASS，退出码 0；daemon PID `3734979`）；QA 复测 1405 passed / 11 failed 环境/时序项，预览断言 24 条 PASS；登录后真实浏览器播放待验收）**：简单模式详情在「状态与操作」后新增「预览」卡片（`View.php:3636`/`:3652`，视频播放器 + 预览图缩略图，无 playlist 空态）；高级模式「预览」tab 改用同一真实播放器（`View.php:3171`/`:3234`），不再只有 `▶` 占位与服务器路径；随包本地 `hls.js 1.5.17`（`public/assets/vendor/hls.light.min.js` + `hls.LICENSE`，Apache-2.0，`NOTICE` 已登记，无外部 CDN），`app.js:3521`/`:3596` 原生 HLS 优先、懒加载 hls.js、失败/不支持提示与重试、页面隐藏暂停、不自动播放；管理面只读预览流/预览图代理 `GET /admin/api/v1/channels/{name}/preview/{file}` 与 `preview-image/{file}`（`HttpKernel.php:674`/`:677`，仅管理员会话 Cookie（未登录 401、兼容令牌/API Key 403），安全相对路径单 basename 或 1–4 层安全子目录（支持 ABR）、扩展名白名单、realpath 边界校验、符号链接越界拒绝、`no-store`、正确 Content-Type、流式输出；不要求已发布、不改发布/访问策略）；预览 HLS 输出目录解析优先主任务 `output_target` 其次配置首个 HLS 输出 `path`（`HttpKernel.php:4296`，入口 playlist.m3u8，ABR/旧目录回落 master.m3u8）；预览图目录解析 `preview.path` → 内存盘 `<media>/preview/<channel_id>` → HLS 输出 `preview/` → 旧 `<media>/<name>/preview` 回落（`HttpKernel.php:4346`），`previews` API 返回图片代理 URL（`HttpKernel.php:4388`/`:4406`）；`VERSION` 已改为 1.0.4，`CHANGELOG.md` `[1.0.4]` 记录实现与未验证项（已发布并部署测试系统：发布包 576,492 字节 / 151 条目，sha256 fe7922b5…b8d50f；部署验收 hls.js 资源 HTTP/HTTPS 200、预览流/预览图未登录 401 / legacy token 403、afc1/Aodhd 与发布配置/片段/Caddy PID/`publish.json`/静态视图未变、未调用 `apply_mapping`、未重载 Caddy；备份 `releases/1.0.4/backup-20261231-133443`，证据 `releases/1.0.4/DEPLOY_RESULT-1.0.4.txt` 等；登录后真实浏览器播放未实测）；单测新增预览 HTML/空态/ABR/鉴权/越界/符号链接/扩展名/Content-Type/`no-store`/嵌套切片/目录解析/hls.js 资源与许可断言（`tests/run.php:6629` 起；1.0.4 预览断言 24 条 PASS）。已知限制与未验证项见 `CHANGELOG.md` `[1.0.4]`：不支持 Range/206、流传输持会话锁、ABR 旧 playlist.m3u8 优先、previewsPayload 仍含绝对 path（页面不展示）、登录后真实浏览器播放/预览与 HEAD/Range/并发/大文件待验收。

- **移除社区版插件管理 UI + 系统页版本卡中性化（1.0.2 已发布并推送，2026-12-29，tag `v1.0.2`；线上部署待回填）**：`View` 删除侧栏 `['group'=>'系统','key'=>'plugins','href'=>'/plugins','label'=>'插件']` 与 `View::plugins()`；`HttpKernel` 删除 `/plugins` 页面、`/plugins/install`、`/plugins/remove` POST 路由、`handlePluginUpload()`，并从 `knownPath` 白名单移除三者（`/admin/plugins` 返回 404）；**保留** `ExtensionRegistry`/`PluginTrust`/`PluginInstaller`/插件加载与自动加载、middleware/pages/actions/health 扩展、`config/plugins.php`、enterprise 构建及插件注册页面（如 premium `/license`）；`bin/tva-plugin` CLI 保留并更新注释；频道向导的「插件类型」标签保留。测试新增：频道页无 `href="/plugins"`/插件导航项、`/admin/plugins` 及 install/remove 路由 404、频道/系统页仍渲染（5 条断言全部 PASS）。测试口径见 `CHANGELOG.md` `[1.0.2]`（QA W18：完整仓库临时副本 1314 passed / 13 failed，t303 时序 4、plugin 目录 rename 2、w74 时序 2、w77 与 /dev/shm 5，均为已知环境项，无插件移除相关失败；新增 5 条断言全部 PASS；待带 /dev/shm 与正常 rename 环境复跑确认全绿）；`node --check public/assets/app.js`、`git diff --check`、改动 PHP `TOKEN_PARSE` 通过。**分工口径**：社区版包含全部直播流管理功能；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成。详见 `CHANGELOG.md` `[1.0.2]` 与 `docs/11-editions.md`。

- **移除商用能力置灰（2026-12-29，1.0.1 已发布）**：删除 `src/Kernel/CapabilityCatalog.php` 与 `src/Contract/CapabilityProviderInterface.php`；`ExtensionRegistry` 移除 `capabilities()`/`capabilityStates()`，`HttpKernel::context()` 不再传 `caps`；`View` 删除 `capAttr/capLock/capBadge`、`data-caps`、侧栏「兼容模式与权限」占位、编辑页锁定卡片、`quality_history`/`publish_modes` 的 `data-cap`；系统页改为中性「版本与能力」版本说明；频道列表的批量切换版本改为 `href="/profiles"`（编码参数页「切换版本」可选全部频道）；`app.js` 移除能力锁定 IIFE/`capLocked`，仅保留机器能力 `absent` 的禁用与「当前机器不可用」；`app.css` 移除 `cap-*`。全仓 `live-transcoder/src`、`live-transcoder/public` 对 `data-cap*`/`capLock`/`capBadge`/`capAttr`/`capabilityStates`/`CapabilityCatalog`/`商用版`/`商用能力` grep 为 0；`Edition` 7 天/30 天事件保留期差异保持不变。测试口径见 `CHANGELOG.md` `[1.0.1]`（本机沙箱 1313 passed / 9 failed，已知环境项；待带 `/dev/shm` 与正常 rename 的环境复跑确认全绿）；新增 7 条断言全部 PASS；`node --check public/assets/app.js` 通过。

- **服务访问 4 标签与多行 ACL（2026-12-29 用户要求，已实现待验收）**：`View::services` 拆为发布入口/缺省路径与存储根/访问控制与协议/访问测试 4 个标签与对应面板（`View.php:2094`、`:2101`），默认 `entries`，面板用 `data-services-tab/panel` 对应，无 JS 时全部可读；`app.js` 按 URL hash 切换并写回 hash，保存/刷新留在原标签（`app.js:1743`、`:1756`、`:1764`）；流/管理 4 个 allow/deny 改为 `textarea.acl-textarea` 多行（`View.php:2077`–`:2080`、`:2136`–`:2137`），入口弹窗与访问测试同步多行（`app.js:1817`），CSS 适配（`app.css:146`–`:148`）；后端仍按换行/逗号/空格归一为数组，非法多行输入错误带行号（`PublishSettings.php` 的 `normalizeAccessPair`）。`paths`/`access` 面板各有可见提示（`publish-settings-hint`、`publish-access-hint`，`View.php:2047`、`:2084`），`setPublishHint` 同时更新两个提示，修复 access 标签保存错误不可见（`app.js:1733`）。侧栏版本改为读取 `VERSION`（`View.php:128`、`:235`），`live-transcoder/VERSION` 已更新 **1.0.1**（1.0.1 发布准备）。临时副本测试 **1298 passed / 11 failed**（环境项：t303 4、插件目录 2、w74 history 2、w77 `/dev/shm` 2 + 异常 1），4 条新断言全部 PASS（`run.php:11876`、`:11931`、`:11952`、`:11960`）；`node --check app.js`、改动 PHP `TOKEN_PARSE` 通过。本段为实现/测试时点记录；1.0.0 发布提交、`v1.0.0` tag 推送与线上部署由 Chief 按发布流程执行，状态见 CHANGELOG 与 02 进度快照。

- **默认自动发布与频道级发布策略**：`publish.policy=auto|none`（默认 auto）；新建频道保存后自动创建发布入口并应用映射；`none` 不创建/不应用；切换 `auto→none` 移除自动入口；删除频道移除入口并重新应用；入口仍统一在 `config/publish.json` 并由服务访问页管理（自动入口标来源）。
- **异步生效与失败状态**：`PublishFinalizer`（`src/Kernel/PublishFinalizer.php`，`bin/tva-publish-finalize` 调用）在发布锁内重建最新入口并应用；成功/失败都写 `mapping_state`（含 `error`/`error_code`）；失败保留频道配置并显示原因与“重试发布”。`publishStateFor` 读取 mapping/entry 状态与最近成功/失败事件，区分 `published`/`unpublished`/`error`/`publishing`。
- **边界修复（QA 2026-12-25 复核）**：服务访问设置变更重建自动入口且不产生重复/旧映射；自动入口可按缺省前缀编辑并保留来源；删除自动入口立即重新应用并抑制自动重建（频道下次保存/重试再建）；自动入口继承同频道同目标手动入口的访问策略；无自动入口的历史频道切换/删除仍重新应用；`PublishLayout` 校验站点片段 root/端口，`config/app.php` 不再内嵌探测（旧 tva_run 默认值由 `PublishLayout::effectivePublish` 覆盖，部署无需改受保护 config）；非法 `publish.policy` 在 `ConfigLoader` 拒绝并返回 422。
- **第二轮 QA 复核修复（2026-12-25）**：finalizer 使用 defer 阶段原始 `backup` 回滚（重启失败与自测失败均恢复发布前片段）；finalizer 启动失败时恢复原始片段并让 `autoPublishChannel` 返回失败（不再报已发布）；`policy=none` 清理失败/严格抑制（`auto_suppressed`）状态在 `publishStateFor` 与 exposure 中显式显示；`pending` 超过 120s 视为超时失败；控制面 `deferFinalize` 与 finalizer 共用 `var/state/publish-finalize.lock`；自动入口访问策略由手动入口动态重算（删除手动 public 即撤销公开访问）；补对应断言。
- **第三轮 QA 复核修复（2026-12-25）**：`policy=none` 同步清理抛错时同步落盘 `mapping_state.error`/入口 failed，且 `publish.channel` 对 none 重试执行清理并清除失败；延迟发布整个路径（同步写片段/校验/pending/代次/调度 finalizer）与控制面写入口纳入同一发布锁（可重入），代次只在成功调度 finalizer 时递增；抑制自动入口但存在手动入口时 exposure 保留手动 URL；自动入口存在同频道/同 target 手动入口时，**2026-12-28 起改为仅在派生层优先手动策略、不写回自动入口**（旧实现把手动策略复制写进自动入口，删除手动入口后丢失 intranet/custom）；服务访问页列表标注“策略跟随手动入口”、编辑弹窗禁用策略字段并提示；补对应测试。
- **第四轮 QA 收尾修复（2026-12-25）**：抑制自动入口且有手动入口时，per-output `outputs[i].urls`/`service_access.url` 同步替换为手动 URL；`removePublishEntriesForChannel`/`savePublish`/`applyPublish`/`deletePublish`/`savePublishSettings` 在 finalizer 启动失败时回滚入口/抑制并返回 `publish.apply_failed` 错误；`PublishFinalizer` 按 payload `generation` 跳过队列中已被更新请求取代的旧 finalizer（避免重复全局重启）；补对应断言。
- **总览主机资源曲线（2026-12-28 用户要求，实现中/未验证）**：总览 KPI 下方新增「主机资源」2×2 图卡（CPU/内存/网络 rx-tx+链路占比/GPU 利用率+显存），自绘 SVG 面积折线（渐变、网格、时间轴、hover tooltip），5m/30m/1h/6h/24h 范围（默认 30m）、3s 自动刷新且页面隐藏暂停，≥80% 高亮。daemon 每 2s 调用 `HostSampler::sampleFast()`（基于上次 /proc 计数的非阻塞差分，GPU 5s 缓存；网络排除 lo、仅统计 UP 接口，链路速率全部可读才计算占比），写入 `host_metrics_samples`（24h/50,000 行上限，每小时清理）。只读接口 `GET /api/v1/host/metrics?range=`（旧 `/api/v1/system/host-series` 兼容别名；沿用会话/Token 鉴权），服务端按 `max(2s, ceil(range/720))` 降采样、每序列 ≤720 点，返回 `series/latest/stats/sampling/available/reasons`。无 GPU/无采样显示原因，不伪造 0；GPU 图卡显示「未检测到 GPU/不可用」。GPU 查询 nvidia-smi 带 2s 超时（命令查找改为 PATH 扫描不再 shell），GPU 结果 5s 缓存；逻辑核按 cpuN 行统计；采样间隔统一 `HostSeries::sampleSeconds`（host.sample_seconds 优先、兼容旧 host_sample_seconds）；range[] 返回 422；轮询失败更新离线指示、范围无样本文案不误报 daemon 未运行。真实主机 GPU/浏览器走查待验证。
- **新建频道默认启用并自动启动（2026-12-28 用户要求，实现中/未验证）**：快速创建与高级/向导新建模板默认 `#enabled true`（显式停用仍尊重）；新建（`previousDigest===null`，含删除后同名重建）显式把 `desired_state` 置为 on/off，随后 `upsertChannel` 落库 `enabled=1` 并 `reconcileOnce` 启动计划任务；`config.save` 返回 `auto_start {attempted,ok,desired,observed,spawned,reason,message}`，启动失败不回滚频道配置并给重试提示；快速创建 UI 显示自动启动结果/重试启动，高级创建失败 toast 带原因。已有频道编辑保留管理员手工 stop 的 `desired_state=off`，仅当配置 enabled 显式变化时才同步期望状态。legacy 新建模板同步为 `#enabled true`。
- **follow 输出统一使用最终 channel_id（2026-12-28 上线问题修复）**：`RuntimeContext` 新增 `channelId`/`withChannelId()`；`ReconcileEngine::planRaw` 支持传入最终 channel_id（`saveConfig`、快速创建预检显式传入），`planChannel`/`reconcileOnce` 用状态库最终 ID，`bin/tvatask` 同规则；`Plugin` follow 目录/URL 使用上下文 channel_id（仅缺失才回落名称派生），删除清理继续按同一 channel_id。测试覆盖显式自定义 ID、自动派生、同名不同 ID 规划、删除/同名重建沿用持久化 ID。
- **总览资源版本与紧凑图卡（2026-12-28 用户反馈）**：`View::assetUrl()` 用内容 sha256 前 12 位给 `app.css`/`app.js` 加 `?v=`（layout 与登录页均覆盖）；主机图卡默认 2 列（2×2 两行）、≤759px 1 列（初版宽屏 4 列已按用户后续反馈取消），canvas 100px、卡片 padding 9/10/6、当前值 16px、标题 12.5px、脚注 10.5px；SVG 高度按容器实测，保留范围切换/3s 轮询/隐藏暂停/hover/空态/≥80% 高亮。
- **总览主机图卡布局（2026-12-28 用户反馈）**：`.host-charts` 默认改为 2 列（2×2 两行），≤759px 保持 1 列；移除宽屏 4 列与 1279px 断点；保留 canvas 100px、gap 10px、紧凑字号/圆角/padding、hover tooltip、范围切换、空态、无 GPU 文案与 ≥80% 高亮；测试断言同步为 2 列/759px。
- **follow 内存输出删除清理（2026-12-28 线上验收修复）**：`TmpfsManager::channelMemoryOutputs()` 对 `pathMode=follow` 与规划阶段同源解析（读取 publish.json 设置，按最终 channel_id 推导内存根），不再依赖显式 `storage.mode`；`clearChannelDir`/`removeChannelDir` 支持传入解析根并校验 mount/频道 ID/符号链接边界；`ControlServer::stop`/`deleteConfig`（删除前先取最终 channel_id）与 `ReconcileEngine` 禁用清理统一使用最终 ID 与实际根；补显式 channel_id+follow memory 删除、自动派生、同名重建与邻目录保护测试。
- **服务访问协议与证书（2026-12-28 用户要求；实现中/未验证）**：新增 `src/Kernel/PublishTls.php`；`PublishSettings` 默认/解析/校验 `protocol=allow|redirect|https_only` 与 `tls`（默认 `https_port=18443`、`mode` 按 file>acme>internal 推导为只读并记录原因、`domain/email/cert/key/hsts`，PUT 不能强选 mode）。校验含端口范围与 18100/专用流端口/8080/8081 冲突、端口可绑定、证书/私钥成对、可读/格式/有效期/域名匹配/私钥仅属主可读、ACME 域名+邮箱+80/443+部署未 `auto_https off` 前置；字段级错误码 `publish.protocol.*`/`publish.tls.*`；私钥内容不回显。新增只读 `POST /api/v1/publish/tls-check`（控制面 `publish.tls-check`）；`PublishFragment` 在 HTTP 站点生成协议区（redirect 308 / https_only 403，仅流路径）与 HTTPS 独立端口站点块（internal 由控制面生成带 SAN 的本地自签证书并以 `tls cert key` 加载（`var/state/tls/internal-{cert,key}.pem`，私钥 0600；SAN 覆盖 localhost/127.0.0.1/::1/本机主机名与接口地址，可用 `TVA_INTERNAL_SAN` 或 `publish.internal_san` 追加；解决无主机名 catch-all 的 `tls internal` 不签发 leaf）、file `tls cert key`、acme 显式 TLS；同映射/访问策略、独立实例前缀、可选 HSTS、不含管理面），专流端口同样应用协议；`PublishAccessSync`/`PublishFinalizer` 传入设置并按协议自测 308/403；服务访问页新增「证书与协议」卡片（协议、HTTPS 端口、域名/邮箱/证书/私钥路径、模式/原因、重新检测、保存）与入口协议标签/HTTPS URL。**本地临时 Caddy 已实测**：显式内部证书下 IP/SNI/未知 Host 握手成功，HTTPS afc public 200、custom 非允许来源 403、intranet 回环 200、`/admin` 404、HTTP 18090 正常；**未验证**：真实生产 Caddy 重启/自测、外部 18443 可达与浏览器信任该自签证书、ACME 真实签发、失败回滚真机；ACME 当前部署未就绪（`auto_https off`、80/443 未放行）按预期预检失败。
- **服务访问新口径与默认发布静态根（2026-12-28 用户确认；实现中/未验证）**：固定 18100（HTTP）/18443（HTTPS）为同一完整管理站点（管理界面/API/静态资源/流发布路径；18443 由克隆 HTTP 站点生成并加 `tls` 默认自签证书）；服务访问移除证书管理（`publish.tls`、证书模式推导、`publish.tls-check`、证书字段/UI）、移除独立流端口 `publish.port`（旧输入忽略、不再渲染专用流端口站点）；`publish.protocol` 改为 `both|http|https`（旧 allow→both、redirect/https_only→https；https 时 HTTP 流 308 跳转，http 时 HTTPS 流 403，管理面不受限）；新增 `publish.access.stream` 与 `publish.access.admin`（IP/CIDR allow/deny，deny 优先、allow 为空=全部允许，本机回环与 `/api/v1/health` 探活放行；渲染全局流 ACL + 例外入口自身策略 + 管理 ACL）；默认发布改为静态根视图（`var/state/publish-views` 符号链接白名单，默认 public 入口走静态视图；intranet/custom/手动/旧兼容入口为例外走受管片段；默认频道增删/发布/取消只更新链接，片段与规则不变时不重写不重启）；默认访问策略为 public（空 allow=全部允许、deny 优先）。默认自签证书文件 `var/state/tls/internal-{cert,key}.pem`（0700/0644/0600，管理员可手工替换，缺失/过期自动生成）。测试：临时副本（完整权限，含 /dev/shm）**1294 passed / 6 failed**（失败均为已知 t303/w74 时序；沙箱无 tmpfs 权限时另有 w77 等环境项）；新增断言覆盖协议/ACL 校验、默认自签证书、默认简单频道 public 自动映射与 none/抑制排除、静态视图无片段变化、双站点协议与 ACL 渲染、服务访问 UI/API 无证书/端口字段。QA 阻断修复：静态根改为按路径正则匹配的嵌套 route 作用域 root（不再污染站点 root）、精确保留路径排除（/api1 等合法 ID 不被排除或绕过）、全局 ACL 改用 Caddy 原生 remote_ip + not remote_ip 回环豁免（不丢弃含回环的 deny CIDR）、recomputeAutoAccess 保留既有 intranet/custom、管理 ACL 豁免 /api/v1/health 与 /admin/api/v1/health、畸形嵌套 ACL 返回 422、defer 阶段不再提前应用视图（finalizer 失败不残留）、remote_ip 降级渲染可判定 unchanged、拒绝新建 dedicated-port。真实临时 Caddy + install-site.sh 模板已验证 /admin、/assets、/、/nonexistent、静态 chan1、api1、例外 aodhd/custom1 及 HTTP/HTTPS ACL/协议/deny 0.0.0.0/0/管理 health 豁免。**未验证**：真实主机 18443 全站点管理面/静态根与 ACL、真实浏览器、ACL 公网来源、真实主机迁移与首次 apply。
- **最后一轮 QA 复核修复（2026-12-28；未提交/未推送，生产未动）**：
  - **自动入口策略不再被手动入口覆盖（阻断 FAIL）**：`recomputeAutoAccess` 改为不写回；`savePublish` 编辑自动入口不再复制手动策略；`publishAccessPolicyFor` 只沿用旧自动入口自身策略，新建自动入口默认 public；`PublishMapping::mappingEntries` 派生入口补 `auto_publish=true` 并在派生层优先手动策略（`ControlServer.php:942`、`:964`、`:1881`；`PublishMapping.php:410`）。测试覆盖 intranet 自动入口 + 手动 public 增删后仍 intranet、public 自动入口增删手动 intranet 后仍 public、重建策略保留与新建默认 public。
  - **例外 ACL 先于协议**：`render()` 规范顺序为流 ACL → 访问控制（含单条目例外）→ 协议 → 映射 → 静态根 → 管理 ACL；新增 `arrangeManagedRegions` 整理旧片段顺序、`replaceNamedRegionAfter` 把 HTTPS 克隆的协议块插在访问控制之后（`PublishFragment.php:119`、`:140`、`:958`、`:992`）。真实 Caddy + install-site.sh 模板（临时端口 18947/18443，`/tmp/prodlike-render2.php order`）实测：`protocol=https` 且全局流 ACL 允许所有时，HTTP 回环/LAN `/custom1` 返回 **403**（不再先 308），`/aodhd`（intranet 允许）与静态 `/chan1` 返回 308；HTTPS 回环 `/custom1` 403、`/aodhd`/`/chan1` 200。
  - **保留前缀**：`RESERVED_SEGMENTS` 扩充 `login/logout/signin/account/channels/system/monitor/profiles/services/plugins`，`defaultPath`/别名不再与站点应用路由冲突（`PublishSettings.php:27`、`:175`）。
  - **静态视图准入收紧**：仅 `auto_publish=true` 且明确 `public`、无 allow/deny 的自动入口进入静态视图；手动 public 与 `access=inherit` 保持例外（`PublishStaticViews.php:147`）；派生映射入口补 `auto_publish=true`。
  - **缺 `root *` 安全回退**：`plan(..., siteFile)` 经 `siteSupportsStatic` 判断，站点片段缺少 `root *` 时全部入口保留在 exceptions 走例外映射，不提前从例外移除（`PublishStaticViews.php:40`、`:130`；`PublishAccessSync.php:177`、`:395`）。
  - **受管区块清理**：传入 `publishSettings` 时即使新渲染为空也重写/移除管理 ACL、流 ACL、静态根与协议区块，避免清空 ACL 或退出静态视图后旧区块残留继续生效（`PublishFragment.php:94`、`:122`）；新增断言覆盖清空后区块移除且入口回退例外映射。
  - **悬空 HLS 别名导致首次自动发布失败（线上 E2E FAIL）**：`PublishFragment::containsSymlink` 改为逐链接安全判定，**兼容别名只允许单段相对文件名**（`^[A-Za-z0-9._-]+$` 且不含 `..`；`master.m3u8 -> playlist.m3u8` 悬空也放行）；绝对路径、`..`、反斜杠/多段路径、盘符、目录自身、中间 symlink/链接链、realpath 落在目录外一律拒绝（`PublishFragment.php:766`、`:797`）。`publishPathCheck` 与 `validatePublishEntries` 复用该判定。测试：悬空别名/真实别名通过；relative/absolute/directory/dangling/`C:x`/反斜杠+`..`/中间 symlink+`..`/指向目录自身/自指链接/链接链拒绝，并覆盖“目标创建后仍拒绝”（`run.php:4972`–`:5029`）；`config.save` 新建频道时输出目录含悬空别名自动发布成功并清理（`run.php:11915`）。
  - **清理**：`PublishStaticViews`/`PublishSettings` 过时注释已更正；`PublishTls` 标注历史证书管理方法不再被调用；dedicated-port 历史列表/详情显示“已取消/需迁移或删除”，`applyPublish` 对非子路径入口返回 `publish.deprecated` 迁移提示（`View.php:1857`、`:1894`、`:2094`；`ControlServer.php:2057`）。
  - **测试**：本沙箱临时副本 `tests/run.php` **1294 passed / 11 failed**；失败均为环境/时序项（t303 4 项、插件 remove/failed installs 2 项、w74 history 2 项、w77 /dev/shm 夹具 2 项 + 1 异常中断），无本方新增失败；本轮新增 6 条断言全部 PASS（`C:x`、反斜杠+`..`、中间 symlink+`..`、指向目录自身、自指链接、目标创建后仍拒绝；悬空别名/真实别名与创建频道悬空别名自动发布仍 PASS）。`node --check app.js` 与改动 PHP `TOKEN_PARSE` 通过。完整权限（含 /dev/shm）的上一轮基线为 1294/6（t303/w74 时序）。**未验证**：真实生产迁移与首次 apply、真实主机 18443 全量管理面/公网 ACL、浏览器视觉。
- **验证（2026-12-25 及 2026-12-28，历史口径）**：当时临时副本 `tests/run.php`（完整访问权限，含 /dev/shm）**1297 passed / 6 failed**（内部证书修复后；失败均为已知 t303/w74 时序）（本机沙箱禁止写 tmpfs 时为 1276/9；失败均为已知环境/时序：w74 历史采样时序、w77 /dev/shm 夹具、t303 时序、插件目录；本轮新增/更新的 TLS 协议、证书推导、片段渲染、tls-check、主机图卡 2 列、follow memory 删除清理断言均 PASS）；更早一轮 **1257 passed / 19 failed**（另一轮 1252/22；失败均为已知环境/时序：t303/w47 时序抖动、w74/w77 tmpfs 与 HTTP 夹具、插件目录、历史采样；无本轮新增失败路径）；新增 finalizer 失败回滚（重启/自测）、spawn 失败回滚与失败响应、代次/队列跳过、设置变更、历史频道、自动入口编辑/删除/继承与撤销、suppressed 状态与手动曝光/per-output URL、none 清理失败与 none 重试、pending 超时、非法策略、策略冲突 UI、各写路径 spawn 失败响应、新建频道自动启用/启动/显式停用/管理员停止意图、主机采样差分/迁移/降采样/保留清理/空态/总览 UI 与 API 接线断言全部 PASS。`node --check app.js` 与改动 PHP `TOKEN_PARSE` 通过。**未验证**：真实主机 `/opt/frampp` 站点写入、真实 FrankenPHP 重启/自测、真实浏览器点击、真实主机 GPU/网络链路与 ffmpeg 出流。

## 1. 项目定位

`live-transcoder` 是 `streaming2026` 的第一个子系统：把 RTSP / RTMP / SRT / HTTP / UDP 等源流，通过 ffmpeg 转码为 HLS、DASH、FLV、RTMP、UDP、文件等输出，并提供单机可对账的运行时、健康检查、质量检查、清理与管理台。

不负责：对外分发（live-distributor）、录制/回看（recorder）、点播（vod）、CDN、DRM。

## 2. 技术栈与运行形态

- PHP 8.x（frampp），无框架；前端为服务端渲染 + 原生 JS，无 SPA 构建链。
- ffmpeg / ffprobe 作为媒体引擎；本地 Windows 开发机可能未安装，计划/预检代码在无 ffmpeg 时会给出能力警告。
- SQLite（WAL）作为唯一状态源：频道、任务、运行、事件、审计、计划快照、健康与质量采样。
- Web 只读查询直接读 SQLite / tvlist；所有写操作经控制面 `ControlClient` → control socket → `ControlServer`，保证单写者。
- Linux 控制面默认 `unix://var/run/transcoder.sock`；Windows 自动回退 `tcp://127.0.0.1:18199`。
- 管理台鉴权：目标为**用户名 + 密码**登录（Session + CSRF），凭据本地哈希存储、口令不落日志，暂单用户；密码初始化/重置走 CLI（`user:init` / `user:passwd`，见 02-tasks.md T4-16/17）。**当前实现仍为单一 Token 登录**（`HttpKernel::login()` 比对 `config.api.token`），用户名密码改造未落地。
- API 鉴权：`Authorization: Bearer <token>`，默认 `dev-token`（`TVA_API_TOKEN` 覆盖）；token 与登录口令分离。

## 3. 目录结构

```
live-transcoder/
├── bin/            # tvatask（CLI）、transcoderd（常驻守护进程）
├── config/         # app.php、plugins.php、encoding-params/、tvlist/
├── public/         # index.php 入口、assets/app.css、assets/app.js
├── src/
│   ├── Contract/   # ChannelConfig、TaskPlan、ProcessSpec、插件接口
│   ├── Kernel/     # ConfigLoader/Validator、Planner、Reconcile、Supervisor、Health/Quality、AlertEvaluator、App
│   ├── Infrastructure/ # StateStore、Migrator、ProcessBackend、ProfileRegistry、Cleanup
│   ├── Control/    # ControlClient / ControlServer
│   ├── Http/       # HttpKernel（路由/鉴权）、View（服务端渲染）
│   └── Plugin/Transcode/ # transcode 插件与 Schema
├── tests/run.php   # 单文件全量测试（含控制面、告警）
└── var/            # state/、log/、media/、run/
```

## 4. 架构与数据流

1. `ConfigLoader` 解析 `config/tvlist/*.tvlist` → `ChannelConfig`（含 digest）。
2. `Planner` 按插件生成 `TaskPlan` / `ProcessSpec`，`PreflightRunner` 产出预检结果。
3. `ReconcileEngine` 对比期望/观测状态，`Supervisor` 通过 `ProcessBackend` 拉起/停止进程组，写入 SQLite 与事件。
4. `transcoderd` 常驻循环：租约续期 → reconcile → 健康采样 → 质量检查 → 清理；控制面处理写命令。
5. `HttpKernel` 读取 SQLite/tvlist 提供 API 与页面；写动作转发控制面；`AlertEvaluator` 按状态库实时评估告警。

## 5. 本地开发与验证

本机（Windows）PHP 路径示例：

```powershell
$php = /path/to/php    # 用本机 PHP；Linux/WSL 验收以系统或 FRAMPP 的 PHP 为准
```

启动 Web 管理台（默认端口 18100）：

```powershell
& $php -S 127.0.0.1:18100 -t public public/index.php
```

启动守护进程（控制面 Tcp 18199）：

```powershell
& $php bin/transcoderd --skip-preflight
```

常用验证：

```powershell
& $php -l src/Http/HttpKernel.php     # 单文件语法检查
& $php tests/run.php                  # 标准版 794 项全绿（0.6.0 发版验收，Chief WSL 实跑并复跑）；Windows 不作为验收环境
curl.exe http://127.0.0.1:18100/api/v1/health
```

本地已实测：管理台 `http://127.0.0.1:18100`（Token `dev-token`），控制面 `tcp://127.0.0.1:18199`，`/api/v1/health` 返回 `daemon: true`。

Linux 验证环境用 `本地 WSL + frampp 运行时`（WSL + frampp，PHP 8.5.9、系统 ffmpeg 9.0），真实转码与控制面 socket 均在此验证，见 本地 Linux/WSL 验证记录（不随仓）。

## 6. 开发约定（必须遵守）

- 写操作只走控制面：新增写能力时在 `ControlServer` 注册 action，HTTP/CLI 经 `ControlClient` 调用；禁止在 Web 层直接改 tvlist 或写状态库。
- 配置保存：先解析/校验/dry-run，`.staging` + 原子替换；带 `if_digest`，冲突返回 409；删除归档到 `config/tvlist/.archive`。
- 错误码统一：400 / 401 / 404 / 409 / 422 / 503。
- 状态权威：页面与 API 的运行状态来自 SQLite，不做推断或缓存伪造。
- 进程管理：身份三元组（pid / start_ticks / boot_id）判活，进程组 TERM → KILL；禁止 shell 拼接与 `eval`。
- 配置与注释使用简体中文；改动尽量最小、可测试；测试新增用例后必须跑 `tests/run.php`。
- 不引入新依赖/框架；管理台复用现有 `public/assets/app.css` 与 `app.js`。

## 7. 当前进度（2026-12-13 校准）

> **校准原则**：以代码为准，逐项标「已验证 / 未验证 / 未落地」，附文件与函数证据；不再用「基本完成/大部分完成」。完整三态证据见 [02-tasks.md 进度快照](02-tasks.md#进度快照2026-12-06-校准)，UI 逐页对照见 [03-ui-design.md 第 9 节](03-ui-design.md#9-原型设计-vs-实现现状2026-12-06-校准)。
> 下列「已完成」仅指**有代码证据且经真机验证**的能力；运行态结论以 `本地 Linux/WSL 验证记录（不随仓）` 的 WSL 验证为准（Chief 独立复跑）。

### 已完成（已验证：有代码/函数证据）

- 核心契约、tvlist 解析、Schema 校验、编码参数 `name@N` 版本化、能力探测与预检。
- 计划与执行：多输入/多输出、HLS/DASH/FLV/RTMP/UDP/文件、`encode-unit`（tee 合并）与 `per-output`、水印滤镜、动态水印计划。
- 运行时：SQLite 迁移/WAL、租约与 fencing token、任务/运行/事件/审计/计划快照、`reconcile`、进程组启停、退避、**定期重启（`Supervisor::scheduledRestartDue()`/`nextRestartAt()`，进程级到期触发 `restart.scheduled`）**、日志清理、预览图清理。
- 健康与质量：`HealthEngine` stall 采样与降级、`QualityProbe`/`QualityEngine` 质量检查与采样；**T4-26~29 已落地（`793f952`）**：`QualityEvaluator` 多方法指标（segment/manifest/growth/progress/artifact/process）+ 1×/2×/3× 分级与连续升级/恢复、`health_aggregates` 1m/1h 桶、`incident_logs` 故障首尾快照；列表质量列、健康页质量卡、监控 24h~90d 质量历史、日志页快照与下载。
- 控制面（`ControlServer::dispatch()` 共 13 个 action）：`ping`、`channels`、`status`、`plan`、`health`、`start`、`stop`、`restart`、`config.save`、`config.delete`、`quality.check`、`reconcile`、`doctor`，`request_id` 幂等。设计文档 6.3 中的 `channel.*`/`source.*`/`profile.*`/`publish.*`/`query.*` 未落地。
- HTTP API（约 12 端点，以 `HttpKernel::handleApi()` 为准）：`/api/v1/health`（公开）、`metrics`、`alerts`、`alert/check`、`system`、`channels`、`events`，以及 `/channels/{name}` 的 `plan/health/quality/events/validate/config(GET|PUT|DELETE)`、`actions/start|stop|restart`、`quality-check`。`/overview`、`/schema`、`/drivers`、`/playlist`、`/runs`、`/logs`、`/previews`、`/profiles*`、`/publish*` 未落地。
- 监控与告警（本次新增）：
  - `src/Kernel/AlertEvaluator.php`：daemon 离线、频道 FAILED/QUARANTINED、DEGRADED、stall 超阈值、最新质量失败；实时计算，不落库。
  - `GET /api/v1/metrics`：频道/任务计数、每频道最新健康与质量、磁盘剩余（不可用显式标注）。
  - `GET /api/v1/alerts`：告警列表与计数。
  - `GET|POST /api/v1/alert/check`：无 critical 返回 200，否则 503，供 spug 轮询。
  - 管理台 `/monitor`：告警表、KPI、频道指标与最近事件，导航新增“监控”。
- 管理台：登录、总览、频道列表/详情（概览/健康/质量/配置）、新建频道与保存前预检、系统页、监控页。
- 真实媒体环境联调修复（2026-12-06，Linux + ffmpeg 9.0）：
  - **GOP 跟随切片时长**：`gopArgs()` 按 `segment × fps` 下发 `-g/-keyint_min`；此前 segment=2 实际切出 10 秒。
  - **启动依赖门控**：`Supervisor::startReady()` 使用此前空置的 `dependsOn`，并可声明 `awaitPlaylist`；预览任务等 playlist 有切片后才启动，不再冷启动 exit 254。
  - **质量检查就绪判定**：`QualityEngine::targetReady()`，playlist 无切片时跳过，冷启动不再误报 `quality.failed`。
  - **控制面 socket 残留**：`ControlServer::open()` 改用 `file_exists()` 清理，修复守护进程重启后因残留 unix socket 启动失败。
- 测试：公开树 `tests/run.php`（标准版）**944 项检查全绿（944 passed / 0 failed）**，root 下含真实 tmpfs 用例 **947**（2026-12-17，0.6.2 发版验收 24/24；**Chief 在 WSL 实跑**）。当前发布 0.6.2 发版验收 **944**（root 947）；上一版 0.6.1 发版验收 **832**（Chief 在 WSL 实跑，24/24 项，含 2 条许可部署断言）、0.6.0 发版基线 **794**。商用插件测试在私有仓，不计入本数。历史：786（0.6.0 中间态）、642、系统页 573、0.6.0 安装 539、0.5.3/0.5.2 538、0.5.1 535、0.5.0 530、0.4.0 520、0.3.1 发布 605。
- **0.6.0 P2 能力（已验证部分）**：fMP4 输出（`b443f0e`，`hls.segmentType=fmp4`，实测出流 + `ffprobe` 解析）；按需转码（`7d45184`，无请求不占编码、空闲超时停止）；响度归一化（`b443f0e`，`off/ebu/dialnorm` + loudnorm）；缩略图/雪碧图与源预检（`3df2cde`）。**限制逐条写在 02 T6-01~04 与 11 §2.1，改文档时不得省略**。
> **环境限制（非产品缺陷）**：**Windows 不作为验收环境**；本机 Windows PHP 8.3.14 跑到 T4-71 门禁测试段（`tests/run.php` 约 3278–3330 行）会挂起、需手工结束，验收以 Linux/WSL 为准，不影响任务状态。
- **编码参数编辑器已补全（`2c32eeb，T4-40）**：`EncoderCatalog` 提供厂商友好名（NVIDIA/AMD AMF/AMD VAAPI/Intel QSV/Intel VAAPI/Apple/CPU）与编码器三态（verified/detected/absent）；视频/音频编码器改下拉并按能力过滤，absent 置灰、detected 标注未验证；video 支持码控 bitrate/cbr/vbr/crf/cq、maxBitrate/bufSize、preset/profile/level/GOP/tune/x264-x265 参数，音频支持采样率/声道/布局/响度；保存前校验非法 preset/profile/level/CRF。Linux 实测 argv 与输出 1920x1080/aac 48000。
- **文字水印与多水印项已落地（`2c32eeb，T4-41）**：`watermark.items[]` 支持 image/text 混排，图片沿用轮换/随机位置，文字用 drawtext（内容/字体/字号/颜色/背景框/透明度/九宫格位置/行距/时间窗），缺字体或 drawtext 不可用时 plan 报错；兼容旧 `watermark.files` 写法。Linux 用真实 ffmpeg 叠加红图+白字并通过帧亮度校验（图区 YAVG 81 对 16、文字区 YMAX 235 对 16）。
- **批量切换版本已落地（`2c32eeb，T4-42）**：`profile.assign` 支持 `channel=all`，遍历全部引用该参数的频道/输出，逐频道落盘并滚动重启，返回每频道结果；部分失败不回滚已完成项，审计记录 all。Linux 经真实 API 验证 updated=2、逐条结果与 tvlist 落盘。

### 部分完成 / 未落地 / 已知限制

- 管理台为自研样式（未引入 AdminLTE，原型也不依赖 AdminLTE）。**2026-12-07 复核**：编码参数页、服务访问页、频道详情 11 tab 已落地（`HttpKernel` 路由 + `View` 渲染，见 03 第 9 节）；仍缺批量操作；监控页无历史曲线/自动刷新/立即采集。运行态未验证。
- **登录改造已落地（代码）**：`AdminUserStore` 以 `password_hash(..., PASSWORD_BCRYPT)` 存哈希、`password_verify` 校验；`bin/tvatask user:init|user:passwd` 初始化/重置；改密递增 `auth_version` 使旧会话失效。Linux 验证由实现方完成（登录链路完整）。
- **T4-19 展示层收敛已落地（`84cbc0d`，T4-19b 收尾 `ba30608`）**：列表/详情去 digest、配置与转码的 argv 进「诊断信息」折叠、原始 tvlist 进「高级模式」折叠、系统页 listen/paths 进诊断折叠、概览去 plan digest/spec_hash；35 个按钮与 `data-action` 审计无静默项。
- 水印真实素材运行验证已完成（T4-41，`2c32eeb）：真实 ffmpeg 图片+文字叠加、帧亮度校验通过；deep 质量检查已在 Linux 用真实 ffmpeg/ffprobe 验证通过（已验证）。
- **0.6.2 改动（2026-12-17 已发布，core 944/root 947）**：① 安装默认不装 systemd（`install.sh --supervisor` 默认 `none`，提示 `bin/start.sh|stop.sh|status.sh`；显式 `systemd|systemd-user|auto` 才装；`none` 冒烟非 strict；PHP 路径记 `var/state/php-path`；`upgrade.sh` 无 unit 用脚本启停，`0dcda6e`）；② HLS 过期切片删除（`delete_segments` + `-hls_delete_threshold`；`outputs[].deleteThreshold` 1–100 默认 3，0 拒）与默认输出 `<paths.media>/hls/<频道名>`（`fe53b04`）；③ 周期兜底 `cleanup.segments`（`segment_sweep_seconds` 默认 300s，0 关闭，启动先跑一次；只扫 hls/dash；引用不删；`init.mp4` 不删；事件 `storage.sweep`，`a2cbeef`）；④ 预览/雪碧图保留期（`preview.retention` 默认 6h，雪碧图每扩展名保留最新一份；事件 `storage.preview_sweep`，`b08145b`）；⑤ `hls.initTime` 默认 1s（0<initTime<segment 生效，`-hls_init_time` + `-force_key_frames`，**生效时去掉 `append_list`**；实测 18.65s→3.91s，`5879e57`）；⑥ tmpfs 存储配额与保护 T4-46（`storage.type/root/maxBytes/maxAge`；5s 80/90/95 与暂停/恢复；准入 capacity；系统页内存盘卡；`9396244`）。**限制**：不检查 inode、依赖 Linux `/proc/mounts`、95% 按 maxBytes 估算、保护仅任务行、initTime 生效去 `append_list`。
- **0.6.1 修复三项限制 + 两个发版问题（`1189f4c` + `9af1a53`，2026-12-13 已发布，core 832）**：① **multi-pass 收敛**——根因是 pass1 的 `-an` 使两遍输出流集合不同（音频早于视频时 `-r` CFR 只在 pass2 补帧，帧数差 1–2 致 mbtree 统计不足、退出码 187），修复为 pass1 不再 `-an`，同一素材连续 20 次全过；仍默认关闭、仅文件型单输出，直播/多输出 422；② **雪碧图 `sprite.refresh`**（`off` 默认 / `60s` / `5m`）周期刷新，同频道最多一个批处理、失败走原退避且不判 DEGRADED，间隔无下限保护；③ **按需转码冷启动**——空闲停止清理输出根下 playlist/切片（不递归、保留 `preview/` 与雪碧图），手动停止不清；空闲期请求 404，经访问日志唤醒 2–4 秒后重试 200 且 `EXT-X-MEDIA-SEQUENCE` 全新；`503+Retry-After` 需站点片段参与，未做。④ **隔离任务人工恢复**——`task.retry`（控制动作 + CLI `tvatask retry` + API + 管理台按钮），清失败计数与窗口后立即 reconcile；`restart` 不清隔离，返回 `quarantined=true`+`retry_hint`；迁移为历史空窗口行补 900s（`task.quarantine.backfill`，幂等）。⑤ **发布「未发布」语义**——默认不自动发布；未发布时 `/live/<id>/` 404 属预期，入口标 `unpublished`、`errors=0`、给一键发布；`INSTALL.md` 补发布说明节。
- **仍未实现（0.6.1 之后）**：LL-HLS（本机 ffmpeg 8.0.1 无 `-hls_part` 等低延迟参数，只有「明确报不支持」路径）；**按客户端能力选档**（依赖多档输出，ABR 属商用插件）；雪碧图管理台入口；`systemd-user` 真机验证、服务收 TERM 偶发 SEGV。
- 源池/主备切换、运行期受限重写、孤儿回收、tmpfs critical 保护未实现。
- 服务访问（HLS/DASH 子路径、独立端口、IP/CIDR 访问控制）与 `caddy-access` 未实现。
- **兼容模式（旧版绿色界面，迁移用）已落地（`41b9b1a`）**：入口、列表、单/全部启停、增改删、日志；英文旧样式，资产复制自 old（哈希一致）。当前路由 `/legacy`，**2026-12-08 起迁 `/admin/legacy`**（T4-44）；见 03 第 5.9 节与 02 T4-20~22。
- **修改密码页与登录页重置提示已落地（`41b9b1a`）**：`/account/password` 校验旧密码（控制面 `user.passwd`）+ 登录页「?」提示 CLI 重置；改密后旧会话失效。见 03 第 5.10 节与 02 T4-23。运行态以实现方 Linux 回报为准。
- **测试信号源与本地文件源已落地（`c090973`，T4-24/25）**：`inputs[].kind=test`（lavfi + drawtext 时间码 + 正弦音频）、`file://` 与 `loop`（`stream_loop -1`）、存在性预检。端到端 8 项已验证。
- **输出质量评估已落地（`793f952`，T4-26/27）**：六类指标、1×/2×/3× 分级、连续 3 次升级/2 次恢复、冷启动宽限、unknown 不告警；任务 `quality_*` 字段、样本 `metric/value/threshold/factor`、列表质量列与健康页质量卡、API 字段。筛选/排序与“异常优先”排序仍待补。
- **长期质量历史已落地（`793f952`，T4-28）**：`health_aggregates` 1m/1h 桶（7d/90d 保留、每小时清理），监控页 24h/7d/30d/90d 窗口，断档断开；“点选跳事件/故障日志”未接。
- **ffmpeg 故障日志快照已落地（`793f952`，T4-29）**：`incident_logs` 首 50 行+末 200 行（≤64KB），spawn 失败/异常退出/质量 critical 触发，保留 50 条/30d，日志页展开与下载；`log.ffmpegLevel` 可配尚未接。
- **文案清理已落地（`8e051cf`，T4-30）**：9 个管理页动态扫描无 SQLite/控制面/reconcile/if_digest/argv 字样，`Server` 头已移除（T4-50）。
- **频道 ID 已落地（`30b894f` + B 档 `254017b`）**：`ChannelId` 名称派生（4–12 位、保留名拒绝、冲突加摘要）、`ChannelIdResolver` 占用集、`channels.channel_id UNIQUE`、历史回填；创建可指定且**创建即落库**、不可变（`channel_id.immutable`）、`#id` 仅备注。`cctv1/demo` 保持可读。**发布地址展示/复制已落地**（`/live/<id>/`）；根路径兼容、独立端口、`svc-<id>-...`、`media/<id>` 输出目录与旧入口提示仍未落地（T4-32）。C 档（改名/旧 ID 历史）未实现。
- **输入协议/高级参数部分落地（`0d533bb`，T4-33）**：format 覆盖、rtsp_transport、UDP buffer、rw_timeout、protocol 预检；probesize/-ss/-t/硬解/重连与独立“改协议不改路径”断言未做。
- **多输入角色部分落地（`0d533bb`，T4-34）**：role video/audio/data + 按角色 map；`failover.mode=sequential` 仅用活动输入；运行时按 ordinal 逐个重试留 T3-02/07。
- **输出模型部分落地（`0d533bb` + `3b24b9b` + `8a66f80` + `53ed74b`，T4-35）**：自动命名、默认发布路径、image2 图片序列、profile 下拉；单码率 `playlist.m3u8` + `master.m3u8` 软链别名；**ABR 主从已落地**（`abr.enabled` + `abr.renditions.M.profile`，单进程 `-var_stream_map`、`-master_pl_name master.m3u8`、`rendition_%v.m3u8`）。**仍未落地**：发布 URL 对 ABR 频道仍生成 `playlist.m3u8`（应 `master.m3u8`，下一步提交）；Linux 真实双档出流与客户端选档未验证；多输入 + ABR 仅 warning、额外输入不进各档；已持久化的 dedicated-port 老入口需重新保存发布才改名。
- **HLS 极简模式部分落地（`0d533bb`，T4-36）**：`#hls.simple` 默认 segment/list/路径；独立三步向导未做。
- **加密流（T4-37，2026-12-31 方案方向已明确；待技术验证与细节确认，未排期、未实现）**：AES-128 先行、CENC/DRM 暂缓；源站 tva-live-transcoder 负责 HLS AES-128、随机密钥带 key id/版本、手动/定期轮换与旧 key 余量、密钥文件 webroot 外/0600/不进包/备份/日志/审计明文、管理台状态/轮换/审计与管理员预览取 key；源站 key URI 明文或特别 IP 访问控制（建议仅 relayer IP）；边缘 tva-live-relayer（规划中，未开发）负责用户鉴权、按用户重写 m3u8 的 key URI 到受保护 key 端点（含 ABR variant 会话保护）；先 POC 再 AES-128 MVP；测试机 ffmpeg HLS muxer 列出 `-hls_key_info_file`/`-hls_enc*`/`periodic_rekey`，ABR 多档/fMP4/轮换周期/Caddy 路由/真实播放待验证；待确认项见 04 §3.20、02 T4-37。
- ~~频道生成工具未实现~~ **已落地（`d94a5ff`，T4-38）**：`capture:udp`/`probe:stream`、`inputs[].streams[]`（PID+流索引→`-map 0:<index>`）、停用草稿、tshark 缺失明确降级；控制面执行，Web 不跑 tcpdump。
- ~~运行期钩子未实现~~ **已落地（`d94a5ff`，T4-39）**：`hooks[]` 四阶段由 Supervisor 执行，argv 直传不经 shell，限 hooks 目录并拒绝符号链接/`..`、属主与权限校验、超时终止进程组、fatal 阻止启动并写事件+快照。
- ~~编码参数编辑器不完整~~ **已补全（`2c32eeb，T4-40）**：厂商友好名与编码器三态、视频/音频编码器下拉、码控细分、preset/profile/level/GOP/tune/x264-x265、音频布局/响度；GPU 设备级判定已由 **T4-49（`bf457de`）** 落地（本机无 GPU 时 `nvidia`/`intel-qsv`/`vaapi` 均 `absent`、UI 置灰「当前机器不可用」、`cpu=verified`）；真机厂商识别与硬编实跑仍待验证。
- ~~批量切换版本未实现~~ **已落地（`2c32eeb，T4-42）**：频道下拉含「全部频道」，按引用批量切换、逐频道报告、部分失败不回滚。
- **发布阻断已解除（`484e814`+`42bcc96` T4-43，`286d2a7` T2-22，`7f7f65b` T4-45 最小闭环）**：入口状态由真实 HTTP 探针判定、`/live/<channel_id>/` 已映射、访问规则经受管区块下发且支持 backup/validate/restart/自测/回滚。根路径兼容与 `dedicated-port` 仍未做。
- **管理面已迁 `/admin`（`3d449e7`，T4-44）**：`/admin/*` 与 `/admin/api/v1/*`，根路径留给媒体。
- **发布模式未实现 root-compat/live-path**：当前入口路径自定义，未按 `/<id>/`（单码率）与 `/live/<id>.m3u8` 约定生成；单码率文件名已是 `playlist.m3u8`（`3b24b9b`），ABR `master.m3u8` 尚未生成；保留名未拦截（T4-45）。
- **运行输出：完整命令 / 完整输出 / 输出记录设置 / 退出原因（T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`））；2026-12-18 按用户要求调整）**：高级模式频道详情新增「运行输出」tab（简单模式经「高级信息」），作为常用入口；提供实际完整 ffmpeg 命令（脱敏、同目录 `.cmd`）、完整输出（原始 stdout/stderr 全量、不截断/不抽样、不传 `-hide_banner`/`-nostats`）、服务器日志文件位置、运行历史、异常退出原因；全局日志级别扩展 `trace` 最高、默认 `info`，新增「保存完整输出」默认开（`log_ffmpeg_full`），频道高级配置 `log.ffmpegLevel`/`log.fullOutput` 可覆盖（保存后滚动重启、下次运行生效）；「最大程度记录」= 开 + `trace`（二次确认、提示重启与磁盘占用）；保留沿用 7 天/500MB，运行中不删、最新完成/最近异常优先保留。**技术诊断例外**：仅「运行输出」视图可显示实际 ffmpeg 命令/参数/原始日志/服务器日志文件位置，其他页面保持中性词。**已发布（0.7.0，`e1b1411` 后端 / `b4aa621` UI；提交时 WSL 1144/root 1148、1168/root 1172）；W105 真实页面冒烟通过；W109 真实站点 + 无头 Edge 159 浏览器点击走查通过（`b47f17d`，T4-79 已验证（真实站点，W109））；D1 只读展示凭据统一脱敏修复 `b47f17d`（`RunOutput::sanitizeText` 复用 `IncidentRecorder::sanitize`；可编辑表单与后端 API 语义不变，磁盘原始实例日志保留原文）；`b47f17d` 测试 WSL 1197 / root 1201**；设计见 01 §3.7、界面 03 §5.4.1、行为 04 §3.9、数据/接口 01 §6.2；任务见 02 T4-77~T4-79、12 §2.6。
- **内存优先输出与 tmpfs 初始化（T4-80~T4-84）已发布（0.7.0，`2fef0f9`）**：输出级 `storage.mode=memory|disk`（有推荐 tmpfs 时默认 memory，旧配置=disk，频道级 `storage.type=tmpfs` 兼容映射）、tmpfs 探测与 `serviceRoot` 子目录（保存 `storage.tmpfs.prepared`、启动复检/重建、挂载丢失 FAILED `storage.tmpfs.unavailable`、停止清空/重启保留/删除移除）、内存更严清理（兜底 15s/热检查 1s/`deleteThreshold` 1/窗口下限 15s）、`preview.path` 与 tmpfs 预览 ≤30m、ffmpeg HLS 选项（默认 `temp_file`+`independent_segments`/可选 `program_date_time`/拒绝项 422）、`GET/POST /api/v1/system/tmpfs*`（含 cleanup）、`tvatask doctor` 与系统页探测卡；快速创建内存默认配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）；设计见 01 §2.7.12。**限制**：`serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 仅 config/env 可改、运行设置页编辑未实现；旧频道级 `storage.type=tmpfs` 沿用 0.6.2 目录/校验。
- **频道快速配置/高级配置分层与描述字段（T4-85~T4-86）已发布（0.7.0，`a245f77`）**：新建默认仅填 5 项（频道名、频道 ID、输入地址、编码配置、描述）即可创建并自动补默认，其余在高级配置修改；展开高级配置带入已填项；编辑顶部基础字段只改输入地址/编码配置/描述、不重置高级配置；`#description` 仅展示、不参与摘要、变更不重启；`POST /api/v1/channels` 快速载荷、`PATCH /api/v1/channels/{name}/basic` 带 `if_digest`；**输出存储内存盘优先已随 B 批（0.7.0，`2fef0f9`）发布**：有推荐 tmpfs 时默认 memory（配额 `min(1GiB, 可用×50%)`、下限 `min(16MiB, 可用×80%)`、`maxAge 10m`、`deleteThreshold 1`），无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<id>`、`deleteThreshold 3`；设计见 01 §2.6.4、界面 03 §5.3.1/§5.3.2、行为 04 §4.1。
- **简单服务模式/高级模式与频道详情基本视图（T4-89~T4-91）已发布（0.7.0，`a245f77`）**：默认简单模式（浏览器记住偏好，只改界面呈现），列表基础列、5 项新建、详情按序显示切片情况、缓存大小、更新情况、更新历史记录（新增 `stream_update_history` 24h/500 条与 `service-summary`/`update-history` 接口），其余收进「高级信息」；高级模式恢复完整列/表单/11 标签页；**运行输出 T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109，`b47f17d`）**；异常状态旁「查看退出原因」已落地，简单模式经「高级信息」可达「运行输出」与原日志/运行实例页；设计见 01 §2.6.3、界面 03 §5.2/§5.4、行为 04 §3.1/§4.1。
- **外部进程可见性与预期核对（T4-92~T4-94）未实现（2026-12-18 用户要求）**：高级模式频道详情新增「进程」tab（当前涉及的全部外部进程：应有转码/运行/应有未运行/意外残留/按需短进程，PID/启动时间/脱敏命令/原因）；高级模式系统页新增「外部进程」总览（应有未运行的转码进程、意外残留、全部列表；简单模式不显示总览）；supervisor 每核验周期维护快照表 `runtime_processes`（`process_audit` 默认开、`process_audit_interval` 1–10s 默认 1s）；实际进程按登记身份 + `/proc` 复核（PID 复用防护）；按计划不运行不算缺失，启动宽限 5s/2 周期、连续 2 周期仍缺才判缺失；daemon 离线/快照过期 → 无法核验；只读不杀进程；命令脱敏。数据/口径 01 §3.17，界面 03 §5.4.2/§5.8.2，行为 04 §3.9.1，任务 02 T4-92~94，汇总 13 §2。
- **夜间通用重启与频道质量监控（T4-95~T4-97）未实现（2026-12-18 用户要求）**：全局 `lifecycle.nightlyRestart` 默认开、`nightlyRestartAt` 默认 04:00、`nightlyRestartSpread` 默认 30m；每天对运行中频道按稳定偏移滚动重启一次，跳过暂停/窗口外/按需空闲/退避/隔离/启动中/停止中并记原因，不计失败/不熔断/保留数据；频道 `restartMode`（inherit/off/interval）可自定义 1–24h 间隔（默认 6h，带抖动）；旧 `lifecycle.restartInterval`/`restartJitter` 兼容（显式非 off 用固定间隔、显式 off 保持关闭、未显式设置按新默认）；频道可选质量监控（`quality.enabled` 默认关）扩展 `segment_size`（切片大小变化，相对基线 warn 20%/bad 40%）与 `log`（日志丢包/损坏，建议开完整输出，否则提示不完整）；`quality.action` 默认 alert，仅显式 `restart` 时连续 2 次 warn/bad、冷却 30m 才触发滚动重启（`restart.quality`，不计失败/不改配置）。设计见 01 §3.15/§2.7.11、03 §5.4.3、04 §4.6、02 T4-95~97、14 文档。
- **服务访问缺省路径与存储根映射（T4-87~T4-88 / T4-98）已验证（真实站点，W105，2026-12-20，`bd4481e`；提交 `b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`；W104 修复 R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 复验通过）**：**新频道/快速配置默认输出目录跟随服务访问缺省根**（`publish.root=auto` 即内存盘优先/磁盘默认；显式根时落在该根 `<channel_id>/`，不写死 media/hls），快速配置不询问路径；高级配置/编辑显示输出目录归属与类型（服务访问子目录·缺省/额外前缀·内存盘/磁盘/自定义目录，或自定义目录用户管理、不暴露；修改路径实时校验）；修改映射受影响列表区分跟随默认与自定义目录；API 返回 `service_access`（`followsDefault/inServiceRoot/prefix/root/rootType/exposed/url`）；不在映射根下的自定义目录由用户管理、不随默认根移动。服务访问可设置缺省路径（`/` 或 `/live`，根目录 URL `/abc/playlist.m3u8`）、存储根（可用内存盘目录作为根或前缀的服务根）、额外前缀（如 `/live`）；频道高级配置自定义到映射根外的输出不生成 URL/不暴露；**实现**：`publish.port` 非 0 专用流端口片段（只含流、`/admin*` 拒绝、`publish.stream_site_fragment` 可覆盖、validate→restart→selftest→rollback）、`pathMode=follow|custom`、`service_access`（含 effectiveMaxBytes/derivedMaxBytes）、`POST /api/v1/publish/path-check`、发布状态 `mapping_state` 三态提示、follow 内存根缺 maxBytes 派生默认配额（不写回 tvlist）；设计见 01 §2.9、界面 03 §5.6、行为 04 §3.6；旧 `publish.mode` 与 `/live/<id>.m3u8`、`/live/<id>/` 保留兼容；**W105 真实站点验收已通过（2026-12-20，干净 worktree `bd4481e` + 独立真实 FrankenPHP 站点 18791/18792），可标已验证（真实站点，W105）**；旧 `publish.mode=dedicated-port` 不自动转新 `publish.port`（旧 entry 保留）；新映射入口默认 intranet；旧频道无 pathMode 不迁移；`storageMode=disk` 回退 custom；`service_access` 仅 HLS/DASH；专用片段目录需 Caddyfile import（W105 已验证）；旧 per-entry 发布不更新 `mapping_state`。
- **发布根 tmpfs 配额与频道数准入已实现（0.6.2 已发布，T4-46 `9396244`）**：`storage.type/root/maxBytes/maxAge`，5s 80/90/95 保护、暂停/恢复与准入，系统页内存盘卡；**限制**：不检查 inode、依赖 Linux `/proc/mounts`、95% 按 `maxBytes` 估算、仅任务行识别。**访问策略管理与“只输 IP 的测试”未实现（T4-47）**。
- **工具路径与 GPU 检测已落地（2026-12-11）**：T4-48 `797172e` ffmpeg/ffprobe/tcpdump/tshark/ip 可配路径与检测（`TVA_*` 优先、`config/tools.json`、非法键 422、`doctor` tool.*）；T4-49 `bf457de` 设备级探测 + `b2038a1` 系统页 GPU 卡（厂商/设备/编码器/三态）；系统页诊断补全 `42f82a9`（doctor/孤儿/诊断包、日志脱敏）、转码能力 `e77bb5b`（解复用器 + 重检）。**剩余运行设置（路径/端口 T4-75、配额 T4-46、Token 轮换 T4-50b）单独立项**。
- ~~技术栈暴露~~ **已修复（`8e051cf` + 环境侧 `header -Server`，T4-50）**：页面与响应头均无技术栈字样；系统设置页的工具路径为设计允许的例外。**T4-50b（`84f8df2`）**：API token 不再有可预测默认值（`TVA_API_TOKEN` → `var/state/api-token.txt` → 仅 `TVA_ENV=dev` 兜底）；生产未配置时 401 并给配置提示；`init-dirs.sh` 首装生成随机 token（0600，升级不覆盖）；Linux 实测 token 文件 200、错误 token 401。
- **专用流端口与两层访问策略未实现**：当前只有单一站点，无“只流、无管理”的专用端口；IP 策略未区分流访问与管理访问（T4-51/52）。
- 监控：`shared/monitor` 未引入（`shared/` 仅 README），无采样存储/规则引擎/host/网络/GPU 采集；告警为 `AlertEvaluator` 实时计算不落库。
- **安装/升级/回滚已落地（`shared/install/`）**：`check-env.sh` `6322a85`、`init-dirs.sh` `8a5d3c5`、`install-runtime.sh` `ff83642`、`install-service.sh` `d849708`（真 systemd）、`verify.sh` `5dfc9d5`、`uninstall.sh` `bb2394c`、`upgrade.sh` `59a7b5c`；**0.3.1（`8964c7d`）新增 `install-site.sh`（frampp 站点片段 + 重载说明）、`install-service.sh` 显式 PHP 绝对路径与 `--run-as root`、脚本自动发现 `/opt/frampp/bin/php`、`verify --strict-health`**。真机演练：干净前缀安装 **18/18**、升级/回滚 **9/9**；沙箱 33 项自测全过。
- **环境能力边界（未验证）**：本机无 `tcpdump`/`tshark`，T4-38 只验证“缺工具报错清晰、不误报可用”，抓包主路径未在真机验证；本机无 GPU（`/dev/dri`、`nvidia-smi`、`rocm-smi`、`vainfo` 均无），T4-49 已验证设备级探测与 absent 降级（含 UI 置灰），**真实厂商识别与硬编实跑未验证**。
- **待补设计差距**：ABR 发布 URL 仍生成 `playlist.m3u8`（应 `master.m3u8`，下一步提交）；Linux 真实双档 HLS 出流与客户端选档未验证；多输入 + ABR 只给 warning。单码率 `playlist.m3u8` + ABR 主从已由 `3b24b9b`/`8a66f80`/`53ed74b` 落地。
- **fix 批次收口（2026-12-09）**：C1 事件表泄漏（`T4-53`，修前静置 60s +177/单次启停 +47 → 修后 **+0/+1**，`a235ade`）、C2 质量恢复滞回（`T4-54`，2.25/1.5/0.8 边界复验通过，`6c9fe79`；此前「死常量」说法为误判）、C11 `options.*` 报错（`T4-55`）、C12 image2 参数去重（`T4-56`）、C17 钩子 fatal 退避（`T4-61`）在 `c6cdf0e`、C14 tvlist 水印字段报错（`T4-57`，`1db673f`）双证据收口、C4/C5 快照整读与脱敏（`T4-58/59`，`0183c74`+`5f8917a`：200MB 日志 0.00s/0MB 增量/45KB 快照，快照与日志页凭据全掩码）、C18 短令牌返回 500（`T4-62`，`3a45dd0`）。
- **授权功能（商用插件范围，0.3.1 起）**：设备指纹/授权码/门禁/激活页等细节均在私有仓商用文档，公开文档不展开；与本仓相关的事实是：标准版**不含授权代码**、发布包无任何密钥文件；0.3.1 补 `install-site.sh`、显式 PHP、`verify --strict-health`，真机安装 18/18、升级/回滚 9/9。`0.2.0` 为无授权版本。
- **Phase 1 双版本工程（2026-12-10，随 0.4.0 发布）**：`cbb3385` 插件骨架（授权逻辑移出标准版核心）、`951f991` 双构建（标准版剔除插件与授权代码、拒绝注入密钥）、`db35d5f` 能力目录与置灰（`CapabilityCatalog`、`data-caps` locked + 「商用版」标签）、`dda4fd7` 未注册管理路径 404、`7d86899` 发布包固化 edition。真跑：标准版无授权门禁、`/health` 无授权字段；商用版未激活时按插件行为拦截。
- **Phase 1.5（`d28feb9`）**：`app.js` 读 `data-caps` 对 GPU 厂商/编码器、图片水印按钮输出 `disabled +（商用版）`，编辑页追加 ABR/多输入禁用卡片；点击置灰区按能力键 `sessionStorage` 去重只提示一次（2.6s 轻提示），`title` 一行说明；置灰项无真实路由。`Edition` 新增 `eventRetentionSeconds()`/`qualityRetentionSeconds()`，`bin/transcoderd` cleanup 改用派生值（社区事件 7 天、企业 30 天，质量两版 7 天）。
- **T6-11（`81a11df`）**：授权断言拆到私有仓插件测试（2026-12-10 重排）；标准版 `tests/run.php` 在无插件时独立全绿（当时 530 passed / 0 failed）。**0.4.0 双版本已发布**：标准版 217,253 字节/115 条目/sha256 `fdb725dd…0101c8`；商用版由私有仓分发。发布验收：标准版装完即用、商用版激活后可用、0.3.1→0.4.0 升级/回滚 13/13。
- **0.5.0 已发布（2026-12-10，tag `v0.5.0` → `2785d62`）**：公开仓只发**标准版** `live-transcoder-0.5.0-linux-x86_64.tar.gz`（223,340 字节/118 条目/sha256 `10111f11…36cfa`，`MANIFEST edition: standard`）；商用插件包由私有仓按客户分发（公开文档不记录包名/大小/校验值）。标准版：装完即用、无授权门禁；安装商用插件后需激活才能使用商用能力。**插件框架结构支持多插件**（`plugins/*/plugin.php` 扫描、同名升级保留上一版、异名共存、各自签名与版本）；冲突规则/依赖声明/共享授权基础插件为 T6-14/T6-15（后续）。详见 `11-editions.md` 第 3 节。
- **0.5.1 已发布（2026-12-10，tag `v0.5.1` → `0cb5cca`）**：`HttpKernel` knownPath 补 `/` 与 `/channels/<name>`（修复 `/admin`、频道详情 404）；`install-service.sh` enable 后执行 `systemctl start`，安装后 daemon 立即运行；社区服务器复验六项全过、升级 PASS=17 WARN=3 FAIL=0；公开树 core 535/0。
- **0.5.2 已发布（2026-12-10，tag `v0.5.2` → `71a4323`）**：FIX-3 `install-site.sh` 可选 `--manage-allow`/`--access-rules-file` 注入 `/admin*` 访问控制（非白名单 403，不传参数行为不变）；FIX-4 `verify.sh` 非 root 降级 WARN；FIX-5 注释统一 `/api/v1/health`；FIX-6 favicon data URI；`upgrade.sh` 升级/回滚同步替换 `install/`（**已装机器升级后 install/ 脚本会同步刷新**，回滚恢复旧脚本）。标准版 `224,230 字节/118 条目/sha256 d4397eb7…59e136`；测试标准版 core 538。
- **0.5.3 已发布（tag `v0.5.3` → `62214da`，取代 0.5.2）**：FIX-4 收口（`verify.sh` 非 root 时目录检查改 WARN/SKIP，不再误判 FAIL）、站点片段注释按是否启用访问控制区分；标准版 `224,650 字节/118 条目/sha256 68bab7f6…a6176769`；测试 core 538；社区服务器运行在 0.5.3。
- **0.6.0 安装简化（公开仓 `7c3593f`/`4af6d25`/`d092269`/`42a8ebe`，已发布）**：`install.sh` 零参数标准安装；`bin/start.sh|stop.sh|status.sh` 无 systemd 直接启停（非 root，前缀/var 可写）；`install-service.sh --supervisor systemd|systemd-user|none` + `uninstall-service.sh`；真跑修复 5 个缺陷：unit 缺 `WantedBy=` 致 enable 静默失败（补后 `is-enabled=enabled`）、装完 strict-health 早于租约落库（改等 60s 健康 200）、`--no-site` 假 FAIL（改非 strict）、`--run-as` 需 chown config/var、停机后残留租约挡住重启（同主机原 pid 退出即接管，fencing token 递增）。WSL 真跑 rc=0、`PASS=8 FAIL=0`、service active/enabled、`/health` 200；`systemd-user` 缺真机、服务收 TERM 偶发 SEGV（frankenphp，未修，重启由租约接管兜底）。
- **系统页 5.8 补全（2026-12-11，公开仓）**：`797172e` T4-48 工具路径与检测（五项、`TVA_*` 优先、`config/tools.json`、非法键 422、`doctor` tool.*）；`42f82a9` 诊断补全（doctor 结果、孤儿进程、诊断包下载、日志脱敏 `rtsp://user:pass@`→`***`、`token=***`）；`e77bb5b` 转码能力（解复用器计数=363 + 重新检测）；`b2038a1` GPU 检测卡（厂商/设备/编码器/三态）。真跑 `/admin/system`、诊断 zip、capabilities refresh 均通过。剩余运行设置（路径/端口 T4-75、配额 T4-46、Token 轮换 T4-50b）单独立项。
- **0.6.0 频道 ID B 档（2026-12-12，公开仓 `254017b`，已验证）**：新增 `ChannelIdResolver`（占用集 = 状态库 `channel_id` + 仅 tvlist 存在者的派生值，按名排序）；`config.save` 支持 `channel_id`，创建可指定或派生并**立即 `upsertChannel` 落库**；`COALESCE(NULLIF(...))` 保证已存 ID 不被覆盖；编辑改 ID 返回 422 `channel_id.immutable`；`channel_id.invalid/.reserved/.taken` 均 422 字段级；`#id` 仅人工备注、解析器不回读（权威为状态库），digest 在注入后计算。UI 列表 `#<id> · 类型`、详情「频道 ID」「发布地址 /live/<id>/」可复制、新建可填 ID +「重新生成」。**C 档未实现**：改名、旧 ID 保留历史。
- **0.6.0 转码日志级别（2026-12-12，公开仓 `3dc8296`，T4-76，已验证）**：运行设置 `log_ffmpeg_level` 五档、默认 `warning`；经 `RuntimeContext::logFfmpegLevel` 进 argv，预览图固定 `error`；非法保存 422 `settings.invalid`、读盘回落 `warning`；写盘前合并 `runtime.json` 防数值设置被冲回默认。实测 10s 出流：`warning` 111 字节、`info` 4,214 字节（含 `Input #0` 与每秒统计，用于判断源状态）。页面标签「转码日志级别」以过 T4-50 技术栈断言。
- **0.6.0 发版（2026-12-13，缺失版本 0.5.4 不存在）**：上述安装简化 + 系统页 + 频道 ID B 档 + 转码日志级别 + P2 能力（fMP4/按需转码/响度/缩略图雪碧图/源预检/源池）合并为 **0.6.0 一次发**；VERSION 0.6.0、tag `v0.6.0`，标准版包 **277,071 字节 / 131 条目**、sha256 `87b0587c…ac03d3b`；发版验收：新装 PASS=8 WARN=0、0.5.3→0.6.0 升级 PASS=21 WARN=3、回滚 PASS=10、`--no-site` PASS=17 WARN=4；core **794 passed / 0 failed**。
- **私有目录重排 + 公开仓库本地导出（2026-12-10）**：公开仓库导出到 `tva-live-transcoder`（全新历史，首个提交 `ce0992d`、103 文件；公开树 core 573 passed / 0 failed，可构建标准包，包内无插件/密钥），**待推送 GitHub**；商用插件仓库与其工具、密钥、测试不进公开仓。0.5.x 产物 sha/tag 与许可口径不变。
- **仍未闭环**：C8/C9/C10 打磨项（编号 T4-65/66/67，题目与验收点待给）、C13 ABR 发布 URL 改 `master.m3u8`（下一步提交）+ Linux 真实双档出流未验。C3 保留期（`T4-60`，`43ae6a2`）、C6 0 字节快照（`a547aa1`）、C7 failover 频道级（`0b841c2`）、T4-49 GPU 设备探测与 T4-68 `/health` 200/503（`bf457de`）已闭环；T4-35 其余部分（命名/默认路径/image2/profile 下拉/单码率 `playlist.m3u8`/ABR 主从）已由 `0d533bb` + `3b24b9b` + `8a66f80` + `53ed74b` 落地。
- legacy 插件适配、cgroups 资源限制未实现。
- RTSP/RTMP/SRT 真实源尚未联调（当前只用 UDP/本地 lavfi 源验证）。
- 测试与页面走查已由 Chief 在 WSL 环境独立复跑（当时 351 个用例全绿）；本机 Windows 亦有 PHP 8.3.14，但**Windows 不作为验收环境**，验收以 Linux/WSL 为准。**批次 6 后 427 个用例，频道 ID + 日志级别后标准版 642 项检查全绿（本人 Linux/WSL 实跑）**。

## 8. 下一步建议

1. ~~发布阻断~~ **已完成**：T4-43 真实探针 + T2-22 访问控制 + T4-45 最小发布映射均已落地并端到端验证。
2. **产品侧校准**：全部批次完成后由「流媒体Live产品」做一次文档与代码一致性复查。
3. ~~下一批~~ **已完成（`793f952`）**：T4-26~29 输出质量评估、长期历史、故障日志快照。
4. ~~测试信号源~~ **已落地（`c090973`）**：无真实源即可建频道出流，后续联调与演练均依赖它。
5. ~~输出质量评估（T4-26/27）~~ **已落地（`793f952`）**；列表筛选/排序待补。
6. ~~长期质量历史与故障日志（T4-28/29）~~ **已落地（`793f952`）**；质量图“点选跳事件/日志”待补。
7. ~~文案清理~~ **已落地（`8e051cf`）**。
8. **频道 ID**：T4-31 **B 档已实现（`30b894f` + `254017b`）**——名称派生、保留名、唯一索引、创建可指定/即落库/不可变、`#id` 仅备注；发布地址 `/live/<id>/` 展示与复制已做；T4-32 其余（根路径兼容、独立端口、`svc-<id>-`、`media/<id>`）未实现；C 档（改名/旧 ID 历史）未实现。
9. **输入/输出模型（T4-33~36）**：协议识别与高级参数、多输入角色/顺序重试、输出命名/目标/ABR 主从/图片序列、HLS 极简模式。
10. **加密流（T4-37，2026-12-31 方案方向已明确；待技术验证，未排期、未实现）**：AES-128 先行（源站加密/轮换、源站 key URI 明文或特别 IP、relayer 保护 key URI 并按用户下发不同 m3u8），CENC/DRM 暂缓；先 POC 再 AES-128 MVP；细节与待确认项见 04 §3.20。
11. ~~频道生成工具（T4-38）~~ **已落地（`d94a5ff`）**：抓包/解析/PID 选择与草稿生成；真实抓包待有 tcpdump 的机器补验。
12. ~~运行期钩子（T4-39）~~ **已落地（`d94a5ff`）**：Supervisor 执行外挂脚本（路由/mount），限目录、超时、fatal 阻断。
13. ~~编码参数编辑器（T4-40/41）~~ **已落地（`2c32eeb）**：厂商友好名、编码器下拉、码控/preset/profile/level/GOP/tune、文字水印与多水印项。
14. ~~批量切换版本（T4-42）~~ **已落地（`2c32eeb）**：频道下拉含「全部频道」，逐频道报告结果。
15. ~~管理面迁 /admin~~ **已落地（`3d449e7`）**。
16. **发布模式与存储（T4-45/46）**：root-compat/live-path、playlist/master 命名、tmpfs 配额与频道数准入。
17. **访问策略管理与测试（T4-47）**：策略 CRUD，测试只输 IP。
18. ~~工具路径检测（T4-48）~~ **已落地（`797172e`）**：ffmpeg/ffprobe/tcpdump/tshark/ip 可配可检；GPU 厂商探测与下拉过滤 `bf457de` + 系统页卡 `b2038a1`；剩余运行设置路径/端口（T4-75）、配额（T4-46）、Token 轮换（T4-50b）单独立项。
19. ~~隐藏技术栈~~ **已落地（`8e051cf` + 环境侧 `header -Server`）**。
20. **端口与访问分层（T4-51/52）**：专用流端口只流；流/管理两套独立 IP 策略。
21. ~~ABR 主从~~ **已落地（`53ed74b`）**：`abr.enabled` + `abr.renditions.M.profile`、单进程 `-var_stream_map`、`master.m3u8`；待补发布 URL 对 ABR 用 `master.m3u8`（下一步提交）与 Linux 双档真跑。
22. **频道列表批量操作**（多选启停）。
3. HLS 重启后 MEDIA-SEQUENCE 连续性、断流切源与 stall 降级实测（质量检查已通过）。
4. HLS 播放/发布：子路径与独立端口映射、IP/CIDR 访问控制及回滚（T2-21/22）。
5. 监控页增强与 `shared/monitor`：历史曲线、5 秒自动刷新、采集与规则引擎（T5）。
6. 源池与切源防抖、运行期健康映射（T3-07/08/09）。
7. 安装与升级脚本、legacy 插件适配。

## 9. 文档索引

- [README.md](README.md)：范围、快速开始、已实现清单、API 示例。
- `docs/` 内其余文档：01 设计、02 任务、03 UI、04 功能设计、11 版本与许可。
- [01-design.md](01-design.md)：架构、插件、运行时、配置、状态、接口。
- [02-tasks.md](02-tasks.md)：任务分解与验收、进度快照。
- [03-ui-design.md](03-ui-design.md)：信息架构与页面设计。
- [04-functional-design.md](04-functional-design.md)：功能清单与关键流程。
