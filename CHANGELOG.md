# Changelog

All notable changes to TVATA Live Transcoder are documented here.
Version status, verification results and known limitations live in this file and in
release notes — not in the README.

## [1.0.5] — 2027-01-01

> 状态：**已发布（commit `a3807310d1a2c515a76529f016f2484ef2a8bb6e`，tag `v1.0.5`（tag 对象 `4874a14312dc9fdc6c863de2e960f78ed552b1d8`），已推送 main 与 tag）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`）**。本版本补齐预览图配置入口与清理能力；不改变 HLS 主链路与 1.0.4 已发布行为。

**最终包**：`/home/tvata/workspace/streaming/dist/1.0.5/live-transcoder-1.0.5-linux-x86_64.tar.gz`，**595,012 字节**，**153 条目 / 131 文件 / 22 目录**，sha256 `f3c39444da34f447fbcf9ef8e1a1624c70f64bf7ccf2ed88ed8f370519e92288`；`VERSION=1.0.5`；`MANIFEST`：`version: 1.0.5`、`edition: standard`、`port: 18100`、`https_port: 18443`、`health_path: /api/v1/health`、`files: 129`（实际 131 文件，差 2 为计数后写入的 `MANIFEST`/`INSTALL.md`）；`src/Kernel/PreviewPaths.php` 24,073 字节，sha256 `4bfba32122102a9c7996541bf5b60a5893abf02361de08ce0ab62da0fdbb5466`；权限 112 文件 0644、19 脚本 0755、22 目录 0755（无 0600/0711）；无 `tests/`/`var/`/`plugins/`/`.git/`/密钥/日志/sqlite/pem/`publish.json`/AGENTS；已上传目标机 `/home/stream/tva2026/releases/1.0.5/` 且 `sha256sum -c` 通过；1.0.4 对照目录保留未动；包内含 HEAD shared 的 `install/recorder-apply-proxies.php`（0755；主工作区该文件 0600 仅在临时副本改 0644 后打包，内容未变）。

**部署（2027-01-01，测试系统 1.0.4 → 1.0.5）**：已部署并验收通过（`RESULT PASS`，退出码 0；`VERSION=1.0.5`，新 daemon PID `3471708`（root），`TVA_INTERNAL_SAN=src.leotv.tvata.com`，旧 `TVA_*` 布局变量为 0；未覆盖 `config/var/plugins`，未调用 `apply_mapping`、未重载 Caddy）。部署前基线：`VERSION=1.0.4`、daemon `3734979`；备份 `/home/stream/tva2026/releases/1.0.5/backup-20270101-080621`；证据 `DEPLOY_RESULT-1.0.5.txt`、`deploy-run-20270101-080621-PASS.log`、`final-check-20270101-080741.log`、`pre-deploy-baseline-20270101-080543.log`、`verify-run-20270101-080609.log`（均在 `releases/1.0.5/`）。验收要点：`src/Kernel/PreviewPaths.php` 24,073 字节、sha256 `4bfba32122102a9c7996541bf5b60a5893abf02361de08ce0ab62da0fdbb5466` 到位；HTTP 18100/HTTPS 18443 `/admin` 303、`/admin/signin` 200、health 200、`/nonexistent` 与 `/admin/plugins` 404、assets 与 hls.js（296,474 字节）200、OpenAPI `info.version=1.0.5`；清理路由 `POST /admin/api/v1/channels/afc1/previews/cleanup` 未登录 401、无效凭据 401、legacy token 403（`X-API-Token` 也 403）、GET legacy 405，旧 `/api/v1` 别名一致；预览流/预览图未登录仍 401、legacy 403；afc1 HTTP/HTTPS 200，Aodhd 回环 200、接口来源 `50.7.158.194` 403；片段哈希、Caddy PID/指纹、`publish.json`、`config/app.php`、afc/Aodhd tvlist、静态视图链接未变；`api_keys` 表 0 行；主机曲线正常；证书权限/SAN 与 firewalld 规则未变。

### Added / 新增

- **高级配置「预览图」分组**：新建高级配置与频道编辑向导的「输出」步骤新增分组：启用（默认关）、间隔（默认 60s）、尺寸（默认 320x180）、格式（jpg/png/webp，默认 jpg）、保留期（默认 6h，off/0 可关）、目录（可选绝对路径；不得为文件系统根（`/`、盘符根、UNC 根）、不含 `..`；留空按现有目录规则；作为管理员信任的本地路径，不强制限制在 media 根内）。显式内存盘目录保留期 ≤30 分钟或 off/0 均合法，仅 >30 分钟越限 422 `preview.retention.too_long_for_tmpfs`；启用需至少一个 HLS 输出（无 HLS 时后端预检警告 `preview.no_hls`，保存/校验展示警告详情，不阻断保存，不生成预览）；页面说明与状态空态（已有历史图片时仍显示图库，未开启且无图才显示开启引导）；简单/快速配置不显示该组；不改变已有频道默认值。
- **手动清理过期预览图**：`POST /admin/api/v1/channels/{name}/previews/cleanup`（旧 `/api/v1` 兼容；仅管理员会话 + CSRF；未登录 401、有效 API Key/legacy token 403、管理 ACL 生效）。按 `preview.retention` 删除过期预览图，成功返回 `deleted`/`bytes` 等结果；`preview.retention=off/0` 返回 `deleted=0`、`reason=retention_off` 并提示，不删除；解析后目录被多个频道共用返回 409 `preview.dir_shared`，不删除。控制审计成功记录 channel/deleted/bytes/retention/reason 等结果，失败/共享拒绝记录错误结果与原因（不含敏感信息）；`storage.preview_sweep` 事件仅在实际删除时写。简单/高级预览区提供「清理过期预览图」按钮（确认、结果提示、刷新图库；保留期关闭时点击提示未清理）。
- **生命周期清理**：显式停止/停用（`desired_state=off`）清理该频道预览图（雪碧图每扩展名保留最新一份）并保留目录；删除频道清理全部预览图片，仅系统派生的预览目录在清理后为空时移除（显式 preview.path 目录保留）；共享目录或失败时跳过并记录，不阻断停止/删除主流程；不改变 HLS 产物、预览播放器位置与其它清理；普通滚动重启/配置重载不触发。
- **清理规则**：保留独立 `preview.retention`，不与 HLS 的 `list_size`/`deleteThreshold` 窗口合并；与 HLS 共用清理周期与过期判断；自动清理只删预览目录顶层 jpg/jpeg/png/webp/bmp/gif，按 mtime 超过 retention；非图片/子目录/符号链接不动；雪碧图每扩展名保留最新一份；共享目录跳过自动清理。共享判定覆盖显式 `preview.path`、内存盘默认 `<media>/preview/<channel_id>`、HLS 输出目录 `preview/`、旧 `<media>/<name>/preview` 及 `pathMode=follow` 默认目录（含未运行/无任务行频道）。

### Fixed / 修复

- 修复预览图配置只存在于配置 Schema、管理界面无入口，用户无法在页面启用或指定频道生成预览图的问题。
- 修复预览图仅有自动过期清理、无手动清理与停止/停用/删除频道清理的问题。
- 修复 `preview.path` 根目录绕过：路径先做词法规范化（重复分隔符、`.` 段），再拒绝文件系统根（`/`、盘符根、UNC 根）与含 `..`；`PreviewPaths::resolveImageDir` 与 `CleanupManager::cleanPreviewDirectory` 对 realpath 根做兜底（跳过/不删除），正常自定义目录不受影响。

### QA / 验证

- **QA 最终复测（PASS）**：临时副本 `tests/run.php` **1461 passed / 11 failed**；11 项均为既有环境/时序项：t303 4、plugin remove/failed installs 2、w74 history 2、w77 `/dev/shm` 2 + 写入异常 1；**1.0.5 断言 56/56 PASS**。`node --check app.js`、`git diff --check`、改动 PHP `TOKEN_PARSE` 通过。
- **已闭合**：原 2 个 QA FAIL（显式 tmpfs 拒绝合法 `preview.retention=off/0` → 已允许，仅 >30m 拒绝；共享目录漏 `pathMode=follow` 默认目录 → 已覆盖 follow disk/memory、无任务/停用频道）与 root 绕过 WARN。
- **根绕过修复**：`PreviewPaths` 增加 `normalizeExplicitPath`/`isFilesystemRoot`/`validExplicitPath` 词法规范化根拒绝；`CleanupManager::cleanPreviewDirectory` realpath 根防御；`PreviewPaths::resolveImageDir` 跳过根；`Plugin` 使用规范化路径；测试 `tests/run.php:4537-4618` 覆盖根变体、`planRaw`、realpath 根防御与正常路径。

### Known limitations / 未验证

- 无管理员会话与测试凭据：登录后的预览图配置字段保存/回显、清理按钮确认/提示/图库刷新、真实预览图生成、停止/删除频道时的真实文件清理、真实 follow/tmpfs 场景均未实测；上述能力仅通过已安装代码/模板/资源标记、清理路由鉴权、迁移与 QA 测试套件验证。
- 未做真实浏览器走查（Chrome/Firefox 的 hls.js、Safari 原生 HLS、移动端）；`preview.path` 真实符号链接与共享目录清理端到端流程未实测；未做性能基准测试；外部公网来源以本机 `--interface 50.7.158.194` 模拟。
- Windows 盘符/UNC 路径仅做词法规则验证，未在 Windows 文件系统实测（Windows 不作为本轮验收环境）。
- `preview.path` 非根绝对目录属管理员信任模型：系统不强制限制在 media 根内，误配风险由管理员承担（仍拒绝文件系统根与 `..`，清理只处理顶层图片并做符号链接/共享保护）。
- 共享目录探测需扫描 tvlist/任务/发布设置，未做性能压测。

## [1.0.4] — 2026-12-31

> 状态：**已发布（commit `cf462d8c7adf8b4ee5172169cd33ddf632d9111f`，tag `v1.0.4`（tag 对象 `4b6e51536adaab63247ef3be488b140d126f20fd`），已推送 main 与 tag）并已部署测试系统（VERSION=1.0.4，部署验收 PASS，退出码 0；daemon PID `3734979`）**。本版本修复频道预览：预览成为基本功能，简单模式详情可直接播放，高级模式预览不再只有占位与路径，预览图显示真实缩略图。

**发布包**：`live-transcoder-1.0.4-linux-x86_64.tar.gz`，**576,492 字节**，**151 条目 / 129 文件 / 22 目录**，sha256 `fe7922b5f14ecff0f3a88491971e2e31dd2d1abe12358f430049910b00b8d50f`；`VERSION=1.0.4`，`MANIFEST`：`version: 1.0.4`、`edition: standard`、`port: 18100`、`https_port: 18443`、`health_path: /api/v1/health`、`files: 127`（实际 129 文件，差 2 为计数后写入的 `MANIFEST`/`INSTALL.md`）；包内含 `public/assets/vendor/hls.light.min.js`（296,474 字节）+ `hls.LICENSE`（1,338 字节），`NOTICE` 含归属；111 文件 0644、18 脚本 0755、22 目录 0755、无 0600；无 tests/var/plugins/.git/密钥/日志/sqlite/pem/`publish.json`/AGENTS；已上传目标机 `/home/stream/tva2026/releases/1.0.4/`，`sha256sum -c` 通过；已部署测试系统（见下）。

**发布/部署（2026-12-31）**：代码 commit `cf462d8c7adf8b4ee5172169cd33ddf632d9111f`，tag `v1.0.4`（tag 对象 `4b6e51536adaab63247ef3be488b140d126f20fd`），已推送 main 与 tag；测试系统由 1.0.3 更新到 1.0.4，部署脚本 `releases/1.0.4/deploy-1.0.4-root.sh`，`RESULT PASS`（退出码 0）；daemon PID `3734979`（root），`VERSION=1.0.4`，启动注入 `TVA_INTERNAL_SAN=src.leotv.tvata.com`，旧 `TVA_*` 布局变量 0；备份 `/home/stream/tva2026/releases/1.0.4/backup-20261231-133443`（8.3M），证据 `DEPLOY_RESULT-1.0.4.txt`、`deploy-run-20261231-133443-PASS.log`、`final-check-20261231-133604.log` 等位于 `releases/1.0.4/`。
**测试口径**：开发自测（完整仓库临时副本，frampp PHP 8.5.9；PHP_BINARY shim；`/dev/shm` 写入 try/catch）**1409 passed / 7 failed**；QA 临时副本复测 **1405 passed / 11 failed**（总断言 1416），多出的 4 项为 t303 时序波动。11 项失败均为已知环境/时序项：t303 4、plugin remove/failed installs 2、w74 history 2、w77 `/dev/shm` prepare 2 + `/dev/shm` 写入异常 1（该异常后其余用例未执行），与本次预览改动无关；**1.0.4 预览断言 24 条全部 PASS**（简单/高级预览 HTML、空态、ABR 入口、停止/策略 none 预览、流/图片路由 401/403、路径遍历与符号链接越界拒绝、扩展名、Content-Type、`no-store`、嵌套切片、目录解析、webp、hls.js 资源与许可、JS 接线等）；`node --check public/assets/app.js`、`git diff --check`、改动 PHP `TOKEN_PARSE` 通过。

**部署验收（2026-12-31，测试系统 1.0.4，RESULT PASS）**：HTTP 18100/HTTPS 18443 管理面 `/admin`=303、`/admin/signin`=200、`/api/v1/health` 与 `/admin/api/v1/health`=200、`/nonexistent`=404、`/admin/plugins`=404、8080/8081=200；`app.js` `ee84f0b1…`→`049c767d…`、`app.css` `e59af68f…`→`fe036ebb…`，`?v=` HTTP/HTTPS 200；`hls.light.min.js`（296,474 字节，sha256 `1efdf4ca…fbe8`）与 `hls.LICENSE`（1,338 字节，sha256 `ca8773cf…12db`）已安装，HTTP/HTTPS 200、Content-Type `text/javascript`、哈希一致；`NOTICE` 含 hls.js 1.5.17 归属；预览流/预览图未登录 HTTP/HTTPS **401**、无效凭据 401、legacy token（含 `X-API-Token`）**403**；`afc1` 公网 HTTP/HTTPS 200、`Aodhd` 回环 200/接口来源 `50.7.158.194` 403；片段 sha `22ee4a64…6ab42`、Caddy PID/启动指纹、`publish.json` sha `0143c2b4…4d71`、`config/app.php`、afc/Aodhd tvlist、静态视图链接未变，未调用 `apply_mapping`、未重载 Caddy；OpenAPI `info.version=1.0.4`、`api_keys` 0 行、主机曲线正常，证书权限/SAN 与 firewalld（18443 放行、80/443 不放行）未变。

### Added / 新增

- **简单模式详情「预览」卡片（2026-12-31 用户要求；已实现，代码+单测）**：频道详情在「状态与操作」之后新增「预览」卡片（第 2 张，首屏可见；原切片/缓存/更新/历史顺延）；含真实 HLS 视频播放器与最近 6 张预览图缩略图（时间/大小），不再只藏在「高级信息」；无 playlist/无图给明确空态。
- **真实 HLS 预览播放器（简单模式与高级模式「预览」tab 共用）**：浏览器原生 HLS 支持时直接 `<video>`；否则懒加载随包本地 `hls.js`（**1.5.17**，`public/assets/vendor/hls.light.min.js` 296,474 字节 + `public/assets/vendor/hls.LICENSE`，Apache-2.0，归属已写入 `NOTICE`；不引用外部 CDN）；不自动播放；无 playlist/加载失败/浏览器不支持均显示明确原因与重试，不伪造可播放；页面隐藏时暂停预览；**频道停止/未运行显示实际状态提示，已有可读切片仍可播放**；**`publish.policy=none` 或未发布时管理员仍可预览且不改变公开状态/发布策略**；高级「预览」tab 保留 HLS 摘要（master/playlist、MEDIA-SEQUENCE、ENDLIST、档位、状态）与输出信息，并显示最多 12 张预览图。
- **管理面预览只读代理**：`GET/HEAD /admin/api/v1/channels/{name}/preview/{file}`（旧 `/api/v1` 兼容）读取该频道 HLS 输出目录中的 playlist/master/variant/切片/`init.mp4` 等；`GET /admin/api/v1/channels/{name}/preview-image/{file}` 读取预览图（**jpg/jpeg/png/webp**）；**仅管理员会话 Cookie**（未登录 401，兼容令牌与 API Key 403），受管理访问控制与 18100/18443 两管理端口约束；`{file}` 为安全相对路径（单 basename 或 1–4 层安全子目录，支持 ABR 的 `rendition_x.m3u8` 与 `rendition_x/seg_*.ts`），扩展名白名单（流：`m3u8/ts/m4s/mp4/aac`；图片：`jpg/jpeg/png/webp`）、真实路径边界校验、拒绝符号链接越界、不列目录/不跨频道；只读、`no-store`、`X-Content-Type-Options: nosniff`、正确 Content-Type、`Content-Length` 流式输出，不写文件、不改任务/发布/访问策略，不要求频道已发布。
- **预览图目录解析修复**：优先显式 `preview.path`；否则内存盘输出 `<paths.media>/preview/<channel_id>`；否则该频道 HLS 输出目录下 `preview/`；兼容旧 `<paths.media>/<name>/preview` 只读回落；使用最终 `channel_id`，不读其它频道目录；`previews` API 返回管理面图片代理 URL，UI 显示真实缩略图与时间/大小（支持 webp）。
- **预览 HLS 输出目录解析**：优先主任务行已解析的 `output_target`（覆盖默认/内存盘/服务访问解析后的真实目录），其次配置内第一个 HLS 输出 `path`；入口优先 `playlist.m3u8`，ABR/旧目录回落 `master.m3u8`。

### Fixed / 修复

- 修复高级模式「预览」只有 `▶` 占位与服务器文件路径、无法播放视频；简单模式详情缺少预览区块。
- 修复预览图读取目录（原固定 `<media>/<name>/preview`）与实际生成目录不一致导致图片无法显示；改为管理面图片代理返回真实缩略图/图库，并支持 webp。
- 修复旧 `playlistPayload` 只读配置内显式输出路径、对默认/内存盘/服务访问解析目录取不到播放摘要的问题；停止/未运行频道显示状态提示并保留已有切片可播放；`publish.policy=none`/未发布频道管理员仍可预览。

### Known limitations / 未验证

- 1.0.4 已发布并部署测试系统（部署验收 PASS）；**无管理员会话与测试凭据，登录后的简单/高级模式预览页面播放、会话下预览流 200 内容与预览图实际显示未实测**；真实浏览器（Chrome/Firefox 的 hls.js、Safari 原生 HLS、移动端）、HEAD/Range/并发/大文件及真实 ABR 双档播放未测；外部公网来源以本机 `--interface 50.7.158.194` 模拟。
- 7 类既有失败（QA 本机 11 项：t303 4、plugin 目录 rename 2、w74 history 2、w77 `/dev/shm` 不可写 2 + 异常 1）均为环境/时序项，与 1.0.4 无关；**测试环境加固**已登记为 `docs/02-tasks.md` 的 1.0.4 后跟进项（含 t303 轮询/注入时钟、`/dev/shm` 显式 SKIP 等），不阻塞本次发布。
- 预览流仅支持完整文件流式与 HEAD，**未实现 `Range`/206**；Safari 对 fMP4 发起范围请求时可能只能取得完整文件，真实浏览器待验收。
- `streamPreviewFile` 未调用 `session_write_close()`，流传输期间持有 PHP 会话锁；单管理员场景影响有限，并发预览/大文件性能待验证（后续优化）。
- ABR 目录若同时残留旧 `playlist.m3u8` 与新 `master.m3u8`，预览当前优先 `playlist.m3u8`；正常产出仅一个入口时应无影响，真实 ABR 双档播放与客户端选档待验收。
- `previewsPayload()` 管理 API 响应仍保留绝对 `path` 字段（仅管理员会话/兼容令牌可见，页面不展示）；UI 不显示物理路径，后续可移除以收紧管理 API 字段。
- 视频播放依赖浏览器原生 HLS 或 MSE + 本地 `hls.js` 1.5.17；不支持 MSE/无原生 HLS 的浏览器只能提示不支持；DRM/加密流与浏览器不支持的解码格式不在预览范围。
- 预览代理只读、仅管理员会话；不改变对外发布/访问策略；不新增独立端口；不影响主转码与清理。

## [1.0.3] — 2026-12-30

> 状态：**待发布（QA 复测通过、发布包已构建并校验；待提交、打 tag、推送与测试系统部署）**。本版本在 1.0.2 基础上新增系统 API、API Key 管理与 API 文档（BL-10）；版本 1.0.3。**提交范围仅 BL-10 相关文件**（含 `CHANGELOG.md`、docs 01/02/03/04/15、`VERSION`、`app.css/js`、相关 `src`、`tests/run.php`、新增 `ApiKey.php`/`ApiOpenApi.php` 等 19 个文件）；工作区中并行 recorder 对 `shared/README.md`、`shared/install/*` 的改动与根 `AGENTS.md` 不包含在本次发布。

**发布包**：`live-transcoder-1.0.3-linux-x86_64.tar.gz`，**476,995 字节**，**148 条目 / 127 文件 / 21 目录**，sha256 `1007bbf1f2f39f6d2af05fc6f5d5191558a7a16262673f84ff35819c09d7826b`；`VERSION=1.0.3`；`MANIFEST`：`subsystem: live-transcoder`、`version: 1.0.3`、`edition: standard`、`files: 126`（实际 127 个文件，`INSTALL.md` 在 MANIFEST 后生成；不含 `port`/`https_port`/`health_path`，属 HEAD 版 `build-package.sh` 字段）；包内 `install/` 为 HEAD 版本（无 recorder/templates 改动）；无 `tests/`/`var/`/`plugins/`/`.git/`/`maintain/`/`templates/`/`AGENTS*`、无密钥/日志/sqlite/备份文件；权限为 109 个 0644 文件、18 个 0755 脚本、21 个 0755 目录，**无 0600**。包在临时副本中恢复 `shared` 为 HEAD 后干净构建（排除并行 recorder 改动）；目标机暂存 `/home/stream/tva2026/releases/1.0.3/`，`sha256sum -c` 通过。

**测试口径（QA 最终复测，临时副本已恢复 `shared` 为 HEAD）**：**1384 passed / 7 failed**；失败均为已知环境/时序项：plugin remove/failed installs 2、w74 history 2、w77 `/dev/shm` prepare 2 + `/dev/shm` 写入异常 1（该异常后其余用例未执行）；**全部 BL-10 断言 PASS**；`node --check app.js`、`git diff --check` PASS。QA 首轮 4 个 FAIL（`state=PENDING` 过滤/OpenAPI 枚举、有效 API Key 访问 Key 管理接口状态码、轮换突破 50 有效 Key 上限、过期 Key 轮换/OpenAPI 认证与文档口径）已修正并复测闭合；认证失败审计明确为未实现/后续。

### Added / 新增

- **系统 API：只读频道列表与稳定投影（BL-10，2026-12-30 用户要求；QA 复测通过）**：基路径以 `/admin/api/v1` 为准（旧 `/api/v1` 兼容别名）；`GET /admin/api/v1/channels` 保持旧完整响应兼容，新增 `view=summary` 稳定投影与筛选/分页（`limit` 默认 50、最大 200、`offset`、`q`、`state`、`publish`；按 `name` 稳定升序），返回 `{ok:true,data:{channels,total,limit,offset}}`；summary 字段 `name`、`channel_id`、`description`、`enabled`、`desired_state`、`observed_state`、`publish:{status,url,urls}`、`updated_at`（ISO 8601 UTC 或 null）；`state` 过滤与 `observed_state` 枚举含 `PENDING`（与运行时状态一致）；不返回 argv/路径/日志/事件原文/凭据/内部诊断；非法查询 422 `channels.invalid_query`。
- **API Key 管理（BL-10）**：新增 `/system/api`（导航「API 与集成」，仅管理员会话 + CSRF）。**页面为页内表单（非弹窗）**：名称（1–60 字符、`maxlength=60`）、权限范围单选项 `<select>`（当前仅 `channels:read`，显示「频道只读」）、有效期下拉（永不过期/30 天/90 天/365 天；API 另支持 `expires_at` Unix 秒）；创建/轮换的一次性明文在表单下方结果区显示（只读输入框、复制、刷新列表后不可再见）；**轮换确认后提供可选的有效期天数输入（1–3650 整数，prompt）：留空保留原 `expires_at`，填写则以 `expires_in_days` 更新；已过期 Key 留空返回 422 `apikey.expiry_invalid`，填写新天数即可成功轮换；轮换若会使有效 Key 超过 50 返回 422 `apikey.limit`（QA 修正）**。列表列：名称/ID、前缀、范围、创建时间、最近使用、有效期至、状态、操作；有效 Key 为轮换/吊销，已过期可轮换/吊销/删除记录，已吊销可删除记录（**有效 Key 不显示删除记录**；`DELETE /admin/api/v1/system/api-keys/{id}` API 允许删除任意记录）。**轮换有效期策略**：未显式提供正的 `expires_in_days`/`expires_at` 时保留原过期时间（不静默清除或延长）；**原 Key 已过期时必须提供新有效期，否则 422 `apikey.expiry_invalid`**；已吊销轮换 409 `apikey.revoked`。明文仅创建/轮换响应 `key` 返回一次（`Cache-Control: no-store`），仅存 SHA-256 哈希、不入日志/审计/诊断/备份；默认最多 50 个有效 Key（已吊销/已过期记录不占额度；**创建与轮换均在事务内检查上限**）；旧全局 API 令牌继续可用并标为「兼容令牌」；Key 管理动作（创建/轮换/吊销/删除）记审计但不含明文；**认证失败（401/403）当前不写审计（后续优化）**；`last_used_at` 经控制面 `apikey.touch` 更新（**已实现快速降级**：ControlClient 可选超时，touch 使用 0.2s 连接/1s 读取，失败/超时不影响鉴权，仅最近使用时间可能不更新，属 best-effort）。
- **API 文档与 OpenAPI（BL-10）**：`/system/api` 内置中文 API 文档（基路径与兼容别名、Bearer/兼容 `X-API-Token`/管理员 Cookie+CSRF、Key 创建与一次性显示、频道列表参数/字段/示例/错误码/分页、管理 ACL/两端口、版本与弃用）；`GET /admin/api/v1/openapi.json`（旧 `/api/v1/openapi.json`）提供 OpenAPI 3.0.3 JSON（`/channels`、`/health`、`/openapi.json` 与接口元数据），**公开只读、无需登录**，不含密钥/真实域名/内部字段；`securitySchemes` 同时声明 `bearerAuth`、`apiKeyAuth`（`X-API-Token` in header）与 `cookieAuth`（管理员会话兼容），`/channels` schema 明确为 summary 稳定契约、legacy 完整响应不在 schema 中；`state`/`observed_state` enum 含 `PENDING`。

### Changed / 变更

- **API 路径与错误口径**：对外文档统一使用 `/admin/api/v1`，旧 `/api/v1` 作为兼容别名；缺失/无效/已吊销/过期凭据统一 401 `unauthorized`（不区分原因，防枚举），scope 不足或**有效 API Key/兼容令牌访问 Key 管理/仅管理员接口返回 403 `forbidden`**（未登录/无效或过期凭据 401），CSRF 失败 403 `csrf_invalid`，查询参数非法 422 `channels.invalid_query`，Key 管理 422 `apikey.name_invalid`/`apikey.scope_invalid`/`apikey.expiry_invalid`/`apikey.limit`、404 `apikey.not_found`、409 `apikey.revoked`；管理访问控制对 18100/18443 继续生效，API Key 不绕过。
- **文档**：`docs/01-design.md` §6.2.1–6.2.3、`docs/03-ui-design.md` §5.8.3、`docs/04-functional-design.md` §3.18、`docs/15-backlog-2026-12-29.md` §11 与 `docs/02-tasks.md` 记录 BL-10 定稿设计与 QA 复测通过状态（目标 1.0.3）；BL-10 状态为已实现（代码+单测）+ QA 复测通过、待部署；其余 Backlog 条目保持待讨论/未排期；系统页“API 访问令牌”标签更新为「兼容令牌（旧全局 Token）」，旧文档中“Token 轮换未实现”的过期表述按实际能力清理（1.0.2 历史记录保留）。
- **发布范围**：1.0.3 仅包含 BL-10 相关改动；工作区中并行 recorder 的 `shared/README.md`、`shared/install/*` 改动与根 `AGENTS.md` 未提交、未进入发布包；包内 `install/` 为 HEAD 版本。

### Known limitations / 未验证

- 1.0.3 尚未提交、打 tag、推送或部署到测试系统（由 Chief/Deploy Ops 按发布流程执行；测试系统更新结果待部署记录）；发布包在最终提交前构建，若提交前代码/资源再有变更需重新打包（仅回填文档不影响包内容）。
- **认证失败（401/403）未写审计/事件**（仅 `apikey.*` 管理动作审计，不含明文），列为后续优化；`last_used_at` 为 best-effort（控制面不可用或超过 0.2s/1s 超时则不更新，不影响只读鉴权）。
- QA 复测有 7 个已知环境/时序失败（plugin 2、w74 2、w77 `/dev/shm` prepare 2 + 写入异常 1，异常后用例未执行）；无真实浏览器/真实站点 18100/18443 验收、无并发创建/枚举时序压测、无速率限制/IP 白名单/CORS/Webhook。
- 首批仅只读频道列表与 `channels:read`；API 写操作、更多 scope（频道控制/配置写入等）、更多读取端点（详情/健康/发布/事件）、兼容令牌迁移下线时间表、已吊销/已过期记录自动清理不在 1.0.3。
- API 文档与错误文案首批中文；英文及其他语言随 BL-09 后续；`MANIFEST` 不含 `port`/`https_port`/`health_path`（HEAD 版打包脚本字段，按本次范围未纳入并行 `shared/install` 改动）。
- 真实浏览器 Key 创建/轮换/吊销/删除记录与 API 调用（401/403/409/422、分页、旧兼容令牌、`/api/v1` 别名、公开 OpenAPI）待测试系统部署后验收；QA 首轮问题已复测闭合（`PENDING`、管理接口 403、轮换上限、OpenAPI/文档口径、last_used_at 快速降级），认证失败审计仍为未实现/后续。

## [1.0.2] — 2026-12-29

> 状态：**已发布**（2026-12-29，tag `v1.0.2`）。

**发布包**：`live-transcoder-1.0.2-linux-x86_64.tar.gz`，**458,929 字节**，**146 条目 / 125 文件 / 21 目录**，sha256 `aa3c469aac3589449d0b7ac80ae65d71b008e364d200b38a2c0feee1cb00780a`；`VERSION=1.0.2`、`MANIFEST version: 1.0.2` / `edition: standard`（MANIFEST 记录 files 124；实际 125 个文件，含 MANIFEST 之后生成的 INSTALL.md）；`bin/` 8 个文件 0755；无 `tests/`、`plugins/`、`maintain/`、`var/`、`*.pem`/`*.key`/`*.tpkg`，无 0600 文件。

**测试口径**：完整仓库临时副本（frampp PHP 8.5.9；PHP_BINARY shim；/dev/shm 写入 try/catch）：**1314 passed / 13 failed**（t303 时序 4、plugin 目录 rename 2、w74 时序 2、w77 与 /dev/shm 5；均为已知环境项，无插件移除相关失败）；新增 5 条插件移除断言全部 PASS；`node --check app.js`、`git diff --check` 通过；待带 /dev/shm 与正常 rename 环境复跑确认全绿。

**变更范围**：在 1.0.1 基础上移除社区版插件管理 UI、系统页版本卡改为中性版本信息，并更新分工口径；其余功能与已知限制同 1.0.1。

### Removed / 移除

- **社区版管理台移除插件管理页**：移除侧栏「插件」菜单与 `/admin/plugins` 插件管理页（上传/列表/卸载），以及 `/plugins/install`、`/plugins/remove` 路由；`/admin/plugins` 现返回 404。**插件扩展机制保留**（`ExtensionRegistry`、`PluginTrust`、`PluginInstaller`、插件加载/自动加载、中间件/页面/动作/健康扩展、`config/plugins.php` 频道插件注册、enterprise 构建支持、`bin/tva-plugin` CLI），供部署/商用版模块集成使用；插件注册页面（如 premium `/license` 激活页）不受影响。

### Changed / 变更

- **系统页版本卡改为中性版本信息（2026-12-29）**：标题「版本」、仅显示版本号，不再显示 `社区版/企业版` edition 标签与「核心功能全部开放，无需额外插件解锁。」提示；全站 UI 不再出现「商用版」「插件解锁」提示与插件管理入口。
- **社区版/商用版分工口径（产品负责人决定）**：社区版包含全部直播流管理功能；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成。管理台不再提供插件安装/卸载入口，插件由部署/构建侧管理。
- **文档口径**：`docs/AGENTS.md`、`docs/02-tasks.md`、`docs/11-editions.md`、`docs/README.md`、`docs/01-design.md`、`docs/03-ui-design.md`、`docs/04-functional-design.md` 中 1.0.2 的版本、包事实与测试口径统一为正式发布口径（插件管理 UI 移除、系统页版本卡中性化、插件扩展机制保留），并注明提交/tag 推送与测试系统部署待执行。

### Known limitations / 未验证

- 同 1.0.1：18443 默认自签证书需客户端信任、ACME/80/443 未启用；默认流/管理 ACL 允许所有（屏蔽优先，仍需登录）；`containsSymlink` 为输出目录顶层快照校验；频道 ID 不复用尚未承诺；无 GPU 主机显示「未检测到 GPU/不可用」。
- 1.0.2 发布包已按最终代码重建并校验；线上部署与真实站点/浏览器验收待部署后记录。

## [1.0.1] — 2026-12-29

> 状态：**已发布**（2026-12-29，tag `v1.0.1`）。标准包已构建并校验；QA 复核通过。

**发布包**：`live-transcoder-1.0.1-linux-x86_64.tar.gz`，**460,208 字节**，**146 条目 / 125 文件 / 21 目录**，sha256 `084c6a9a40dc44b71d06363c0f2c7d692fbf3d1499583c3a8b64b365f0362aea`；`VERSION=1.0.1`、`MANIFEST version: 1.0.1` / `edition: standard`（MANIFEST 记录 files 124；实际 125 个文件，含 MANIFEST 之后生成的 INSTALL.md）；`bin/` 8 个文件 0755；无 `plugins/`、`maintain/`、`*.pem`/`*.key`/`*.tpkg`。

**测试口径**：本机沙箱（frampp PHP 8.5.9；/tmp 跨目录 rename 受限、/dev/shm 不可写）：临时副本 `tests/run.php` 原样运行 **1300 passed / 11 failed** 并在 `/dev/shm` 写入处中止；将 `/dev/shm` 写入包进 try/catch 后 **1313 passed / 9 failed**（plugin 目录 rename 2、w74 时序 2、w77 与 `/dev/shm` 5，均为已知环境项，无本次改动相关失败；t303 4 项时序抖动第二次运行通过）；新增 7 条断言全部 PASS；`node --check app.js`、`git diff --check` 通过。QA 独立复跑（同一沙箱副本）为 1309 passed / 13 failed 与 1310 passed / 12 failed，差异均为 t303/w47/w74 时序波动，无置灰相关失败；待带 `/dev/shm` 与正常 rename 的环境复跑确认全绿。

**变更范围**：在 1.0.0 基础上仅移除社区核心的商用能力置灰，并修正文档与版本号；其余功能、配置与已知限制同 1.0.0。

### Changed / 变更

- **社区版核心能力全部开放（移除置灰）**：GPU 硬编、ABR 多码率、多输入、图片/动态水印、运行期钩子、质量历史与快照、批量操作、兼容模式等核心能力在社区版直接可用（设备不可用时仍按机器能力禁用并标「当前机器不可用」）；频道编辑页不再有锁定卡片，系统页改为中性版本说明，频道列表的批量切换版本入口改为链接到编码参数页（「切换版本」可选全部频道）。商用插件仅保留授权/激活与支持。

### Removed / 移除

- 商用能力目录与置灰机制：删除 `src/Kernel/CapabilityCatalog.php` 与 `src/Contract/CapabilityProviderInterface.php`；移除 `ExtensionRegistry::capabilities()`/`capabilityStates()`、`HttpKernel` 上下文的 `caps`、`View` 的 `capAttr/capLock/capBadge`、页面 `data-caps`/`data-cap`、`app.js` 锁定 IIFE 与 `app.css` 的 `cap-*` 样式/提示；侧栏「兼容模式与权限」占位入口移除（兼容模式保留既有入口）。

## [1.0.0] — 2026-12-29

> 状态：**已发布**（2026-12-29，tag `v1.0.0`）。本版本汇总 0.7.0 以来的变更。

**发布包**：`live-transcoder-1.0.0-linux-x86_64.tar.gz`，**463,851 字节**，**148 条目 / 127 文件 / 21 目录**，sha256 `0f1fd679ef3299c76c7fd1789e1e56860184ecc5ce58627eb55b763701d39532`；`VERSION=1.0.0`、`MANIFEST version: 1.0.0` / `edition: standard`；目标机暂存 `/home/stream/tva2026/releases/1.0.0/`（`sha256sum -c` 通过）；包内源码 0644、bin/install 0755，无 0600 文件。

**测试口径**：临时副本 `tests/run.php` 核心测试 **1297 passed / 12 failed**，失败为已知环境/时序项（含 w47 1 项高负载时序波动，待发布机复核）；`node --check app.js`、PHP `TOKEN_PARSE`/`php -l` 通过。

**发布状态**：发布包已构建并校验；git 提交、`v1.0.0` tag 推送、线上部署与真实站点验收随后执行，GitHub Release 页面待创建（详见 docs/02 进度快照与部署记录）。

### Added / 新增

- **总览主机资源曲线**：总览 KPI 下方新增 2×2 主机图卡（CPU、内存、网络 rx/tx 与链路占比、GPU 使用率/显存），自绘 SVG、无外部 CDN；支持 5 分钟/30 分钟/1 小时/6 小时/24 小时（默认 30 分钟），3 秒刷新且页面隐藏暂停，≥80% 高亮，hover tooltip；daemon 每 2 秒采样写入 `host_metrics_samples`（保留 24h），只读 `GET /api/v1/host/metrics` 服务端降采样每序列 ≤720 点；无 GPU 显示不可用而非 0。
- **默认发布静态根视图**：默认路径/默认发布根频道由固定 Caddy 路由 + 发布视图根（`<channel_id>` 符号链接白名单）提供；新增/删除/启停/发布/取消默认频道只更新视图，**不重写站点片段、不重载 FrankenPHP**；`publish.policy=none`、被抑制、未发布或已删除频道不暴露；自定义路径/别名/旧 live-path/历史按频道访问限制作为例外走受管片段。
- **服务访问访问控制**：流访问控制与管理访问控制各自支持全局 IP/CIDR 允许列表与屏蔽列表；屏蔽优先；默认允许列表为空=全部允许；同时作用于 18100 与 18443；`/health` 与本机回环豁免；管理访问控制默认允许所有（避免新装锁死，仍需登录）。历史 per-channel intranet/custom 作为高级例外保留。
- **服务访问页 4 个标签页与多行 ACL**：发布入口、缺省路径与存储根、访问控制与协议、访问测试；默认发布入口，URL hash（`#entries/#paths/#access/#test`）+ JS 切换保留当前标签，保存/刷新后留在当前标签，无 JS 时全部面板同时可读；流/管理 4 个 allow/deny 列表及入口弹窗/访问测试列表改为多行 textarea（每行一个 IP/CIDR，也支持逗号/空白），空行忽略、保存仍为数组；`paths`/`access` 各有自己的可见提示（JS 同时写入两处），非法 ACL 错误在当前标签可见、不静默。

### Changed / 变更

- **新建频道默认流程简化**：新建频道默认切片 **10 秒**、列表 6（已有/显式 `segment` 优先）；默认启用并自动启动、自动发布、默认静态根即时生效；简单模式新建后无需手动启动/发布/应用发布；高级模式才允许「只处理，不发布」（`publish.policy=none`）或按频道访问限制例外。
- **频道名与描述**：频道名统一仅允许字母、数字、点、下划线、短横线且以字母或数字开头（不支持中文、空格与其他符号）；tvlist 加载、路径/URL、日志目录与前端提交前校验一致；描述字段移到频道名正下方（新建/编辑表单与详情头部），详情元信息行不再重复。
- **频道操作**：频道列表每行最多 3 个按钮（停止、重启或重试、详情；重试覆盖重启时不显示重启），编辑入口移到频道详情页；简单模式详情头部显示「删除频道」；删除改为页内确认对话框（展示频道名/ID、实例数与 PID、归档目标、清理范围，必须输入频道名，执行中禁用并显示「正在删除…」，409 `config.delete_busy` 保留配置可重试）。
- **服务访问端口与协议**：18100（HTTP）与 18443（HTTPS）同为管理端口，提供完整同一站点（管理界面/API/静态资源/流发布路径）；**移除服务访问证书管理**与独立流端口 `publish.port`；证书由管理员自行维护（默认本地自签证书保证 18443 可用）；流访问协议改为 `HTTP / HTTPS / 都支持`（`publish.protocol=http|https|both`，仅作用于流路径；管理面两端口都可用）；旧 `allow/redirect/https_only` 仅做读取/迁移映射。
- **ffmpeg 完整日志**：开启「保存完整输出」时有效日志级别下限提升为 `info`（旧配置 `error/warning` 自动提升）；下载/分块接口返回原文件全文、不截断；旧运行已生成的小日志不追溯变大，新运行或重启后生效；预览等辅助任务固定 `error` 级，异常日志仍可能较小。
- **发布与启动**：新建频道保存后自动启用并启动（`enabled=true`、`desired_state=on` + reconcile），自动发布与自动启动各自独立、失败分别显示并可重试，不回滚已保存配置；已有频道编辑不覆盖管理员手工停止意图。
- **删除清理与 follow**：follow 输出目录与 URL 统一使用最终持久化 `channel_id`（显式自定义 ID、自动派生、删除后同名重建一致）；删除频道/停止时按同一 `channel_id` 清理内存输出目录。
- **总览资源版本与图卡布局**：静态资源带内容哈希版本参数、HTML 不缓存，避免旧 JS 缓存导致主机图卡停在「连接中…」；主机图卡默认 2 列（2×2 两行）、窄屏 1 列，保持紧凑高度（约 100px）。

### Fixed / 修复

- 删除频道：页内确认、409 保留配置可重试、显式自定义 `channel_id` + follow 内存输出目录删除清理、同名重建不串目录；`ProcessBackend::stop()` 未确认终止时保留句柄与任务行。
- 完整日志：增加 158,890 字节原日志的下载全文校验（HTTP/incident），确认接口不截断；修复旧 `warning` 运行级别造成「下载只有少量字节」的误解。
- 频道名中文/空格/前导符号被服务端与前端统一拒绝，非法 tvlist 文件名不加载；描述位置与字段顺序、列表操作按钮上限修正。
- 服务访问/发布边界（QA 2026-12-25 多轮复核）：自动入口策略不被手动入口写回覆盖、抑制状态/手动曝光、失败回滚与代次队列、自动发布入口继承与删除重建、静态视图首次自动发布（悬空 HLS 别名安全判定）等修复。
- 总览主机图卡「连接中…」缓存问题与图卡尺寸修正；主机采样差分、保留清理、空态与 API 接线修复。

### Removed / 移除

- 服务访问证书管理配置与界面：`publish.tls`（证书模式/域名/邮箱/证书私钥路径/HSTS）、证书/端口预检中的证书管理、`publish.tls-check`、相关 UI/错误码；证书改为管理员在主机/站点配置维护，页面/API/日志/诊断不回显私钥。
- 独立流端口配置 `publish.port` 及专用流端口站点；固定 18100/18443；旧 `dedicated-port` 仅保留迁移提示。
- 旧协议值 `allow/redirect/https_only`（仅读取兼容映射）；旧 `public/intranet/custom` 不再作为新界面编辑模型，历史 per-entry 例外保留兼容。

### Known limitations / 未验证

- 18443 默认使用本地自签证书：客户端/浏览器需信任证书或跳过校验；ACME/80/443 未启用、未验证；证书替换由管理员手工/部署完成。
- 默认流访问控制与管理访问控制允许列表为空=全部允许（屏蔽优先）；建议上线后在服务访问配置管理/流允许与屏蔽列表（管理页面仍需登录）。
- 默认发布静态根依赖符号链接、文件系统与 Caddy 权限；`containsSymlink` 仍为输出目录顶层快照校验（既有实现限制）；大量频道长期演进稳定性、真实浏览器视觉/登录会话/自定义 ACL 与协议破坏性组合、自签证书客户端信任仍需部署/QA 验证。
- 目标主机无 GPU 工具时 GPU 图卡显示「未检测到 GPU/不可用」，不伪造 0；18443 外部可达依赖 firewalld 与云安全组放行（放行 18443 的测试环境不代表所有部署默认开放）。
- 服务访问页 4 标签/多行 ACL、默认新建频道公网可访问的默认语义已实现并通过 QA 静态复核；真实浏览器无 JS/hash 切换、保存后停留标签、窄屏与键盘交互待部署后走查。
- 频道 ID「不复用」承诺尚未实现/确认：删除后同名重建仍可能沿用原 ID（旧发布地址可能重新指向重建频道）；后续按最终决定回填文案或实现墓碑/新 ID 机制。
- **1.0.0 线上部署与真实站点/浏览器验收尚未回填**：4 标签无 JS/浏览器点击、hash 切换、保存后停留、多行 ACL 非法行错误可见性、双管理端口 18100/18443、默认静态根即时生效与 ACL 组合仍需部署后走查并补记录。
- 发布提交/tag 推送与 GitHub Release 页面按发布流程完成；`v1.0.0` 之后的线上验收以部署记录为准。

## [0.7.0] — 2026-12-20

Fast channel setup, simple/advanced console mode, channel detail basic view and update history
(T4-85/86/89/90/91, `a245f77`); memory-first output storage, tmpfs detection/prepare, stricter
cleanup and HLS options (T4-80~T4-84, `2fef0f9`); service-access mapping and default-output follow
(T4-87/88/98, `b373412`/`6726dbf`/`d6814de`/`a67586a`); run output backend and UI (T4-77/T4-78,
`e1b1411`/`b4aa621`) with real-site acceptance (T4-79, W109, `b47f17d`); release-retest fixes (`bd4481e`)
and executable-bit fix (`b81eb2e`). A+B+C+D are all included in the 0.7.0 package; 0.6.3 (2026-12-17)
is superseded by 0.7.0.

### Added

- **Fast channel setup and `#description` (T4-85, `a245f77`).** `POST /api/v1/channels` accepts a fast
  payload (`name`, optional `channel_id`, one input URL, optional `profile`, optional `description`
  up to 200 characters) and fills a standard tvlist: `transcode` plugin, one HLS output, segment 2s,
  list 6, `hls.initTime` 1s, `enabled=false`, no automatic publish, preview/quality/restart/hooks/source
  pool off or empty. Output storage uses the final T4-81 behavior: memory-first when a recommended
  tmpfs is available (quota `min(1GiB, free×50%)`, floor `min(16MiB, free×80%)`, `storage.maxAge`
  10m, `deleteThreshold` 1); without tmpfs or with `storageMode: "disk"` it uses disk
  `<media>/hls/<id>` (`deleteThreshold` 3). The same validation, dry-run and preflight chain is used; a fatal preflight does not
  create the channel. `PATCH /api/v1/channels/{name}/basic` (with `if_digest`) changes only input
  URL, encoding profile and description; other tvlist lines are preserved, and a description-only
  change leaves the digest unchanged and does not restart the channel. Channel list/detail return
  `description`; `#description` stays out of digest and plan.
- **Simple / advanced console mode (T4-89, T4-91, `a245f77`).** Default simple mode shows the basic
  list columns, the five-field create form and the service basic view; advanced mode restores the
  full columns, step wizard and all eleven tabs. The mode is a browser preference in `localStorage`
  and changes presentation only. Simple mode keeps an "Advanced information" fold with links to the
  original tabs (the 5.4.1 run-diagnostics entry remains part of T4-77~79).
- **Channel detail basic view and update history (T4-90, `a245f77`).** The detail page shows, in
  order: segment status, cache size, update status, update history; missing data shows "—" or a
  clear empty state. New table `stream_update_history` with daemon collection every 5s, anomaly
  sampling every 10s, event mapping for restart/cleanup/pause/resume/source switch, retention of
  **24h / 500 entries per channel**, and pruning in `cleanup.segments`. New APIs
  `GET /api/v1/channels/{name}/service-summary` and
  `GET /api/v1/channels/{name}/update-history?limit=&since=&kind=&offset=`. Cards refresh every 5s
  and pause while the page is hidden.
- **Memory-first output storage (T4-81, `2fef0f9`).** New output-level
  `outputs[].storage.mode=memory|disk` (plus `mount`/`root`); new configurations default to
  `memory` when a recommended tmpfs is available. Old configurations without `storage` read as
  `disk` (not migrated); channel-level `storage.type=tmpfs` maps to `memory` with the 0.6.2
  directory and checks kept. Memory output requires `storage.maxBytes>0` and at most 80% of the
  mount's available space (`storage.tmpfs.insufficient`); no usable tmpfs returns 422
  `storage.tmpfs.unavailable`; invalid mount/path returns 422 `storage.tmpfs.invalid`. Default
  directory: `<mount>/<serviceRoot>/<channelId>` for memory, `<media>/hls/<channelId>` for new disk
  outputs (old empty path stays `<media>/<channelId>`). Fast create defaults to memory with quota
  `min(1GiB, free×50%)` (floor `min(16MiB, free×80%)`), `storage.maxAge 10m`, `deleteThreshold 1`;
  without tmpfs it uses disk (`<media>/hls/<id>`, `deleteThreshold 3`); `storageMode: "disk"`
  forces/falls back to disk.
- **tmpfs detection and service directories (T4-80, `2fef0f9`).** Reads `/proc/mounts` for tmpfs and
  rechecks with `statfs` magic `0x01021994`; read-only, root and system mounts are excluded;
  `/dev/shm` is preferred, then other mounts by free space; mounts under 128MiB are not recommended
  and a small `/dev/shm` suggests `--shm-size`. `storage.tmpfs.serviceRoot` defaults to
  `streaming2026/live-transcoder`; `preferMount` selects a mount. The channel directory is created
  at save (`storage.tmpfs.prepared`), rechecked/rebuilt at start; a missing or read-only mount makes
  the output FAILED with `storage.tmpfs.unavailable` instead of silently writing to disk. Stop
  clears the directory contents, restart keeps it, delete removes it, and the sweep removes
  unreferenced directories. New APIs `GET /api/v1/system/tmpfs`,
  `POST /api/v1/system/tmpfs/prepare`, `POST /api/v1/system/tmpfs/cleanup`; the system page has the
  probe card with re-detect/prepare/cleanup buttons; `tvatask doctor` prints `storage.tmpfs.*`.
- **Stricter cleanup for memory output and previews (T4-82, `2fef0f9`).** Memory outputs default
  `deleteThreshold` to 1 (disk 3) and the fallback window is `max(15, (list+threshold)×segment)`
  seconds. `cleanup.segments` sweeps memory outputs every 15s (`storage.memorySweepSeconds`, 5–60,
  cannot be disabled when a memory output exists; disk stays 300s) and starts with a sweep;
  `storage.hot` checks memory outputs every 1s (`storage.memoryHotInterval`, 1–5; disk 5s). Leftover
  `.tmp` files are swept. Preview/sprite output defaults to `<paths.media>/preview/<channelId>` via
  the new `preview.path`; when explicitly on tmpfs, retention must be ≤30m or off, otherwise 422
  `preview.retention.too_long_for_tmpfs`; tmpfs previews are swept every 15s, disk previews 300s.
  New `tasks.preview_dir` column locates the directory.
- **ffmpeg HLS flags (T4-83, `2fef0f9`).** `hls.flags` is a comma/space-separated string; default
  flags include `temp_file` and `independent_segments` for normal/ABR/tee outputs;
  `program_date_time` is allowed (default off). `single_file`, `split_by_time`, `iframes_only`,
  `round_durations`, `periodic_rekey`, `second_level_segment_*`, `segment_size` and `enc*` are
  rejected with 422 `hls.flag.unsupported` listing the allowed ones. `hls.initTime` still drops
  `append_list` when active.
- **Service access prefix → storage-root mapping (T4-87/T4-88, `b373412`).** New
  `publish.defaultPath` (default `/`; channel `abc` → `/abc/playlist.m3u8`, configurable to `/live`
  → `/live/abc/playlist.m3u8`), `publish.root` (default `auto`, or an explicit memory-filesystem /
  disk / custom directory), `publish.aliases[]` for extra prefixes and `publish.port` for a
  dedicated stream port. Prefix/root validation returns 422 `publish.invalid`; duplicate/overlapping
  prefixes, reserved names and unsafe paths are rejected. Mapping changes return affected
  channels/outputs with old/new URLs and require `if_digest`; publish/apply/selftest/rollback keep
  the existing `PublishAccessSync` chain. Old `publish.mode` entries and `/live/<id>.m3u8` /
  `/live/<id>/` remain compatible; old `publish.storage.*` is read-only.
- **Default output follows service access; directory ownership/type hints (T4-98, `6726dbf`).**
  New channels and fast-create outputs default to `<service-access default root>/<channel_id>/`
  (`publish.root=auto`: memory-first or disk default; explicit root: that root); fast create no
  longer asks for a path. Output mode supports `pathMode=follow|custom`; advanced config/edit shows
  whether a directory follows service access, is a service-access subdirectory (default path or
  extra prefix, memory/disk/custom type, exposed URL) or is a user-managed custom directory (not
  exposed). `service_access` metadata is returned by the channel/output APIs; `POST
  /api/v1/publish/path-check` validates paths live. Mapping changes move follow-default outputs
  with the root, leave custom directories in place and recompute their exposure; affected lists
  distinguish `changeKind: follow|custom`.
- **Dedicated stream port, derived quota and publish-status prompts (T4-87/T4-98, `d6814de`).**
  `publish.port` (0 or 1024–65535, no conflict with the management port) renders an independent
  stream-only site fragment (no `/admin*`, 404/403) and follows validate→restart→selftest→rollback;
  `publish.stream_site_fragment` can override the fragment path. Follow outputs on a memory root
  without explicit `storage.maxBytes` derive the default quota at runtime
  `min(1GiB, free×50%)` (floor `min(16MiB, free×80%)`) without writing it back to tvlist; explicit
  quota wins, explicit 0 is 422, custom memory outputs still require an explicit quota;
  `service_access` adds `effectiveMaxBytes`/`derivedMaxBytes`. Publish-status prompts use
  `mapping_state` to distinguish saved-not-applied, applied/not-published and published; the
  unpublished 404 remains expected and is not an error.
- **Run output backend: full ffmpeg output and command/exit diagnostics (T4-77, `e1b1411`).**
  `log_ffmpeg_level` accepts `trace` and defaults to `info`; new global `log_ffmpeg_full` (default
  `true`) and per-channel `log.ffmpegLevel`/`log.fullOutput` (`inherit` or override) make changes
  trigger a rolling restart and take effect on the next run (invalid values 422, invalid on-disk
  values fall back). With full output enabled the transcode argv no longer passes `-hide_banner`/
  `-nostats`, `-loglevel` uses the effective level and stdout/stderr is written raw and complete;
  disabled keeps the old behavior. `task_runs` stores `argv`, `exit_reason`, `log_level` and
  `log_full`; startup writes a masked `<log>.cmd` (0600); historical runs report
  `argv_recorded=false` and cleaned logs `log_available=false`. APIs: `runs` list safe summary plus
  `has_argv`/`exit_reason`/`log_available`/`log_bytes`/`log_level`/`log_full`/`retention`;
  `GET /api/v1/channels/{name}/runs/{run_id}`, `.../runs/{run_id}/log?offset=&limit=`
  (`download=1` masked full text) and `GET /api/v1/channels/{name}/exit-summary`; log file paths are
  returned only by the diagnostic endpoint. `LogCleaner` never deletes a running log, keeps the
  latest completed and latest abnormal run, deletes `.cmd` with its log and warns when the limit is
  too small. Tests at this commit: WSL 1144 passed / 0 failed, root 1148 / 0; real daemon + ffmpeg
  evidence reported by development.
- **Run output UI: advanced-mode tab and output-record settings (T4-78, `b4aa621`).** Channel detail
  gets the `outputruns` page/tab (visible in advanced mode; reachable from simple mode's "Advanced
  information"): run list plus selected run with full command (read-only, masked, copy, `.cmd`
  location), complete output viewer/download with path, level and full-record marker, empty/cleaned
  states, abnormal-exit summary and reason panel (retry/events/snapshot/jumps). Output-record
  settings support inherit/on/off and inherit/each level, "maximum recording" (full + `trace`) with a
  second confirmation and restart warning, and restore-inherit; the system page's log-level select
  adds `trace` (default `info`) and the "save full output" switch. Quick entries from "Running
  instances" (command), "Logs" (full output) and event rows open the same data; the transcode
  diagnostic fold labels the current planned command as "used by the next start". `app.js` handles
  boolean settings and chunked output viewing. Tests at this commit: WSL 1168 passed / 0 failed,
  root 1172 / 0; `node --check` passes. Real-site acceptance and browser-click walk-through
  (T4-79) passed in W109 on `b47f17d` (see Fixed below).
### Fixed

- **C batch real-site fixes (W92, `a67586a`).** The dedicated stream-port fragment now validates
  with `--adapter caddyfile`; dedicated `access_filter` instances are renamed
  `tva_stream_<key>` to avoid colliding with the main site; the dedicated fragment ends with
  `respond 404` so unmatched paths do not return an empty 200; prefix overlap validation now also
  rejects an extra prefix that is a parent of the default path (e.g. default `/a/b` plus `/a`).
  These fixes were included in the W105 real-site acceptance (`bd4481e`) and T4-88/T4-98 passed.
- **Credential display in read-only views (T4-79 D1, `b47f17d`).** Input source URLs with
  credentials now render masked in every read-only view: channel list text/title/`data-search`,
  overview compact rows, detail header, input sources tab, services page and embedded
  `publish-init` JSON, events/plan errors/alerts, transcode and config diagnostic argv, source
  pool URLs, and legacy-mode list. `RunOutput::sanitizeText` reuses `IncidentRecorder::sanitize`;
  the masked URL keeps its structure (e.g. `rtsp://***:***@host/path?token=***`). Editable forms
  (create/edit page, configuration tab quick edit and raw config textarea, legacy edit form) and
  backend API semantics are unchanged and still echo/return raw values by design; raw instance
  logs on disk keep the original text for local analysis. Tests on `b47f17d`: WSL core
  **1197 passed / 0 failed** (default user) and **1201 passed / 0 failed** (root, including 4 real
  tmpfs cases); `node --check public/assets/app.js` passes.
- **Run output acceptance and browser walk-through (T4-79, W109, `b47f17d`).** Verified on
  2026-12-20 in a clean worktree `b47f17d` with an independent real FrankenPHP site
  (18791/18792), real daemon/ffmpeg output and Windows headless Edge 159 real clicks: advanced
  "Run output" tab, run switching, full command and copy, chunked full output and download,
  output-record settings and inherit restore, max-recording (full + `trace`), abnormal-exit reason
  panel and quick entries, simple-mode "Advanced information" access, legacy/real-site scans, and
  the D1 credential-display fix; no new defects. Evidence: W109 report
  `t4-79-d1-retest.md` (T4-79 now verified on real site, `b47f17d`).
- **C batch retest fixes (W103/W104, `bd4481e`).** Preserving and re-applying settings mappings
  after saving/deleting/apply of single publish entries (R1); finalize now renders rules with the same
  entries as the deferred sync so `cleanupRules` no longer deletes rules still referenced by the
  current fragments (`mapping_state.groups` reflects real mappings, R2/P2-6); orphan reclamation
  targets only ffmpeg/`tva-sprite` transcoding children and excludes `tva-publish-finalize`/
  `tva-plugin`/`tvatask` control helpers (R3); single-entry publish resolves follow targets
  (P1-4a); changing `publish.root` now rolling-restarts a running follow channel once when its
  `spec_hash` changes (P1-4b); legacy `outputs[].publish.*` is readable and `/live/<id>.m3u8`
  aliases plus old `root-compat`/`live-path` entries are mapped while `dedicated-port` keeps its old
  semantics (P1-5). Tests: WSL 1181 passed / 0 failed, root 1185 / 0; real WSL FrankenPHP verified
  R1/R2/R3 and the legacy alias; browser-click walk-through (T4-79) was completed later in W109.
- **Executable bits for `bin/` in git (`b81eb2e`).** `transcoderd`, `tva-plugin`,
  `tva-publish-finalize`, `tva-sprite` and `tvatask` are tracked as `100755`, fixing a clean
  checkout/package install smoke failure where `bin/tvatask` lacked execute permission; the W105
  temporary package install passed (`PASS=7 WARN=1 FAIL=0`).
- **tvlist line splitting with non-UTF-8 PHP (`a245f77`).** `ConfigLoader`, `HttpKernel`, `View` and
  `ControlServer` used `preg_split('/\R/')`, which in non-UTF-8 mode treats byte 0x85 inside Chinese
  text as a line break; a Chinese description could split into a bogus input line and break the plan.
  Splitting now uses explicit `\r\n|\n|\r`.
- Release verification for 0.7.0: final main (`58fd17a`, R1 fix) has WSL core **1201
  passed / 0 failed** (default user) and **1212 passed / 0 failed** (root, including 4 real tmpfs
  cases and the root-only R1 real-script cases); `node --check public/assets/app.js` passes.
  Per-commit history: A batch 987/991; B batch 1024/1028; C batch 1076/1080 at `a67586a`; T4-77
  1144/1148; T4-78 1168/1172; W104 fixes 1181/1185 (`bd4481e`); T4-79 D1 1197/1201
  (`b47f17d`/`f4096c1`); 0.7.0 release preparation 1197/1201 (`11e4a02`) → **1201/1212
  (`58fd17a`, R1 fix, 0.7.0 final)**. The 0.6.3
  package does not contain these changes and is superseded by 0.7.0.
  **C batch (T4-87/88/98) real-site acceptance passed in W105 (2026-12-20, clean worktree
  `bd4481e`, independent real FrankenPHP site 18791 and stream port 18792); T4-88 and T4-98 are
  verified (real site, W105).** T4-77 and T4-78 are released in 0.7.0; T4-79 is verified
  (real site, W109, 2026-12-20, clean worktree `b47f17d`, independent real site 18791/18792,
  real daemon/ffmpeg and headless Edge 159 browser clicks), including the D1 credential-display fix.
  Known limits: `storage.tmpfs.serviceRoot`, `preferMount`, `memorySweepSeconds` and
  `memoryHotInterval` are config/environment settings only (not editable on the runtime settings
  page yet); old channel-level `storage.type=tmpfs` keeps its 0.6.2 directory/validation behavior;
  WSL lists extra tmpfs mounts (`/run/shm`, `/mnt/wsl`, `/mnt/wslg`) after `/dev/shm`. C batch:
  old `publish.mode=dedicated-port` entries do not automatically convert to the new `publish.port`
  (old entries remain); new mapping entries default to `intranet` (matching old entries keep their
  access); old channels without `pathMode` are not migrated; `storageMode:"disk"` fallback uses a
  custom directory; `service_access` covers HLS/DASH outputs only; the dedicated-stream fragment
  path is imported by the Caddyfile (verified in W105); old per-entry publishes do not
  update `mapping_state`.

### Package

- `live-transcoder-0.7.0-linux-x86_64.tar.gz` — 393,697 bytes, 141 entries,
  sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`, tag `v0.7.0`.
  `MANIFEST` reports `edition: standard`, `files: 119` (120 actual files: `INSTALL.md` is generated
  after the MANIFEST, an existing behavior); the package `VERSION` is 0.7.0.
- The package includes `LICENSE` (Apache License 2.0; sha256
  `a254def42cf676c65ff954665ad7eb8cba3002a1f77558ac6cac088b708bfe79`) and `NOTICE` (sha256
  `8e4c923ffb3d06b6abc40c62b829b71f0cc3a186aa7545fd8dfdbebe7131bbbc`), and the installer deploys both
  into the installation prefix. It contains no `plugins/`, no `maintain/`, and no
  `*.pem` / `*.key` / `*.tpkg` files; the eight files in `bin/` are mode 755; the packaged
  `app.js` matches the repository and passes `node --check`.
- Release verification (WSL, independent prefix/site ports 18795–18798; shared 8080/18100 and the
  community server untouched): fresh 0.7.0 install (root, `--supervisor none`) rc=0, install smoke
  `PASS=7 WARN=1 FAIL=0` (the WARN is the expected health 503 before `start.sh`); after
  `bin/start.sh` health 200, `verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`, page 200 with no PHP
  Warning/`X-Powered-By`, no systemd unit, no `.upgrade-*` residue, `LICENSE`/`NOTICE` match the
  package. Fresh install with `--run-as` (non-root `tvata`) + `--supervisor none`: rc=0 and verify
  8/0/0; `bin/start.sh` run as root drops privileges, and daemon/pid/log/socket are owned by the run
  user; non-root `status.sh` rc=0, `stop.sh` stops it, health 200 (W114 recheck). 0.6.3 → 0.7.0
  upgrade (after `--check`): `--check` `PASS=11 WARN=2 FAIL=0`; upgrade rc=0 `PASS=18 WARN=3 FAIL=0`,
  backup created (e.g. `upgrade-20261220-193558`), old PID exits, VERSION 0.7.0, health 200, verify
  8/0/0, `LICENSE`/`NOTICE` updated for 0.7.0, no `.upgrade-*` residue; on a `--run-as` prefix the
  process/pid/log/socket remain owned by the run user and non-root `status.sh` rc=0 (W114 recheck).
  Rollback: `--rollback <backup>` rc=0 `PASS=10 WARN=0 FAIL=0`, VERSION 0.6.3, health 200, verify
  8/0/0, `LICENSE`/`NOTICE` restored to 0.6.3, process/pid owner is the run user (using the 0.7.0
  package's `upgrade.sh`), no `.upgrade-*` residue; upgrading again passes (`PASS=18 WARN=3 FAIL=0`).
  systemd mode: W112 on the 11e4a02 package ran `install-service.sh --supervisor systemd` rc=0, unit
  active, health 200, verify 8/0/0 (not repeated in W114; the R1 fix did not change the systemd
  branch). EPERM: root process + non-root `status.sh` → rc=0 and marks "run by another user root";
  non-root `stop.sh` → rc=4, does not delete the pid, process stays alive; root stop works.
- R1 (W112 on the 11e4a02 package found P1 R1: with `--run-as` non-root and script start/stop, root
  running `upgrade`/`rollback`/`start.sh` still started the daemon as root, non-root status falsely
  reported stopped rc=3, and stop deleted the pid while the process kept running) was fixed in
  **`58fd17a`**: `start.sh` auto-drops privileges, `upgrade.sh` `svc_start`/`svc_stop` drop privileges
  by prefix owner, `status`/`stop` distinguish EPERM/ESRCH, and stop without permission returns
  rc=4 without deleting the pid. W114 rechecked R1-a/b/c and the root regression with the new
  package (`3ec0c508…`); all passed. Known boundary: after rolling back to 0.6.3 the prefix restores
  the old 0.6.3 `start.sh`/`status.sh`/`stop.sh`; running the old `bin/start.sh` as root after that
  rollback starts a root process per the old behavior, while using the 0.7.0 `upgrade.sh` to
  start/stop/rollback follows the run user. This is recorded in the acceptance report; the old
  package is not modified.
- Tests: core **1201 passed / 0 failed** (WSL default user) and **1212 passed / 0 failed** (root,
  including 4 real tmpfs cases and the root-only R1 real-script cases) at **`58fd17a`**; `node
  --check public/assets/app.js` passes. Earlier release-preparation measurement (`11e4a02`/`b47f17d`)
  was 1197/1201. Per-commit history: A batch 987/991; B batch 1024/1028; C batch 1076/1080 at
  `a67586a`; T4-77 1144/1148; T4-78 1168/1172; W104 fixes 1181/1185 (`bd4481e`); 1197/1201
  (`b47f17d`/`f4096c1`, T4-79 D1; `11e4a02`, 0.7.0 release preparation) → **1201/1212
  (`58fd17a`, R1 fix, 0.7.0 final)**.
- 0.6.3 (2026-12-17) is superseded by 0.7.0.

## [0.6.3] — 2026-12-17

Console-button regression fix in the 0.6.2 package.

### Fixed

- **Console buttons stopped responding in 0.6.2 (`7593bf0`).** `public/assets/app.js` passed `await`
  inside a non-`async` `click` listener (the `publish-publish` branch). Browsers rejected the whole
  script with a SyntaxError, so every console button handled by `app.js` (start/stop/publish and
  others) did nothing. The listener is now `async`; a narrow test asserts it. 0.6.2 is superseded by
  0.6.3; upgrading is recommended. Verified: `node --check` passes on the 0.6.3 package's `app.js`
  and fails on the 0.6.2 package's `app.js`.

### Package

- `live-transcoder-0.6.3-linux-x86_64.tar.gz` — 307,669 bytes, 134 entries,
  sha256 `4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`, tag `v0.6.3`.
  `MANIFEST` reports `edition: standard`, `files: 112`.
- The package includes `LICENSE` (Apache License 2.0) and `NOTICE`, and the installer deploys both
  into the installation prefix. It contains no `plugins/`, no `maintain/`, and no
  `*.pem` / `*.key` / `*.tpkg` files.
- Release verification: fresh install without systemd (`--supervisor none`) rc=0, `start.sh` →
  `/health` 200; 0.6.2 → 0.6.3 upgrade `PASS=18 WARN=3 FAIL=0`, rollback `PASS=10 FAIL=0` back to
  0.6.2; `node --check` passes on the 0.6.3 package `app.js` and fails on 0.6.2's.
- Tests: core **947 passed / 0 failed** (0.6.3 tree, WSL default user; root count not separately run).

## [0.6.2] — 2026-12-17

Installation defaults, HLS segment lifecycle, cleanup and tmpfs storage protection.

### Changed

- **Install no longer installs a systemd unit by default (`0dcda6e`).** `install.sh --supervisor`
  now defaults to `none`: no unit is written and no service is started; the installer points at
  `bin/start.sh` / `bin/stop.sh` / `bin/status.sh`. Passing `--supervisor systemd|systemd-user|auto`
  installs a unit explicitly. In `none` mode the smoke health check is non-strict (health WARN).
  The installer records the PHP path in `var/state/php-path` and `start.sh` prefers it; `start.sh`
  checks `var/run` before starting; `stop.sh` / `status.sh` print a hint when a unit exists.
  `upgrade.sh` starts/stops via `start.sh` / `stop.sh` when there is no unit. The `INSTALL.md`
  template now reads install → `start.sh`, with systemd as an optional final step.
- **Default output target for new channels follows `paths.media` (`fe53b04`).** The creation
  wizard defaults to `<paths.media>/hls/<channel name>` (`<prefix>/var/media/...`) instead of a
  hard-coded `/data/streaming`; the target remains editable in the console.

### Fixed

- **Expired HLS segments are deleted automatically (`fe53b04`).** HLS parameters always add
  `delete_segments` plus `-hls_delete_threshold`; new `outputs[].deleteThreshold` (range 1–100,
  default 3; 0 is rejected because FFmpeg requires ≥1). The retention window is roughly
  `list + threshold`. Measured: a running channel keeps about `list + threshold` segments and
  older ones are removed; after a stream outage restart about `threshold` extra segments remain
  and are handled by the periodic sweep.
- **Preview and sprite retention is enforced (`b08145b`).** `preview.retention` (default 6h,
  `off`/0 disables) actually deletes expired images by mtime; non-images, subdirectories and
  symlinks are untouched; one newest sprite file per extension is always kept. It runs inside
  the `cleanup.segments` periodic job with per-job error isolation; `segment_sweep_seconds=0`
  disables only the segment fallback while previews still run every 300 s; event
  `storage.preview_sweep`; the `todo.preview_retention` item is removed.

### Added

- **Startup fast start `hls.initTime` (`5879e57`).** New per-channel key, default `1s`, `off`/0
  disables, range 0–60 s, effective only when 0 < initTime < segment. When effective it adds
  `-hls_init_time` and aligns keyframes with a `-force_key_frames` piecewise expression (first
  `list` segments at init, later ones at segment). Measured with segment=6, list=3: 18.65 s to
  collect 3 segments when off, 3.91 s when on. **Trade-off:** FFmpeg 8.0.1's `append_list` cannot
  be combined with `hls_init_time`, so `append_list` is dropped while initTime is effective (the
  playlist is rewritten with epoch numbering after a restart); setting `hls.initTime off` restores
  the previous behavior. An explicit `video.gop` is kept; with `copy` only `init_time` is added.
- **Periodic fallback sweep for expired segments (`a2cbeef`).** New runtime setting
  `segment_sweep_seconds` (default 300 s, `0`/`off` disables); the daemon runs `cleanup.segments`
  periodically and once at startup. Only `hls`/`dash` outputs are scanned; anything referenced by
  a playlist/manifest is never deleted; unreferenced files are deleted only when older than the
  window; `init.mp4` is never deleted; expired entries of stopped channels are cleared too; live
  playlists are not deleted; event `storage.sweep`. Window =
  `max(60, (list_size + delete_threshold) × segment_duration)` seconds.
- **tmpfs storage quota and protection (T4-46, `9396244`).** `storage.type=disk|tmpfs`; tmpfs
  requires `storage.maxBytes>0` (else 422); new `storage.root` (default derives
  `<media>/<channelId>`) and `storage.maxAge` (`off`, default 0). A 5 s hot check warns at ≥80%
  (`storage.warn`), cleans unreferenced old segments across channels down to 88% at ≥90%
  (`storage.high` / `storage.cleaned`), and at ≥95% pauses low-priority channels in ascending
  priority (`PAUSED`, `storage.pause` / `storage.emergency`), resuming them automatically
  (`storage.resume`) once usage drops. Playlist-referenced or newest segments, files written
  within 5 s, `init.mp4` and sprites are never deleted. Admission: capacity =
  `floor(mount total × 90% / this channel's maxBytes)`; creation returns 422, start goes `PAUSED`
  with `storage.admission_denied`. The system page gains a tmpfs card; the wizard gains storage
  fields; `tasks` adds `storage_max_age` / `priority`, `channels` adds
  `storage_paused` / `storage_paused_at`.

### Known limitations

- tmpfs checks do not include inode usage; `/proc/mounts` makes it Linux-only; the 95% pause
  estimate is based on the configured `maxBytes`; protection recognizes task rows only; enabling
  `hls.initTime` drops `append_list` as described above.

### Package

- `live-transcoder-0.6.2-linux-x86_64.tar.gz` — 307,581 bytes, 134 entries,
  sha256 `5e7ce6e1017e0d57c70549826c12931d971ed1eee88859901ac67c3d87285b18`, tag `v0.6.2`.
  `MANIFEST` reports `edition: standard`, `files: 112`.
- The package includes `LICENSE` (Apache License 2.0) and `NOTICE`, and the installer deploys
  both into the installation prefix. It contains no `plugins/`, no `maintain/`, and no
  `*.pem` / `*.key` / `*.tpkg` files.
- Release verification (24/24 checks): default install without systemd (`--supervisor none`)
  rc=0, `VERSION 0.6.2`, no unit and no daemon, installer points at `start.sh`;
  `start.sh` → `/health` 200; `stop.sh` → no process (health reports daemon offline after the
  lease expires); explicit `--supervisor systemd` creates an active unit with `/health` 200;
  0.6.1 → 0.6.2 upgrade without a unit (via `start.sh`/`stop.sh`) `PASS=18 WARN=3 FAIL=0`;
  rollback `PASS=10 FAIL=0` back to 0.6.1; `LICENSE`/`NOTICE` present in the install prefix.
- Tests: core **944 passed / 0 failed**, **947** with the root-only real tmpfs cases.

## [0.6.1] — 2026-12-13

Fixes for the three limitations listed under 0.6.0 plus two issues found during release
verification. No other feature changes.

### Added

- **Manual recovery from quarantine (T6-22).** Tasks quarantined with an empty
  `next_attempt_at` used to be stuck forever (the circuit breaker gate takes `PHP_INT_MAX`).
  Added a `task.retry` control action with a CLI (`bin/tvatask retry <channel> [role]`), an
  API endpoint (`POST /api/v1/channels/<name>/actions/retry`) and a "Retry" button in the
  console. It clears attempts, `next_attempt_at`, `next_restart_at`, `stall_since` and the pid
  flags, writes a `task.retry` event and reconciles immediately; when the task is already
  running it returns `running` and does not kill the process. A migration backfills a
  "migration time + 900s" window for historical quarantined rows with an empty
  `next_attempt_at` and emits `task.quarantine.backfill` (idempotent). `restart` deliberately
  does **not** clear quarantine — it returns `quarantined=true` with a `retry_hint`. Verified:
  a constructed `QUARANTINED`/`attempts=5`/`next_attempt_at=NULL` task reaches `RUNNING` about
  1.2 seconds after `tvatask retry`, with events `task.retry` → `task.started`.

### Changed

- **Publish entries report "not published" instead of failing (T6-23).** A `/live/<id>/` 404
  is the expected result of *not having published*, not a missing `install-site` block: the
  publish mapping is inserted into the site fragment dynamically when an administrator
  publishes in "Service access". Derived entries now report `published=false` /
  `status=unpublished`, are **not counted as errors** (`errors=0`), and show "takes effect
  after publishing" with a one-click publish action; the service-access page shows a top
  notice and the channel publish URL carries the same hint. `INSTALL.md` gained a publishing
  section (no automatic publishing, both publish paths, expected `curl` 200, how to diagnose a
  404). Measured: with the original fragment the publish-map block and `handle_path /live`
  route are absent and `/live/<id>/` returns 404; after publishing 200 within 3 seconds,
  404 about 4 seconds after removing the entry, 200 within 3 seconds after publishing again.
  **Not publishing automatically is a deliberate trade-off** — exposing a stream should be an
  explicit action — so a 404 on `/live` means "not published", not a fault.

### Fixed

- **multi-pass convergence (T6-18).** Pass 1 used `-an`, so the two passes encoded different
  stream sets. When audio starts before video, `-r` (CFR) duplicates frames in pass 2 but not
  in pass 1; a 1–2 frame difference leaves x264 with insufficient mbtree statistics
  (`Incomplete MB-tree stats file` / `2pass curve failed to converge`, exit code 187). Pass 1
  no longer uses `-an`, so both passes encode the same streams (cost: one extra audio encode
  in pass 1). Verified: 20 consecutive runs of the same source all succeed with exit code 0.
  multi-pass remains **off by default** and is limited to **file-based single-output** tasks;
  live and multi-output tasks are rejected with 422.
- **Sprite refresh (T6-19).** New `sprite.refresh` setting: `off` (default), `60s`, `5m`. At
  most one sprite batch runs per channel; overlapping triggers queue serially instead of
  piling up. A failed refresh uses the existing backoff and does not mark the channel
  DEGRADED; `off` behaves exactly as in 0.6.0. There is **no lower bound** on the interval: a
  very small value runs batches back-to-back and keeps using CPU. Measured with a 10s
  interval: `generated_at` updates every 10–11 seconds and each refresh emits a
  `task.batch.refresh` event.
- **On-demand cold start (T6-20).** When a channel idles out, the playlists and segments
  directly under its HLS/DASH output root are removed (not recursive; `preview/` and sprite
  artifacts are kept). A normal operator stop does **not** clear them. While idle, a request
  for the playback URL returns **404** (never a stale playlist); the request wakes the channel
  through the site access log, and a retry after about **2–4 seconds** returns **200** with a
  fresh `EXT-X-MEDIA-SEQUENCE`. Playing clients poll every 1–2 seconds, count as activity and
  are not idled out. Remaining limitation: the first request is a 404 and players must retry;
  returning `503` + `Retry-After` requires the site fragment (`shared/install`) and is not
  part of this release.
- **License files are now installed (T6-21).** The package already carried `LICENSE` and
  `NOTICE`, but the installer did not copy them into the install prefix and upgrades left
  them stale. Both are now deployed by `install.sh`, refreshed by `upgrade.sh` and restored
  on rollback, as required by Apache-2.0 §4(a)/§4(d).

### Package

- `live-transcoder-0.6.1-linux-x86_64.tar.gz` — 285,403 bytes, 133 entries,
  sha256 `f32262631668309cc7d4df0d8de5f0438aade015696c93c983b7a0af1f9bf251`, tag `v0.6.1`.
  `MANIFEST` reports `edition: standard`, `files: 111`.
- The package includes `LICENSE` (Apache License 2.0) and `NOTICE`, and the installer deploys
  both into the installation prefix (commit `e7455e4`). It contains no `plugins/`, no
  `maintain/`, and no `*.pem` / `*.key` / `*.tpkg` files.
- Release verification (24/24 checks): fresh install with a site `PASS=8 WARN=0 FAIL=0`
  (`VERSION 0.6.1`, service active+enabled, `/health` 200, `LICENSE`/`NOTICE` present in the
  prefix); 0.6.0 → 0.6.1 upgrade `PASS=21 WARN=3 FAIL=0` ("upgrade complete, new version
  0.6.1"); rollback `PASS=10 FAIL=0` back to 0.6.0; install/upgrade without a site
  `PASS=17 WARN=4 FAIL=0` (health step SKIP, no automatic rollback); CLI exposes `retry`.
- Tests: core **832 passed / 0 failed**, including two assertions that the license files are
  deployed with the installation (`e7455e4`).

## [0.6.0] — 2026-12-13

Community edition relicensed to **Apache License 2.0**.

### Added

- fMP4 HLS segments (`hls.segmentType=fmp4`, default remains MPEG-TS) with `init.mp4`,
  configurable low-latency part duration field.
- On-demand transcoding: channels start on viewer request and stop after an idle timeout,
  with a warm-up window so a start is not immediately followed by a stop.
- Loudness normalization (`audio.loudness=off|ebu|dialnorm`).
- Thumbnail and sprite batch jobs, with a descriptor file mapping each tile to a timestamp,
  plus input preflight via ffprobe (`preflight.input`).
- Channel ID management: channel IDs are visible in the console, can be supplied at
  creation, are persisted immediately and are immutable afterwards.
- Configurable transcode log level (`error`/`warning`/`info`/`verbose`/`debug`).
- Source pool with per-protocol reachability probing (RTSP/RTMP/HLS/HTTP-TS/file) and
  failover switching on stream loss.
- Unified failure backoff and circuit breaking; orphan process reclamation; storage quota
  enforcement with 80/90/95 thresholds.
- Zero-argument installer; systemd, systemd-user or direct start/stop; standalone
  `uninstall-service`; unit enablement fixed so services start on boot.
- Lease takeover after a clean stop, so the daemon can restart immediately.
- Shared install scripts now resolve the subsystem and its state database/configuration
  for multiple subsystems, and `upgrade.sh` no longer assumes the transcoder layout.

### Changed

- Upgrade health check now skips (with a warning) for installations without a web site
  instead of failing and rolling back; installations with a site still require HTTP 200.

### Known limitations

> multi-pass, sprite refresh and the on-demand cold start listed below are fixed in 0.6.1
> (2026-12-13); 0.6.0 packages still behave as described here.

- **LL-HLS is not supported.** The bundled FFmpeg has no low-latency HLS options;
  selecting it reports an explicit error rather than pretending to support it.
- **multi-pass encoding is experimental** (default off). Roughly half of test runs finish
  with an x264 two-pass convergence error even though the output is complete.
- Sprite images are generated once per channel start, not periodically.
- On-demand transcoding may serve a stale playlist on the very first request; it depends
  on the site access log for activity, and older site fragments need reinstallation.
- Per-client capability-based rendition switching is not implemented.

### Package

`live-transcoder-0.6.0-linux-x86_64.tar.gz` — 277,071 bytes, 131 entries,
sha256 `87b0587c2fd72f7a5bf649cb6697491b5b8c269b56222f049f1c09aabac03d3b`.

> The 0.6.0 package was built before the license change and does not contain the
> `LICENSE`/`NOTICE` files. Starting with the next release, both files are included in the
> package (the source repository has been Apache-2.0 since this release).

## [0.5.3] — 2026-12-10

- `verify.sh` no longer reports false failures for directories when run as a non-root user.
- Site fragment comment now states whether admin access control is enabled.

Package: `live-transcoder-0.5.3-linux-x86_64.tar.gz` — 224,650 bytes, 118 entries,
sha256 `68bab7f6adc95032c5bee1b3475ccb4db4c2baa8a185f9256b041675a6176769`.

## [0.5.2] — 2026-12-10

- Optional CIDR access control for the admin surface (`install-site.sh --manage-allow`,
  `--access-rules-file`).
- `upgrade.sh` now replaces the `install/` scripts during upgrade and restores them on
  rollback.
- Fixed `/favicon.ico` requests, and a misleading comment in `verify.sh`.

## [0.5.1] — 2026-12-10

- Fixed `/admin` and channel detail pages returning 404.
- `install-service.sh` now starts the service after enabling it.

## [0.5.0] — 2026-12-10

- First release of the standard edition as a standalone package, with commercial
  capabilities moved into separately distributed signed plugin packages.
- Plugin installer with signature verification, manifest and version checks.
- License and distribution documents (LICENSE, CLA, public README) added.

## Earlier releases

0.4.0 and earlier were published as dual community/enterprise packages. They are
superseded and their artifacts are frozen.
