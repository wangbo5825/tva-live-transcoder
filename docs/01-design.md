# 直播转码子系统设计

> 设计文档导航：[README.md](README.md) · 版本与许可：[11-editions.md](11-editions.md) · 仓库约定：[AGENTS.md](AGENTS.md)

> **设计基线（2026-12-06 校准）**：本文描述**目标设计**，不等于当前实现。实现现状与证据见 [03-ui-design.md 第 9 节](03-ui-design.md#9-原型设计-vs-实现现状2026-12-06-校准) 与 [AGENTS.md 第 7 节](AGENTS.md#7-当前进度2026-12-06)。标记：**已验证**（有代码/函数证据）／**未验证**（本机 Windows 无 PHP，未复核）／**未落地**（设计存在但代码无对应实现）。
> 组件图、类清单、API 表中带有「〔未落地〕」标记的条目，均为设计意图而非既成事实，禁止据此宣称已完成。

> 参考：
> - 旧插件契约：[v2026 _default.php](../../v2026/lib/inc/plugin/_default.php)（old 插件方式的当前可读实现）
> - v2026 插件拆分：[hls.php](../../v2026/lib/inc/plugin/hls.php)、[timeshift.php](../../v2026/lib/inc/plugin/timeshift.php)、[streampush.php](../../v2026/lib/inc/plugin/streampush.php)
> - 运行时与源健康：以本目录 [04-functional-design.md](04-functional-design.md) 的契约实现，不再依赖外部草案。

---

## 1. 设计概览

### 1.1 目标

用一个 **PHP 任务管理器** 管理 **ffmpeg 转码任务**：频道配置（tvlist）→ 插件生成任务计划 → 运行时拉起进程 → 健康探测与自愈 → 状态落 SQLite。插件决定“做什么”，运行时决定“怎么可靠地跑”。

### 1.2 组件图

```
┌──────────────────────────────────────────────────────────────┐
│ 接入层   bin/tvatask（CLI）   htdocs / API（frampp 站点）      │
├──────────────────────────────────────────────────────────────┤
│ 控制层   ControlClient → var/run/transcoder.sock → CommandBus │
├──────────────────────────────────────────────────────────────┤
│ 运行时   transcoderd（单实例常驻）                             │
│          ReconcileEngine → Planner → Scheduler → Supervisor   │
│          LeaseKeeper / HealthEngine / SourceManager           │
│          StateStore / LogManager / CleanupManager             │
├──────────────────────────────────────────────────────────────┤
│ 插件层   transcode（内置） | legacy 适配器（hls/timeshift/…）  │
│          manifest + schema + plan                             │
├──────────────────────────────────────────────────────────────┤
│ 适配层   SourceAdapter / SinkAdapter / ProfileResolver /      │
│          WatermarkBuilder / PublishDriver                     │
├──────────────────────────────────────────────────────────────┤
│ 基础设施 SQLite / ProcessBackend / ffmpeg / frampp Caddy      │
└──────────────────────────────────────────────────────────────┘
```

### 1.3 关键原则

- 插件**只描述**任务，不执行进程、不写状态库。
- `transcoderd` 是唯一写配置与状态库、唯一创建/停止进程的进程；CLI/HTTP 通过控制 socket 提交命令。
- 配置与状态分离：tvlist 是配置权威，SQLite 是运行状态权威，内存状态可随时重建。
- 计划与执行分离：Planner 生成 argv，运行时只做白名单渲染与受限重写。
- 状态可对账：desired 与 observed 同时持久化，进程身份三元组校验，禁止 PID 权威。
- 先 CLI 后 UI；先单机后多节点。

### 1.4 分层与依赖规则

| 层 | 主要内容 | 允许依赖 |
|---|---|---|
| 接入层 | CLI 命令、HTTP 控制器、Web 页面 | 应用层、控制客户端 |
| 应用层 | 频道、编码参数、发布、系统用例编排 | 控制客户端、领域契约 |
| 控制层 | Unix socket 服务端、命令总线、幂等与审计 | 运行时用例、领域契约 |
| 运行时 | reconcile、计划、调度、进程、健康、源、租约、清理 | 领域契约、插件接口、基础设施接口 |
| 插件层 | `transcode` 与 legacy 适配器 | 领域契约、适配层接口 |
| 适配层 | 输入/输出/参数/水印/发布驱动 | 领域契约、基础设施接口 |
| 基础设施 | SQLite、进程、文件、时钟、ffmpeg、Caddy | 无（最底层） |

规则：

- 依赖只能自上而下；基础设施不得反向依赖运行时或插件。
- 运行时只依赖 `PluginInterface`，不依赖具体插件类。
- 插件禁止依赖 `StateStore`、`ProcessBackend`、`Supervisor` 等具体实现。
- 所有外部副作用（DB、文件、进程、网络）只允许出现在基础设施层。
- 通过构造注入接口，便于单测替换时钟、进程与文件系统。

### 1.5 进程模型与调度循环

- 进程拓扑：`frampp`（Web/API，可多 worker）＋ `transcoderd`（单实例）＋ ffmpeg 子进程＋ frampp 内嵌 Caddy。
- `transcoderd` 单线程事件循环，默认 tick 1000ms；单轮工作量预算 200ms，超时工作切片到后续 tick。
- 子进程：`proc_open`（argv 数组）+ `setsid`；stdout/stderr 非阻塞读取；`proc_get_status` 回收；禁止 shell。
- 探针：非阻塞 socket/`stream_select` + 严格 deadline；单轮总预算 2000ms 且不超过租约 TTL/2，不得阻塞 reconcile。
- 数据库：WAL、单写者；状态迁移与事件同事务；`busy_timeout=5000`；读连接使用只读模式。
- 周期作业：`Scheduler` 按 interval/timeout 执行健康采样、清理、日志轮转、预览图、质量检查；重叠抑制，不与 reconcile 争抢。
- 时间：超时使用单调时钟，状态时间使用 UTC epoch 秒。
- 信号：SIGTERM/SIGINT → 停止接收命令 → 停止子进程 → 释放租约 → 退出；未捕获异常记录后进入下一 tick，连续异常使 `/health` 降级。

### 1.6 控制平面与数据所有权

为避免 Web 进程与守护进程同时写状态，采用单写者模型：

- CLI 与 HTTP 不直接写 SQLite，也不直接改 tvlist；统一通过 `var/run/transcoder.sock`（`root:root 0600`）发送 JSON 命令。
- 命令包含 `request_id`、`actor`、`action`、`payload`、可选 `if_digest`；服务端按 `request_id` 去重，串行执行。
- 配置写入只在守护进程内完成：`ConfigService` 写 `.staging` → 校验/预检/计划 → `rename` 原子替换 → 计算 digest → 触发 reconcile。
- 读取：UI/API 默认使用只读 SQLite 连接或 socket `query`；不读进程内缓存，不推算状态。
- 守护进程未运行：写命令返回 `503 control.unavailable`，CLI 退出码 3；UI 显示“管理器未运行”。

数据所有权：

| 数据 | 唯一写者 | 读取方 |
|---|---|---|
| `config/tvlist/*` | `ConfigService`（守护进程内） | API、Planner、审计 |
| `channels/tasks/task_runs/task_events` | `StateStore`（守护进程内） | UI、API、CLI |
| `source_pool` / `supervisor_lease` | `StateStore` | UI、审计 |
| `plan_snapshots` | `Planner` | UI、diff、审计 |
| `stream_health_samples` / `quality_samples` | `StallMonitor` / `QualityProbe` | UI、告警 |
| `publish_mappings` | `PublishService` | UI、探针 |
| `metrics_samples` | `shared/monitor` 采集器 | UI、告警 API |
| 实例日志 | `LogManager` | UI、下载 |

事务边界：

- 一次状态迁移一个事务；状态与对应事件必须同事务提交。
- 先写 `STARTING/STOPPING` 意图，再执行进程副作用，最后写实际结果；失败写 `FAILED` 并保留原因。
- 进程副作用失败不得回滚已提交事件；通过后续状态修正保证可对账。

### 1.7 模块与类清单

| 模块 | 主要类 | 职责 |
|---|---|---|
| 接入 | `CliApplication`、`HttpController` | 参数解析、鉴权、调用控制客户端 |
| 控制 | `ControlServer`、`CommandBus`、`ControlClient` | socket 收发、幂等、审计、错误码 |
| 应用 | `ChannelService`、`ProfileService`、`PublishService`、`SystemService` | 用例编排与权限边界 |
| 配置 | `ConfigLoader`、`ConfigValidator`、`ConfigSchema`、`ConfigService` | 解析、校验、默认值、原子写 |
| 计划 | `Planner`、`PlanSnapshot`、`PreflightRunner` | 生成与预检、快照、diff |
| 调度 | `ReconcileEngine`、`Scheduler`、`QueueScheduler`、`LeaseKeeper` | 单轮对账、周期作业、容量排队、租约续租 |
| 执行 | `Supervisor`、`ProcessBackend`、`ProcessHandle`、`ProcessIdentity` | 拉起、停止、判活、adopt |
| 健康 | `HealthEngine`、`ProbeRegistry`、`StallMonitor`、`SourceManager`、`SourceProbe` | 探针、stall、降级、切源、防抖 |
| 参数 | `ProfileRegistry`、`ProfileResolver`、`WatermarkBuilder` | `name@N` 版本、合并键、水印 |
| 发布 | `PublishService`、`PublishDriver`、`CaddyAccessClient` | 子路径/端口、访问规则、探针 |
| 状态 | `StateStore`、`Migrator`、`EventLog` | SQLite 访问、迁移、事件 |
| 运维 | `LogManager`、`CleanupManager`、`CapabilityProbe`、`CapabilityIndex`、`QualityProbe`、`PreviewExporter`、`StorageGuard` | 日志、清理、能力、质量检查、预览图、存储保护 |
| 共享 | `shared/monitor` 的 `Collector`、`RuleEngine`、`AlertApi` | 指标、规则、告警接口 |

**类清单落地状态（以 `src/bootstrap.php` 实际加载为准）**：

- **已落地**：`ControlServer`/`ControlClient`、`ConfigLoader`/`ConfigValidator`、`Planner`、`PreflightRunner`、`ReconcileEngine`、`Supervisor`、`Scheduler`、`HealthEngine`、`QualityProbe`/`QualityEngine`、`AlertEvaluator`、`StateStore`/`Migrator`、`ProcessBackend`/`ProcessHandle`/`ProcessIdentity`、`ProfileRegistry`、`CapabilityProbe`/`CapabilityIndex`、`LogCleaner`、`CleanupManager`、`HttpKernel`/`View`、`AdminUserStore`（用户名密码登录）、`transcode` 插件。
- **〔未落地〕**：`Application` 层全部（`ChannelService`/`ProfileService`/`PublishService`/`SystemService`）、`Adapter` 层（`SourceAdapter`/`SinkAdapter`/`ProfileResolver`/`WatermarkBuilder`/`PublishDriver`）、`CommandBus`、`SourceManager`/`SourceProbe`/`StallMonitor`/`ProbeRegistry`、`QueueScheduler`/`LeaseKeeper`（租约逻辑直接在 `transcoderd` 与 `StateStore`）、`LogManager`/`PreviewExporter`/`StorageGuard`、`PublishService`/`CaddyAccessClient`、`legacy` 适配器、`shared/monitor` 全部（`shared/` 目前仅 `README.md`）。
- 说明：当前能力由 `transcode` 插件内直接实现（如水印/合并/预检在 `src/Plugin/Transcode/Plugin.php`），尚未抽成本文所列的适配层接口；告警为 `AlertEvaluator` 实时计算，**不落库**，与第 7 章「采样存储/规则引擎」描述有差距。

### 1.8 关键流程（模块协作）

| 流程 | 入口 | 协作顺序 | 结果 |
|---|---|---|---|
| 保存配置 | `PUT /channels/{name}` | ControlServer → ChannelService → ConfigLoader/Validator → Planner/preflight → ConfigService 原子写 → digest → Reconcile | 409/422 或提交成功 |
| 单轮对账 | tick | ReconcileEngine → StateStore → Planner → QueueScheduler → Supervisor → ProcessBackend | 启动/停止/重启/adopt |
| 启动实例 | 对账 | 租约校验 → preflight → prepare → 渲染 argv → spawn → `task_runs` | RUNNING 或 FAILED |
| 停止实例 | 命令/对账 | Supervisor → StopPolicy → TERM/KILL 进程组 → 状态 | STOPPED/ORPHANED |
| 切源 | HealthEngine | SourceManager → SourceProbe → 受限重写 → Supervisor 重启 → 事件 | `source.switch` |
| 发布入口 | `POST /publish` | PublishService → PublishDriver → CaddyAccessClient → 映射/探针 | unpublished/active/error 或回滚；**未发布（unpublished）不计异常**（0.6.1） |
| 升级 | CLI | 停服务 → 备份 → 迁移 → 启动 → doctor | 可回滚 |

### 1.9 错误模型

统一响应：`{ok:false, code, message, field?, details?, retryable?}`。

| 类别 | 典型 code | 处理 |
|---|---|---|
| 参数/配置 | `config.invalid`、`schema.invalid` | 400/422，字段定位，不重试 |
| 冲突 | `config.conflict`、`channel.exists`、`delete.busy` | 409，提示覆盖/重试 |
| 鉴权 | `auth.missing`、`auth.invalid` | 401，不重试 |
| 控制面 | `control.unavailable` | 503，提示启动 transcoderd |
| 容量 | `capacity.exhausted` | 队列等待，非错误 |
| 运行时 | `preflight.failed`、`spawn.failed`、`health.failed` | 任务 FAILED/BACKOFF，写事件 |
| 发布 | `publish.apply_failed` | 回滚旧规则，保留错误 |

- 所有错误必须落事件或日志，禁止只返回空响应。
- 对外响应不含堆栈、绝对路径、SQL/表名、组件版本；管理端错误页只给原因与错误码，详细信息只进日志。**唯一例外**：高级模式「运行输出」诊断接口/视图可返回并显示本次运行的服务器日志文件位置（T4-77/T4-78 已发布（0.7.0，`e1b1411`/`b4aa621`）。
- 可重试错误带 `retryable=true` 与建议等待时间；不可重试错误带修复建议。
- HTTP 状态码只表达协议语义，具体原因在 `code` 与事件中。

### 1.10 扩展点

| 扩展点 | 契约 | 用途 |
|---|---|---|
| 插件 | `PluginInterface` + `PluginManifest` | 新流/协议/业务类型 |
| 输入 | `SourceAdapter` | 新输入协议与选项 |
| 输出 | `SinkAdapter` | 新封装/推流目标 |
| 参数 | `ProfileResolver` | 新编码器/硬件/滤镜组合 |
| 水印 | `WatermarkBuilder` | 新水印策略 |
| 发布 | `PublishDriver` | 新发布方式 |
| 探针 | `ProbeRegistry` | 新健康判定 |
| 清理 | `CleanupPolicy` | 新保留策略 |

契约稳定性：`manifest.version` 与 `#schema <n>` 共同标识兼容性；新增可选字段向后兼容，删除/改义必须升版本并写迁移说明。

### 1.11 技术选型

- PHP 8.5 CLI + FrankenPHP/frampp；类型声明严格，禁止 `eval`。
- SQLite 3（WAL）；不引入 MySQL/Redis/消息队列。
- 配置：tvlist 文本 + JSON 编码参数版本；状态：SQLite；控制：Unix socket + JSON。
- 进程：systemd 托管；root 运行；子进程独立进程组。
- 媒体：ffmpeg/ffprobe 7.x，能力清单启动时探测并落盘。
- 平台：x86_64 / aarch64，单机部署。

---

## 2. 插件模型

### 2.1 与 old/v2026 的关系

| old/v2026 | 新模型 | 说明 |
|---|---|---|
| `#type xxx` + `createPlugin()` + `eval` | `#type` 查显式注册表 | 删除 eval 与动态路径 |
| `_load_config()` 各插件自行解析 | 内核 `ConfigLoader` + 插件 `ConfigSchema` | 统一解析、校验、默认值 |
| `start()` 内拼 shell + `nohup` | 插件 `plan()` 产出 `TaskPlan` | 无 shell、可 dry-run |
| `stop()` TERM + 删 PID + `killall` | 运行时 `StopPolicy` 进程组停止 | 无 PID 权威、无误杀 |
| `restart()` stop+clean+start | 计划 diff / 单任务重启 | 重启不默认清理 |
| `status()` 读 `/proc/<pid>/exe` | 身份三元组 + 健康探针 | 防 PID 复用、支持“进程活但流断” |
| `utime()` mtime 心跳 | `file-fresh` / `output-progress` 探针 | 由运行时统一实现 |
| `clean()` | `CleanupPlan` + 定时清理 | 与重启解耦 |
| `showlog()` | `LogManager` | 统一命名/轮转/索引 |

### 2.2 插件注册表

唯一权威：`config/plugins.php`。

```php
<?php
return [
    'transcode'  => \Streaming\Plugin\Transcode\Plugin::class,
    'hls'        => \Streaming\Plugin\Transcode\Plugin::class,   // legacy 别名
    'timeshift'  => \Streaming\Plugin\Transcode\Plugin::class,   // legacy 别名
    'streampush' => \Streaming\Plugin\Transcode\Plugin::class,   // legacy 别名
];
```

- 运行时只接受注册表 key；`#type` 非法直接进入 `INVALID`。
- 开发期提供 `tvatask lint` 扫描插件目录与注册表一致性，仅用于校验。

### 2.3 插件接口

```php
namespace Streaming\Contract;

interface PluginInterface
{
    /** 插件 key，必须与注册表一致；纯静态、无环境依赖 */
    public static function key(): string;

    /** 能力声明，用于 UI、匹配与依赖检查 */
    public function manifest(): PluginManifest;

    /** 字段声明，用于解析、校验、生成表单 */
    public function schema(): ConfigSchema;

    /** 纯函数：配置 + 上下文 → 任务计划；不得建目录/起进程/探测网络 */
    public function plan(ChannelConfig $config, RuntimeContext $context): TaskPlan;

    /** 可选：清理语义，只描述不执行 */
    public function cleanupPlan(ChannelConfig $config, RuntimeContext $context): ?CleanupPlan;
}
```

### 2.4 能力声明

```php
final class PluginManifest
{
    public function __construct(
        public readonly string $key,
        public readonly string $displayName,
        public readonly string $version,
        public readonly string $description,
        /** @var list<string> service|batch|periodic */
        public readonly array $taskKinds,
        /** @var list<string> rtsp|rtmp|srt|http-ts|http-flv|hls|udp|file */
        public readonly array $inputs,
        /** @var list<string> hls|dash|flv|rtmp|srt|udp-ts|file */
        public readonly array $outputs,
        /** @var list<string> copy|h264|h265|av1|vp9 */
        public readonly array $videoCodecs,
        /** @var list<string> copy|aac|mp3|mp2|opus|ac3 */
        public readonly array $audioCodecs,
        /** @var list<string> hls|dash|mpegts|flv|mp4|matroska|image2 */
        public readonly array $containers,
        /** @var list<string> none|nvidia|qsv|vaapi|videotoolbox */
        public readonly array $hwaccel,
        /** @var list<string> abr|multi-output|dash|thumbnail|watermark|timeshift */
        public readonly array $features,
        /** @var list<array{name:string,binary?:string,minVersion?:string,optional?:bool}> */
        public readonly array $requires,
        /** @var array<string,mixed> 表单分组、图标、提示等 UI 元数据 */
        public readonly array $ui = [],
    ) {}
}
```

插件匹配：`CapabilityIndex::match(CapabilityQuery)` 按输入/输出/编码/任务类型/硬件/特性反查插件；新建频道时先选输入协议再过滤，避免把所有插件字段摊给用户。

### 2.5 任务计划

```php
final class TaskPlan
{
    public function __construct(
        public readonly string $kind,          // service|batch|periodic
        /** @var list<ProcessSpec> */
        public readonly array $processes,
        /** @var list<CleanupStep> */
        public readonly array $cleanup = [],
        /** @var list<PreflightCheck> 启动前检查；fatal 失败阻断启动 */
        public readonly array $preflight = [],
        /** @var array<string,mixed> 供 UI/审计展示；warnings/todos 必须可见 */
        public readonly array $meta = [],
    ) {}
}

final class ProcessSpec
{
    public function __construct(
        public readonly string $role,          // main|thumbnail|publisher…
        public readonly string $binary,        // 绝对路径或 PATH 名
        /** @var list<string> argv 数组，绝不经过 shell */
        public readonly array $argv,
        public readonly ?string $cwd = null,
        /** @var array<string,string> */
        public readonly array $env = [],
        /** @var list<array{kind:string,target?:string,link?:string,source?:string}> 建目录/软链/写权限探测 */
        public readonly array $prepare = [],
        /** @var list<HealthProbe> */
        public readonly array $health = [],
        public readonly RestartPolicy $restart = new RestartPolicy(),
        public readonly StopPolicy $stop = new StopPolicy(),
        public readonly ResourceLimits $resources = new ResourceLimits(),
        public readonly LogPolicy $log = new LogPolicy(),
        /** @var list<array{kind:string,target:string}> */
        public readonly array $outputs = [],
        public readonly ?string $singletonKey = null,
        /** @var list<string> 依赖的 role */
        public readonly array $dependsOn = [],
        /** @var array<string,string> 用于筛选/统计 */
        public readonly array $labels = [],
    ) {}
}
```

策略对象（简化版，取值可配置）：

```php
final class PreflightCheck
{
    public function __construct(
        /** @var string binary|dir-writable|output-target|template|capability|copy-filter|watermark|port */
        public readonly string $check,
        public readonly string $target,
        public readonly bool $fatal = true,
        public readonly string $message = '',
    ) {}
}

final class RestartPolicy
{
    public function __construct(
        public readonly string $mode = 'on-failure', // never|on-failure|always
        public readonly int $initialDelayMs = 1000,
        public readonly int $maxDelayMs = 60000,
        public readonly int $maxAttempts = 5,
        public readonly int $windowMs = 600000,
        public readonly int $circuitOpenMs = 900000,
    ) {}
}

final class StopPolicy
{
    public function __construct(
        public readonly int $signal = 15,
        public readonly int $graceMs = 5000,
        public readonly int $killSignal = 9,
        public readonly int $killGraceMs = 2000,
    ) {}
}

final class LogPolicy
{
    public function __construct(
        public readonly int $rotateBytes = 52428800,
        public readonly int $keepFiles = 8,
        public readonly bool $compress = true,
    ) {}
}

final class ResourceLimits
{
    public function __construct(
        public readonly ?int $cpuWeight = null,
        public readonly ?int $memoryBytes = null,
        public readonly ?int $maxProcesses = null,
        public readonly ?int $nice = null,
        public readonly int $priority = 50,
    ) {}
}

final class HealthProbe
{
    public function __construct(
        public readonly string $kind,     // process|file-fresh|output-progress|tcp|http|ffprobe
        public readonly int $intervalMs,
        public readonly int $timeoutMs,
        public readonly int $failureThreshold = 3,
        /** @var array<string,mixed> */
        public readonly array $args = [],
    ) {}
}
```

#### 2.5.1 计划预检（preflight）

`plan()` 只产出检查项，不执行破坏性操作；运行时在首次拉起前执行，`tvatask plan` 执行只读子集并在输出中标注。

必查项：

| 检查 | 判定 | 级别 |
|---|---|---|
| `binary` | ffmpeg/ffprobe 可执行且版本满足 | fatal |
| `dir-writable` | 输出/临时目录的父目录存在且可写；实际创建交给 `prepare` | fatal |
| `output-target` | 非 HLS 输出必须提供目标；HLS 目录非空 | fatal |
| `template` | 编码参数 `name@N` 存在且版本可读 | fatal |
| `capability` | 编码器/滤镜/复用器在当前能力清单中 | fatal |
| `copy-filter` | `video.codec=copy` 时不得缩放、改帧率或加滤镜 | fatal |
| `watermark` | 水印文件存在、格式可解码、overlay 可用 | fatal |
| `port` | 独立发布端口已分配且未被占用 | fatal |
| `input-source` | `kind=url` 且协议为 file：路径存在、可读、非目录 | fatal |
| `lavfi` | `kind=test`：ffmpeg 有 lavfi 解复用器与所选源滤镜（smptebars/testsrc2/testsrc/color/sine） | fatal |
| `font` | `test.timecode=true`：drawtext 滤镜可用且字体文件存在 | fatal（可关闭 timecode） |

规则：

- fatal 检查失败：任务不拉起，进入 `FAILED` 并写 `preflight.failed` 事件，错误含 `check/target/message`。
- 非 fatal 检查失败：写入 `meta.warnings`，任务可继续，但 UI 与 dry-run 必须显示。
- `meta.todos` 记录尚未实现的字段/能力（如未完成的 P2 特性），禁止静默忽略。
- `warnings`/`todos` 统一结构 `{code, field, message}`，页面按字段定位，CLI 在退出码非 0 时也能输出。
- 预检与 `prepare` 分工：预检只判断前置条件；`prepare` 才执行 `mkdir`/软链/锁文件创建。

### 2.6 内置插件：`transcode`

一个统一插件覆盖 v2026 的 hls/timeshift/streampush 能力，并在其基础上**充分暴露 ffmpeg 能力**。本子系统不限制固定编码器/容器清单。

- 输入：单源/多源/多输入，源池按顺序失败切换；每输入可独立设置协议、格式、传输参数、超时、重连、probesize/analyzeduration、`-ss/-t`、解码硬件加速。
- 视频：`copy` 或任意 ffmpeg 编码器（libx264/libx265/libsvtav1/libvpx-vp9/h264_nvenc/hevc_qsv/av1_vaapi…）；码控（bitrate/CRF/CQ）、preset、GOP、profile/level、分辨率、帧率、像素格式、色域/色调映射。
- 音频：`copy` 或任意 ffmpeg 音频编码器；码率、采样率、声道、布局、响度归一化。
- 输出：HLS、FLV、RTMP、SRT、UDP-TS、文件；支持任意 ffmpeg 可用的容器/复用器与复用器选项。
- 多输出：同一频道可同时输出 HLS + RTMP + UDP-TS + 文件，每路独立编码/滤镜/切片参数。
- ABR：`abr.ladder[]`，每档独立分辨率/码率/编码/滤镜，生成 master playlist。
- 硬件：`hwaccel.mode`（off/auto/force）、厂商、设备、降级链；解码与编码可分别配置。
- 缩略图：独立 BATCH 进程，按时间点生成。
- 容错：重连、probesize/analyzeduration、stall/freeze 探测、退避。

legacy 别名 `hls/timeshift/streampush` 映射到 `transcode` 的不同默认参数组合，保证旧 tvlist 可直接解析。

#### 2.6.1 系统工具路径与 GPU 检测（2026-12-08）

系统设置提供必需工具的路径与检测，避免把不存在的工具/显卡当作可用。

| 工具 | 配置键（环境变量） | 默认 | 用途 | 必需 |
|---|---|---|---|---|
| ffmpeg | `tools.ffmpeg`（`TVA_FFMPEG`） | `/usr/bin/ffmpeg` | 转码、测试信号、封装 | 是 |
| ffprobe | `tools.ffprobe`（`TVA_FFPROBE`） | `/usr/bin/ffprobe` | 探测、质量、TS 解析 | 是 |
| tcpdump | `tools.tcpdump`（`TVA_TCPDUMP`） | `/usr/bin/tcpdump` | 网卡抓 UDP | 否（捕获工具） |
| tshark | `tools.tshark`（`TVA_TSHARK`） | 空 | pcap 重组/解析 | 否（缺失降级） |
| ip | `tools.ip`（`TVA_IP`） | `/usr/bin/ip` | 网卡/路由查看 | 否（辅助工具） |

- 每个工具可配路径、可点「检测」：校验存在、可执行、版本；保存前校验，失败给字段级错误。
- 缺失不阻塞核心转码：ffmpeg/ffprobe 缺失为 fatal；tcpdump/tshark/ip 缺失只禁用对应功能并在工具页标「不可用」，不写解释性文案到业务页面。
- `tvatask doctor` 输出工具清单与状态；环境变量优先于配置文件。

**GPU 检测**：

- 探测顺序：`nvidia-smi`（NVIDIA）→ `rocm-smi`（AMD）→ `vainfo`（VAAPI 厂商）→ `lspci` 兜底；再用 ffmpeg `-hwaccels` / `-encoders` 交叉验证编码器。
- 输出来源厂商（NVIDIA/AMD/Intel/Apple/None）、设备、可用编码器与 `verified/detected/absent` 三态；结果缓存，支持「重新检测」。
- 编码参数编辑器的厂商下拉**只列检测到的厂商**（不存在的隐藏或置灰并说明）；编码器按厂商+能力过滤；`force` 不可用保存前报错。
- GPU 检测不依赖外部监控；`nvidia-smi`/`rocm-smi`/`vainfo` 缺失只标记 `absent`，不报错。

#### 2.6.2 极简模式（插件类型 `hls`）

- 第一步选 `hls`（legacy）时进入极简向导：**一路输入、一种编码参数、一个 HLS 输出**。
- 输出目标按「服务访问」路径自动生成（`/live/<id>` 或独立端口根目录）；切片时长/列表长度用默认（10s / 6），不要求用户填；**已有频道/用户显式设置的 segment 保持不变、优先生效，默认值仅用于未显式设置时**（2026-12-24 默认切片改为 10s：已实现（代码+单测）；真实运行/浏览器未验证）。
- 输入只保留 URL/协议与必要参数；多输入、多输出、ABR、协议高级参数隐藏。
- 极简模式生成的仍是标准 tvlist（`#type hls`，映射到 transcode）；切到“高级模式”可继续用完整向导编辑，不丢配置。
- 极简模式不是新插件，只是同一插件的字段裁剪；计划、预检、运行时行为与完整模式一致。

#### 2.6.3 简单服务模式与频道详情基本视图（重新设计，已发布（0.7.0），`a245f77`；T4-89~T4-91）

**1. 界面模式**：提供 **简单模式（默认）** 与 **高级模式**，只影响界面呈现，不改变后端、配置、校验与运行行为；可随时切换、不丢配置；切换偏好由浏览器记住（可设默认）。

- 简单模式：列表只显示基础列（频道名/ID、状态、质量徽标、输入摘要、最近更新、缓存大小、操作）；新建/编辑只暴露 5 项（2.6.4）；详情只显示「服务基本视图」（下表）与常用操作。列表行操作最多 3 个可见按钮（运行中/期望启用：停止、重启、详情；出现「重试」且覆盖重启时：停止、重试、详情，不显示重启；已停止：启动、详情；「详情」始终可见）；**编辑只在详情页**，**删除只在详情头部且简单/高级模式均显示**，列表行不放编辑/删除（2026-12-24 已实现（代码+单测）；真实运行/浏览器未验证；删除确认流程见 03 §5.4）。
- 高级模式：原完整列（类型/输出协议/码率/CPU/内存/重启次数/运行时长/最近事件/批量操作）、完整步骤式表单与原 11 个标签页全部可见（规划新增「进程」「运行输出」tab 后为 13 个，见 §3.7/§3.17）；详情「概览」= 服务基本视图 + 原概览内容。
- 简单模式不删除高级/诊断能力：原标签页收进「高级信息（运行输出 / 配置 / 输入源 / 转码 / 输出 / 运行实例 / 日志 / 预览 / 事件 / 健康 / 质量）」；**运行输出 T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`））**，简单模式经「高级信息」/异常状态链接进入「运行输出」与原日志/运行实例页。

**2. 频道详情基本数据（服务基本视图）**：按顺序给出 4 组，全部来自真实数据，缺失显示空/未知，不编造。

| 组 | 字段与口径 | 数据来源 |
|---|---|---|
| 切片情况 | 列表切片数、目标切片时长、实际平均时长、最新切片序号与时间、列表窗口时长（列表长度 × 实际时长）、播放列表最近更新时间 | HLS/DASH 输出目录的 playlist/manifest 与切片文件（mtime/序号，随采样缓存） |
| 缓存大小 | 当前输出占用（切片 + 列表 + `init.mp4` 合计字节）、配额（`storage.maxBytes`）与占比；内存盘输出另含挂载点、总容量、可用、本频道占用、保护状态（正常/预警 ≥80%/清理 ≥90%/暂停 ≥95%）；磁盘输出为目录占用 | 输出目录统计 + 存储热检查采样（≤5s 复用，不每请求遍历大目录） |
| 更新情况 | 最近一次更新时刻、距今毫秒、预计间隔（实际切片时长）、状态 `normal/slow/bad/stalled/unknown`（倍数口径与质量分级一致：≥1× 偏慢、≥2× 异常、≥3× 严重）；停止/暂停/断流合成明确状态 | 最近更新时刻（切片/列表 mtime 或观测）、实际切片时长、运行状态 |
| 更新历史记录 | 最近 N 条：时间、类型（切片更新/播放列表更新/异常/重启/清理/暂停与恢复/源切换）、最新切片序号、更新间隔或耗时、缓存大小、状态、备注；异常行可关联事件/退出原因 | 新增轻量历史表 `stream_update_history`（见下） |

**3. 更新历史采集与保留（已发布（0.7.0），`a245f77`；T4-90）**：
- 表 `stream_update_history`（新增，轻量）：`id, channel, at, kind(sample|segment|playlist|anomaly|restart|cleanup|pause|resume|source.switch), latest_seq, playlist_entries, actual_segment_duration, update_age_ms, cache_bytes, status(normal|slow|bad|stalled|unknown), note`。
- 采集：检测到切片/播放列表更新（序号或 mtime 变化）写一条并按同一次更新合并去重；停更/异常按 **10 秒**采样写一条（带状态）；重启、清理、暂停/恢复、切源各写一条带备注。
- 保留：每频道 **最近 24 小时且最多 500 条**（先到先删），随 `cleanup.segments`/`cleanup.cold` 周期清理；跨频道互不影响。
- 性能：写入走守护进程批量/小事务；详情读取按频道索引 `channel+at`；不阻塞主循环；历史接口分页。

**4. 接口（已发布（0.7.0），`a245f77`）**：
- `GET /api/v1/channels/{name}/service-summary`：返回 `{status, slices, cache, update}`（供详情基本视图与列表刷新一次取齐；`slices`、`cache`、`update` 字段见上表；无数据为 `null`/`unknown`）。
- `GET /api/v1/channels/{name}/update-history?limit=&since=&kind=`：分页/按类型筛选，返回 `{items, retainedSince}`。
- 原有 `/health`、`/quality`、`/events`、`/logs`、`/runs`、`/plan` 与诊断接口保持不变，简单模式折叠展示、高级模式完整展示。

#### 2.6.4 快速配置与高级配置（重新设计，已发布（0.7.0），`a245f77`；T4-85~T4-86）

- 新建频道默认走**快速配置**：仅 5 项——**频道名**、**描述**（置于频道名下方）、**频道 ID**（自动生成/手填/重新生成，创建后不可变）、**输入地址**（一个主源 URL，自动识别协议）、**编码配置**（默认单码率 CPU HLS 或已有编码参数）。其余字段由服务端补默认值生成完整配置，仍落标准 tvlist。
- **快速配置补全的默认值**：插件 `transcode`；1 个 HLS 主输出（编码参数=所选/默认；**输出存储按 T4-81 内存盘优先，B 批已实现（`2fef0f9`）：有推荐 tmpfs 时 memory，配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）、`storage.maxAge 10m`、`deleteThreshold 1`；无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<channelId>`、`deleteThreshold 3`；**C 批 T4-87 起默认输出目录跟随服务访问缺省根（`publish.root=auto` 时即上述内存优先/磁盘默认；`publish.root` 显式内存盘或其他目录时输出落在该根下 `<channelId>/`），以服务访问设置优先**；切片 10s、列表 6、`hls.initTime` 1s；**2026-12-24 默认切片改为 10s：已实现（代码+单测）；真实运行/浏览器未验证；已有频道/用户显式配置保持不变，默认值仅用于未显式设置时**）；`enabled=true`（**新建频道默认启用并自动启动**；2026-12-28 用户要求；实现中/未验证；高级配置可显式停用，显式停用则不自动启动）；**默认自动发布**（`publish.policy=auto`：保存成功后自动创建该频道的发布入口并应用映射；简单/快速创建不显示发布路径与策略，默认跟随服务访问缺省设置；高级模式可改为「仅处理，不发布」；2026-12-25 用户要求；实现中/未验证）；预览图/质量检查/定期重启/钩子/源池/多输入/访问策略均默认关/空。
- **新建频道默认启用并自动启动（2026-12-28 用户要求；实现中/未验证）**：简单/快速配置与高级配置新建默认 `#enabled true`；保存成功后自动将 `desired_state` 置为 `on` 并经 reconcile 拉起任务，无需用户再手动点「启动」或「重启」。**例外**：高级配置中用户显式选择「停用」（或原始 tvlist 显式 `#enabled false`）时仅创建、不自动启动；简单模式不提供启用/停用选项，创建即启用并自动启动。**已有频道不被默认值覆盖**：编辑/保存已有频道不改变其 `#enabled`/`desired_state`，管理员手工「停止」后的停用意图不能被后续编辑、保存或自动 reconcile 改回运行；自动启动仅在新建保存成功时触发一次，之后由用户启停操作控制。**失败与顺序**：保存成功后「自动发布」与「自动启动」作为两个独立步骤（建议先自动发布映射，再触发启动/reconcile），两者互不阻塞；任一失败**不回滚已保存配置**，创建成功页/接口分别显示发布状态与启动状态（启动中/运行中/启动失败及原因+「重试启动」），不静默失败；预检 fatal 仍按既有规则不创建。Legacy 兼容页新增模板同步默认启用并自动启动；频道生成工具草稿仍默认停用（非新建频道自动启动流程）。
- **默认流程（2026-12-28 用户确认；实现中/未验证）**：简单模式新建频道 = **自动启用并启动 + 自动发布 + 默认流访问放行**（全局流访问控制 allow 为空=全部允许、屏蔽优先）+ 默认静态根即时生效；创建后无需手动启动、发布或点「应用发布」。**取消发布（`publish.policy=none`/只处理不发布）与按频道访问限制属于高级模式/高级配置例外**，简单模式不显示这些高级项。
- **同一校验链路**：快速创建与高级配置共用 Schema 校验、plan dry-run、预检与原子保存（不绕过校验、不直写 tvlist）；预检 fatal 不创建并提示进入高级配置；成功返回频道摘要（`channel_id`、`description`、`digest`）。**2026-12-28**：创建响应同时带启动结果（`start: {state, reason}`）与发布结果。
- **高级配置**：原完整步骤式表单保留为高级配置；从快速配置「展开高级配置」带入已填 5 项。编辑时详情顶部快速修改只作用于基础字段（输入地址/编码配置/描述；频道名与 ID 不可改），**不重置高级配置**；改地址/编码配置触发滚动重启，改描述不触发。
- **描述字段**：新增 `#description`（可选，≤200 字，仅展示与备注），不参与计划与配置摘要判定（变更不触发重启）；随频道详情/列表返回；**新建/编辑表单与频道详情头部均显示在频道名正下方**（详情中不在元信息行重复），不进入其它正式页面文案（2026-12-24 用户要求调整位置：已实现（代码+单测）；真实运行/浏览器未验证）。
- **兼容**：原「插件类型 `hls` 的极简模式」仅作高级配置内的兼容入口；已有频道/旧 tvlist 不改动；新建默认入口改为快速配置。
- **API（已发布（0.7.0），`a245f77`）**：`POST /api/v1/channels` 支持快速载荷（`name` 必填；`channel_id?`、`inputs[0].url`、`profile?`、`description?`，其余省略取默认）；`PATCH /api/v1/channels/{name}/basic`（`inputUrl`/`profile`/`description` + `if_digest`，只更新基础字段、其余原样保留，返回新 `digest`）；`GET /api/v1/channels/{name}`、`/api/v1/channels` 返回 `description`。**2026-12-25（实现中/未验证）**：新建/编辑保存响应附 `publish: {policy, status, url, reason}` 发布结果，发布失败不回滚频道配置；重试发布复用服务访问 apply/发布接口。

### 2.7 ffmpeg 能力模型与多输出

#### 2.7.1 能力探测

启动或 `tvatask doctor` 时执行并缓存：

| 探测 | 用途 |
|---|---|
| `ffmpeg -version` | 版本、构建选项、可用硬件 |
| `ffmpeg -demuxers` / `-muxers` | 输入格式、输出容器校验与下拉 |
| `ffmpeg -decoders` / `-encoders` | 编解码器是否存在、软/硬编区分 |
| `ffmpeg -protocols` | 输入/输出 URL 协议（rtsp/rtmp/srt/udp/http/file…） |
| `ffmpeg -filters` | 滤镜可用性校验 |
| `ffmpeg -hwaccels` | 解码硬件加速能力 |

能力清单落 `var/state/ffmpeg-capabilities.json`，带 ffmpeg 版本与生成时间；版本变化时失效重探。

#### 2.7.2 输入模型

`inputs[]` 每个元素表示一个 ffmpeg 输入（对应一个 `-i`）：

| 字段 | 说明 |
|---|---|
| `kind` | `url`（默认，网络流/本地文件）/ `test`（ffmpeg lavfi 测试信号） |
| `url` | 输入地址；`kind=url` 必填。支持 `rtsp://`、`rtmp://`、`srt://`、`http(s)://`、`udp://`、绝对路径或 `file://` |
| `loop` | 本地文件循环；`true` 时加 `-stream_loop -1`（把文件当连续测试信号） |
| `test.pattern` | `smptebars`（默认，彩条）/ `testsrc2` / `testsrc` / `color` |
| `test.size` / `test.rate` | 默认 `1280x720` / `25` |
| `test.duration` | 秒；`0`（默认）表示无限，适合直播/长测 |
| `test.audio` | `sine`（默认，1kHz）/ `anullsrc` / `none`；`test.frequency` 默认 `1000` |
| `test.timecode` | `true`（默认）叠加 `drawtext` 时间码（`%{pts\hms}`） |
| `test.fontFile` | 时间码字体路径；未配置时探测 DejaVu Sans，缺失则预检 fatal |
| `test.color` | `test.pattern=color` 时的颜色，默认 `black` |
| `protocol` | auto/rtsp/rtmp/srt/http-ts/http-flv/hls/udp/file |
| `format` | 可选，ffmpeg `-f` 解复用器；未填由 ffmpeg 自动探测 |
| 高级参数 | 逐键写成 `#inputs.N.<键>`；当前实现接受 `rtspTransport`、`format`、`bufferSize`、`timeout`、`loop`、`role`、`priority`；`options[]` 容器写法已废弃，未知键返回 422 并列出可用键 |
| `probesize` / `analyzeduration` | 探测参数 |
| `readrate` / `streamLoop` | `-re` / `-stream_loop` |
| `startOffset` / `duration` | `-ss` / `-t`（输入侧） |
| `hwaccel` | 解码加速：none/cuda/qsv/vaapi/videotoolbox + device |
| `failoverUrls[]` | 该输入的主备地址（源池） |

测试信号由 ffmpeg lavfi 生成，等价 argv：

```text
-re -f lavfi -i "smptebars=size=1280x720:rate=25,drawtext=text='%{pts\\:hms}':x=20:y=20:fontsize=32:fontcolor=white:box=1:boxcolor=black@0.6"
-f lavfi -i "sine=frequency=1000:sample_rate=48000"      # test.audio=sine 时
```

- `kind=test` 不需要网络与真实源，适合冷启动、联调、验收演练；`-re` 保证按实时速度出流。
- 本地文件既可用裸路径也可用 `file://`；作为测试信号时建议 `loop=true`，避免文件播完任务退出。
- 预览、缩略图等下游任务照常读取转码产物，不感知输入是否为测试信号。

**协议识别与选择（2026-12-07 调整）**

- 直接填 URL 时按 scheme 自动识别协议（`rtsp/rtmp/srt/http/https/udp/rtp/file/lavfi` 等）；以 ffmpeg 能力清单 `-protocols` 为准，未知协议在 plan 阶段报错并给候选。
- 也可用下拉框选协议；切换时**只改写 URL 的 scheme 部分**，保留主机、端口、路径与查询参数（如 `http://10.0.0.1/live` 选 RTSP → `rtsp://10.0.0.1/live`），并同步该协议的默认参数。
- 协议相关参数放「高级模式」，按协议给默认与校验（下行为参数语义示意；写进 tvlist 时使用上文列出的当前支持键，未支持键返回 422）：
  | 协议 | 常用参数 |
  |---|---|
  | 通用 | `readMode`（`-re` 实时）、`probesize`/`analyzeduration`、`-ss/-t`、`reconnect`、`timeout`、`hwaccel` |
  | RTSP | `rtsp_transport`（tcp/udp）、`stimeout`、`buffer_size` |
  | UDP/RTP | `buffer_size`、`fifo_size`、`overrun_nonfatal`、`pkt_size` |
  | HTTP(S)/HLS | `reconnect`、`reconnect_streamed`、`timeout`、`user_agent`、`headers` |
  | 文件 | `-re`、`stream_loop`、`-ss/-t` |

**多输入与关系**

- `inputs[].role`：`video` / `audio` / `data`（默认 `video`）；输出 `map` 用 `0:v:0`、`1:a:0` 等引用，支持“视频取输入 0、音频取输入 1”。
- 主备切换：`failover.mode=failover`，按 `priority DESC, ordinal ASC`（见 3.13）。
- **无主备的顺序重试**：`failover.mode=sequential`，每次启动或断线重连按 `ordinal` 顺序逐个尝试输入，直到某一路出数据；不做回切抑制与防抖，只保证“按顺序试到可用为止”。`off` 表示只用第一路。
- 输入角色、顺序与重试策略都属于计划的一部分，写入 dry-run 与快照。

#### 2.7.3 输出模型

`outputs[]` 每个元素表示一个 ffmpeg 输出（对应一组输出参数）：

| 字段 | 说明 |
|---|---|
| `id` / `enabled` | 输出标识与开关 |
| `name` | 显示名；自动生成 `main`、`second`…，可改（如 `hls`/`dash`）；只用于显示与标签，不进 URL（URL 用 `channel_id`） |
| `kind` | hls/dash/flv/rtmp/srt/udp-ts/file/image2 |
| `master` / `rendition` | HLS ABR：`master=true` 的输出生成 master playlist；子档输出用 `rendition=<ladder名>` 挂到主输出 |
| `target` | 按 kind 决定：HLS/DASH 目录（默认取服务访问路径）、推流 URL、文件路径、image2 目录/模板 |
| `storage` | **已发布（0.7.0），`2fef0f9`（T4-81，见 2.7.12）**：HLS/DASH 输出存储选择 `mode=memory|disk`（内存盘推荐/默认）、`mount`、`root`；旧配置缺省 `disk` 兼容 |
| `container` | ffmpeg `-f` 复用器；可填任意可用值（hls/dash/flv/mpegts/mp4/matroska/image2…） |
| `profile` | 引用命名编码参数；为空则使用频道默认参数 |
| `rendition` | ABR 档位选择：`all` 或某个 `abr.ladder[].name`；非 ABR 输出留空 |
| `groupId` | 多输出进程分组键（同组进同一 ffmpeg 进程） |
| `map[]` | 流选择（`0:v:0`、`0:a:0`、`1:a:0`、`0:s?`、`-0:d`…） |
| `video` | 编码器、码控、preset、profile/level、分辨率、帧率、像素格式、GOP、私有参数 |
| `audio` | 编码器、码率、采样率、声道、布局、私有参数 |
| `filters` | 视频/音频滤镜链；可选 `filterComplex` |
| `muxerOptions[]` | 复用器选项（`movflags=+faststart`、`hls_time=2`…） |
| `hls` | 切片时长、列表长度、flags、segment 类型/命名、开始序号、master 名 |
| `extraArgs[]` | 受控的 ffmpeg 原生参数透传（白名单 + 校验） |

- **目标与协议的关系**：HLS/DASH 是目录型输出，默认取「服务访问」里配置的服务路径（如 `/live/<id>`、独立端口根目录），也可自定义其他目录，但 UI 明确提示“可能无法通过服务访问入口访问”。
- **任意输出形式**：容器/复用器以 ffmpeg 能力清单为准；能力清单里有的（image2、segment、matroska 等）都可配，未知值 plan 报错。
- **图片序列输出**：`kind=image2` 输出图片帧/图片序列，配合图片编码参数，用于预览图、缩略图；与视频转码单元解耦（见 2.7.10）。

#### 2.7.4 多输出执行模式

`execution.mode` 控制如何把 `outputs[]` 映射为进程：

| 模式 | 行为 | 适用 |
|---|---|---|
| `encode-unit`（默认） | 按编码参数分组，一个转码单元一个 ffmpeg 进程，多输出/tee 分发 | 避免重复转码，CPU/GPU 最省 |
| `per-output` | 每个输出/档位一个 ffmpeg 进程，强制不合并 | 故障隔离、独立重启、参数差异大 |
| `single-process` | 兼容输出合入一个 ffmpeg 进程，按转码单元复用编码结果 | 降低进程数，输出兼容 |
| `auto` | 插件按输入、编码参数与兼容性自动分组 | 默认推荐 |

约束：

- 同组输出必须共享输入与全局参数；不兼容时插件必须拆组或在 `plan()` 中报错。
- 每个进程写入独立的 `ProcessSpec`（`role`、argv、产物、健康、重启策略），因此运行时无需感知“多输出”概念。
- ABR 可有两种实现：每档一个转码单元（默认）或单进程 `var_stream_map`；两者都生成同一个 master playlist。
- 多输出必须可 dry-run：`tvatask plan <channel>` 输出每个转码单元、进程的 argv 与产物。

**ABR 与 outputs 的关系**：

- `abr.ladder[]` 只定义档位（分辨率/码率/编码/滤镜），本身不产生进程。
- `outputs[]` 中 `kind=hls` 的输出通过 `rendition=all|<name>` 选择要物化的档位；插件将其展开为对应的输出/进程。
- 若配置了 `abr.ladder[]` 但没有显式 `outputs[]`，默认生成一个 HLS 输出目录，物化全部档位并生成 master playlist。
- **主输出与子输出（2026-12-07 补充）**：多输出 ABR 时用 `master=true` 标记主输出（生成 `master.m3u8`），子档输出用 `rendition=<name>` 挂到该主输出，形成“主输出 + N 个子输出”的关系；UI 在主输出上配置子档位，不要求用户手工维护一堆独立输出。
- 两种实现等价：每档一个转码单元（默认）或单进程 `var_stream_map`；无论哪种，产物与 master 结构一致，dry-run 必须显示主/子关系与合并结果。
- **实现说明（2026-12-09，`53ed74b`）**：当前落地走单进程 `-var_stream_map` 形式，配置键为 `abr.enabled` + `abr.renditions.M.profile`，生成 `master.m3u8` 与 `rendition_%v.m3u8`；上面 `outputs[].master/rendition` 的写法**尚未实现**，设计上仍作为等价表达保留。发布 URL 侧对 ABR 频道仍生成 `playlist.m3u8`，待改为 `master.m3u8`。

#### 2.7.5 流映射、滤镜与透传

- `map` 支持输入/流类型/流索引选择与排除，支持多音轨、多字幕、数据流透传。
- 每输出可配置独立滤镜链；复杂场景允许 `filterComplex`，但需校验括号/标签/输入引用，并提示不可与简单 `-vf/-af` 混用的限制。
- `extraArgs` 只允许白名单前缀（如 `-movflags`、`-hls_*`、`-preset`、`-tune`、`-x264-params`），禁止 shell 元字符与重定向。
- 所有自由字符串（format/container/encoder/filter）在 `plan()` 时与能力清单比对，未知值报错并给出候选。

#### 2.7.6 示例：一个频道多路输出

```text
#type transcode
#inputs.0.url rtsp://cam/live
#inputs.0.protocol rtsp
#inputs.0.rtspTransport tcp
#inputs.1.url /data/audio/backup.aac
#inputs.1.format aac

#outputs.0.id hls_abr
#outputs.0.kind hls
#outputs.0.container hls
#outputs.0.target /data/streaming/live/ch1/hls
#outputs.0.map.0 0:v:0
#outputs.0.map.1 1:a:0

#outputs.1.id rtmp_push
#outputs.1.kind rtmp
#outputs.1.container flv
#outputs.1.target rtmp://127.0.0.1/live/ch1
#outputs.1.map.0 0:v:0
#outputs.1.map.1 1:a:0
#outputs.1.video.encoder libx264
#outputs.1.audio.encoder aac

#outputs.2.id udp_multicast
#outputs.2.kind udp-ts
#outputs.2.container mpegts
#outputs.2.target udp://239.1.1.1:9000?pkt_size=1316
#outputs.2.map.0 0:v:0
#outputs.2.map.1 1:a:0
#outputs.2.video.encoder copy
#outputs.2.audio.encoder copy

#outputs.3.id archive
#outputs.3.kind file
#outputs.3.container matroska
#outputs.3.target /data/streaming/live/ch1/archive.mkv
#outputs.3.map.0 0
#outputs.3.video.encoder copy
#outputs.3.audio.encoder copy

#execution.mode per-output
```

> 该示例刻意使用 `per-output` 展示多进程；改为 `encode-unit` 后，相同编码参数的输出会自动合并为一个编码单元。
>
> 输入协议参数一律写成 `#inputs.N.<键>`（如 `rtspTransport`、`format`、`bufferSize`、`timeout`、`loop`、`role`、`priority`）。**`options.*` 容器写法已废弃，未知键会被拒绝**（返回 422 并列出可用键），不要再使用 `#inputs.N.options.xxx`。

### 2.7.7 编码参数与合并

#### 编码参数（Profile）

编码参数是“一路编码配置”的命名集合，可被多个输出引用：

| 字段 | 说明 |
|---|---|
| `id` / `name` | 唯一标识与显示名 |
| `video.encoder` | **下拉选择**，选项来自能力清单；`copy` 表示不编码 |
| `video.rateControl` | `bitrate` / `cbr` / `vbr` / `crf` / `cq`；含 `bitrate`、`maxBitrate`、`bufSize`、`crf`/`cq` |
| `video.resolution` / `fps` / `pixFmt` | 分辨率、帧率、像素格式 |
| `video.preset` | 软编 `ultrafast/superfast/veryfast/faster/fast/medium/slow/slower/veryslow`；硬编 `p1–p7` 或厂商档位，选项随编码器变化 |
| `video.profile` / `level` | H.264 `baseline/main/high/high10/high422/high444`；HEVC `main/main10`；level `3.0–6.0` |
| `video.gop` / `keyintMin` / `scThreshold` | GOP 帧数或秒；默认跟随切片时长（`segment × fps`） |
| `video.tune` / `x264Params` / `x265Params` | 高级编码参数，白名单校验 |
| `audio.encoder` | **下拉选择**，选项来自能力清单 |
| `audio.bitrate` / `samplerate` / `channels` / `layout` / `loudness` | 音频编码参数 |
| `filters` | 视频/音频滤镜链 |
| `hwaccel` | `auto/off/force`、厂商、设备、降级链；厂商显示名见下表 |
| `watermark` | 水印项列表：图片/文字、位置、周期、透明度、缩放、种子（见 2.7.8） |
| `description` / `tags` | 用途说明与分类 |

**GPU 厂商与编码器（友好显示名）**：

| 显示名 | 存储值 `hwaccel.vendor` | 典型编码器 |
|---|---|---|
| NVIDIA (NVENC) | `nvidia` | `h264_nvenc` / `hevc_nvenc` / `av1_nvenc` |
| AMD (AMF) | `amf` | `h264_amf` / `hevc_amf` / `av1_amf` |
| AMD (VAAPI) | `vaapi` | `h264_vaapi` / `hevc_vaapi` |
| Intel (QSV) | `qsv` | `h264_qsv` / `hevc_qsv` / `av1_qsv` |
| Intel (VAAPI) | `vaapi` | `h264_vaapi` / `hevc_vaapi` |
| Apple (VideoToolbox) | `videotoolbox` | `h264_videotoolbox` / `hevc_videotoolbox` |
| CPU（软件编码） | `none` | `libx264` / `libx265` / `libsvtav1` / `libvpx-vp9` |

- 厂商先选，再按厂商过滤视频编码器；显示“NVIDIA (NVENC)”这类友好名，存储仍用短值，便于能力清单与降级链匹配。
- 编码器下拉按能力三态标注：`verified` 可选；`detected` 标注“检测到未验证”；`absent` 置灰并说明原因。
- `force` 但不可用 → 保存/plan 明确报错；`auto` 按降级链落到可用编码器，并在计划中标注实际编码器。

- 全局参数按版本存 `config/encoding-params/<name>/v<N>.json`（文本为权威，版本不可变），频道可用 `profiles[]` 覆盖。
- 输出通过 `outputs[].profile` 引用；未填写时使用频道默认参数。
- **编码设置覆盖必须生成新的编码参数**；输出级只允许覆盖容器、目标、`hls`、`muxerOptions` 等封装参数。

#### 转码单元（EncodeUnit）

合并判定键：

```
mergeKey = 输入映射(map) + 参数摘要(video/audio/filters/hwaccel/watermark 实际参数)
```

- `mergeKey` 相同 → 同一个转码单元，只编码一次。
- 不同容器/目标/切片参数**不影响**合并；通过 ffmpeg 多输出或 `tee` 复用同一编码流。
- 输入映射不同、滤镜不同、编码参数不同、实际硬件编码器不同 → 必须拆成不同转码单元。
- 规划结果写入任务计划：

```
encodeUnits = [
  { profile: "h264-720@3", outputs: ["hls-high","rtmp","udp"], processes: 1 },
  { profile: "h264-360@4", outputs: ["hls-low"], processes: 1 },
  { profile: "copy@1",     outputs: ["archive"], processes: 1 }
]
summary: outputs=5, encodeUnits=3, merged=2
```

#### 示例

```text
#profiles.0.id h264-720
#profiles.0.video.encoder libx264
#profiles.0.video.resolution 1280x720
#profiles.0.video.bitrate 2500
#profiles.0.audio.encoder aac
#profiles.0.audio.bitrate 96

#outputs.0.id hls-high
#outputs.0.kind hls
#outputs.0.profile h264-720
#outputs.1.id rtmp
#outputs.1.kind rtmp
#outputs.1.profile h264-720
#outputs.2.id udp
#outputs.2.kind udp-ts
#outputs.2.profile h264-720
#outputs.3.id hls-low
#outputs.3.kind hls
#outputs.3.profile h264-360

#execution.mode encode-unit
```

结果：`hls-high`、`rtmp`、`udp` 合并为 1 个转码单元（1 次编码，3 路封装）；`hls-low` 独立 1 个单元。

#### GPU 参数

- 参数声明 `hwaccel.mode=auto/force` 与厂商；`plan()` 用能力清单校验。
- `force` 且不可用 → 明确报错；`auto` → 按降级链选择，实际编码器变化会改变 `mergeKey`，自动拆单元。
- UI 必须显示“该参数在当前机器是否可用”。

### 2.7.8 水印

水印属于编码参数的一部分，在编码前叠加到视频画面。**配置位置只有编码参数**（全局 `encoding-params` profile 或频道 `profiles[]`）；tvlist 的 `outputs.N.watermark.*` 与 `overlay.watermark` 不生效，校验返回 **422 + 字段级错误 + 迁移提示**（如 `outputs.0.watermark: 请迁移到编码参数 watermark.items`），禁止静默忽略。

| 字段 | 说明 |
|---|---|
| `items[]` | 水印项列表，支持多条；图片与文字可同时叠加，按顺序应用 |
| `items[].type` | `image` / `text` |
| **图片项** `files[]` | 一个或多个图片；格式以 ffmpeg 支持为准 |
| **图片项** `mode` | `static / rotate / random-position / rotate+random` |
| **图片项** `position` / `anchor` | 九宫格锚点或自定义 `x,y`；相对锚点 |
| **图片项** `interval` / `margin` | 轮换/换位周期；随机位置边距 |
| **图片项** `opacity` / `scale` / `seed` | 透明度、缩放、随机种子 |
| **文字项** `text` | 文字内容（≤200 字），支持 `%{pts}` 等时间变量（白名单） |
| **文字项** `fontFile` / `fontSize` / `fontColor` | 字体文件、字号、颜色 |
| **文字项** `box` / `boxColor` / `opacity` | 背景框与透明度 |
| **文字项** `position` / `lineSpacing` | 位置、行距 |
| **文字项** `enable` | 可选时间窗（如 `between(t,0,10)`） |

规则：

- 文字水印用 `drawtext`：字体文件必须存在、`drawtext` 滤镜可用、文字长度受限；缺失则 plan 报错，不静默跳过。
- 多条水印按 `items[]` 顺序叠加（先图后字或相反由顺序决定）；同一位置允许重叠，由用户负责可读性。
- `rotate`：按 `interval` 在 `files[]` 中轮换；文件按顺序循环。
- `random-position`：每个周期在边距内改变位置；由 `seed` 生成确定性位置序列，便于复现。
- `rotate+random`：同时轮换文件与位置。
- 多文件轮换通过多个水印输入 + `enable` 时间窗实现；位置变化通过 `overlay` 的 `x/y` 表达式按 `floor(t/interval)` 取值。
- 水印在**转码单元内只叠加一次**；多路输出复用同一编码结果，不重复叠加。
- 水印参数是 `mergeKey` 的一部分：水印不同 → 必须拆成不同转码单元。
- 禁止在输出层单独叠加不同水印（会造成重复编码或结果不一致）；应新建编码参数。
- 水印文件缺失/滤镜不可用 → `plan()` 报错；`tvatask plan` 输出完整 overlay argv。
- 预览页可选展示水印位置与当前素材，便于校验。

示例：

```text
#profiles.0.watermark.items.0.type image
#profiles.0.watermark.items.0.mode rotate+random
#profiles.0.watermark.items.0.files.0 /data/watermarks/logo-main.png
#profiles.0.watermark.items.0.files.1 /data/watermarks/logo-alt.png
#profiles.0.watermark.items.0.interval 10s
#profiles.0.watermark.items.0.margin 32
#profiles.0.watermark.items.0.opacity 0.8
#profiles.0.watermark.items.0.scale 0.12
#profiles.0.watermark.items.0.seed 20261204

#profiles.0.watermark.items.1.type text
#profiles.0.watermark.items.1.text Live %{pts\:hms}
#profiles.0.watermark.items.1.fontFile /usr/share/fonts/truetype/dejavu/DejaVuSans.ttf
#profiles.0.watermark.items.1.fontSize 28
#profiles.0.watermark.items.1.fontColor white
#profiles.0.watermark.items.1.position bottom-right
#profiles.0.watermark.items.1.box 1
#profiles.0.watermark.items.1.boxColor black@0.5
```

### 2.7.9 编码参数版本化

- 存储：`config/encoding-params/<name>/v<N>.json`，版本文件不可变；每次编辑生成 `v(N+1)`。
- 引用：`profile: <name>@<N>` 必须显式钉版本。只写 `<name>` 时加载/保存阶段钉到当前最新版并写回，同时记事件，避免“最新版一变、所有频道漂移”。
- 编辑：只新增版本，存量频道不动；切换版本只改该频道引用，只触发该频道滚动重启。
- 批量切换：支持 `全部频道`，语义为“所有引用该参数的频道/输出”；守护进程逐个更新引用并触发各自滚动重启，返回每频道结果；部分失败不回滚已成功项，失败项可重试；操作记审计。
- 删除：版本被引用则拒绝；模板名任一版本仍被引用则拒绝删除整个名字。
- 兼容：名或版本不存在直接校验阻断，不降级为默认值；频道内联字段显式出现时覆盖同名字段，UI 标记“继承/覆盖”。
- UI：编码参数详情列出引用频道与各自版本，落后版本高亮；批量切换必须显式勾选频道并二次确认。

### 2.7.10 预览图输出

> **1.0.5（2027-01-01 用户确认；实现完成（代码+单测）；QA 复测通过（1461 passed / 11 failed 已知环境/时序项；1.0.5 断言 56/56 PASS）；最终包 595,012 字节，sha256 f3c39444…；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`；备份 `releases/1.0.5/backup-20270101-080621`））**：预览图配置在高级配置「预览图」分组中可见/可保存；手动清理、停止/停用/删除清理与共享目录保护见 §6.2.5；保留独立 `preview.retention`，与 HLS 共用清理周期与过期判断。原 QA 2 个 FAIL（tmpfs off/0、follow 共享）与 root 绕过 WARN 已闭合；根绕过回归见 §6.2.5 / `tests/run.php:4537-4618`。

> **2026-12-31 用户要求（预览修复；已实现（代码+单测）；QA 复测通过（1405 passed / 11 failed 环境/时序项；预览断言 24 条 PASS）；已发布（commit `cf462d8c`、tag `v1.0.4`）并已部署测试系统（1.0.4，验收 PASS）；登录后真实浏览器播放待验收）**：预览成为基本功能，简单模式频道详情提供「预览」卡片，高级「预览」tab 使用真实播放器；预览图/预览流经管理面只读代理读取，目录解析与安全边界见 §6.2.4（03 §5.4.4、04 §3.19）。

预览图是独立输出，不参与转码单元合并，用于看板、巡检和第三方预览。

| 字段 | 默认 | 说明 |
|---|---|---|
| `preview.enabled` | `false` | 仅对需要的流开启 |
| `preview.interval` | `60s` | 生成间隔 |
| `preview.retention` | `6h` | 保存时长；**0.6.2 已发布：按 mtime 真正清理过期图片**（`off`/0 关闭；非图片/子目录/软链不动；雪碧图每扩展名保留最新一份） |
| `preview.size` | `320x180` | 输出尺寸 |
| `preview.format` | `jpg` | jpg/png/webp，需编码器支持 |
| `preview.path` | 空（自动） | 可选绝对路径，不得为文件系统根（`/`、盘符根、UNC 根）、不含 `..`；留空按现有规则解析：内存盘输出 `<paths.media>/preview/<channel_id>`，否则 HLS 输出目录 `preview/`（旧 `<media>/<name>/preview` 只读回落）；作为管理员信任的本地路径（不强制限制在 media 根内）；显式内存盘目录时 `preview.retention ≤ 30m` 或 `off`/0 均合法，仅 >30m 越限 422 `preview.retention.too_long_for_tmpfs`；1.0.5 高级配置分组可编辑（见 §6.2.5） |

执行规则：

- 预览图由独立的 `role=preview` 周期任务生成，不改变主转码的 argv 与 `mergeKey`。
- 优先读取本频道 HLS 切片或本地文件；没有文件输出时才允许回源，且必须限频、限并发。
- 生成失败只记事件与告警，不重启主转码；连续失败达到阈值再降级。
- 修改预览参数只重启 preview 角色，不重启编码单元。
- 清理由 `CleanupManager` 执行；tmpfs 输出必须启用 hot cleanup，避免占满内存盘。
- **与输出模型统一（2026-12-07 调整）**：图片序列在编码参数里定义（图片编码参数：尺寸/格式/质量/间隔），在输出中作为 `kind=image2` 输出添加；`preview.*` 保留为便捷开关，等价于自动创建该图片输出，二者映射到同一产物与清理规则。
- 输出步骤可见“图片序列/预览图”类型；目标默认 `<服务路径>/preview`，也可指向 tmpfs（见 2.9）。

- **1.0.5 配置入口与清理（实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））**：高级配置「预览图」分组可编辑；保留独立 `preview.retention`，与 HLS 共用清理周期/过期判断；手动清理、停止/停用/删除清理及共享目录保护见 §6.2.5。

### 2.7.11 流健康与质量指标

**质量状态是独立维度**：与进程状态（RUNNING/DEGRADED/FAILED）并列，不互相替代；频道列表直接展示质量徽标与关键数值。质量评估必须支持多种输出类型，而不是只有一种 stall。

#### 评估方法（按输出类型，默认启用）

| 输出类型 | 主指标 `metric` | 计算 | 阈值（默认，可配） |
|---|---|---|---|
| HLS | `segment-lag` | `lag = now - max(mtime(playlist), mtime(最新切片))`；`factor = lag / segmentDuration` | good `factor < 1.0`；warn `≥1.0`；bad `≥2.0`；critical `≥3.0` |
| DASH | `manifest-lag` | 同上，切片时长取 `segmentDuration` | 同 HLS |
| 文件/录制 | `growth-lag` | `now - 最近一次文件增长时间` | warn ≥10s；bad ≥30s |
| 推流（RTMP/SRT/UDP/FLV） | `progress-lag` | `now - 最近一次 out_time_ms/bytes 增长`，结合 TCP 状态 | warn ≥5s；bad ≥15s |
| 预览图 | `artifact-lag` | `now - 最新预览图 mtime` | 宽松（如 3×interval） |
| 进程层 | `process` | 进程存活 + 身份三元组（pid/start_ticks/boot_id） | 不存活 → failed |

HLS 是迁移最常用的场景：**`lagFactor = 最后切片更新时间差 / 切片时长`**。用户经验规则「更新时间超过切片时长 1 倍及以上，可能说明信号质量有问题」固化为：`≥1.0×` 至少 warn，`≥2.0×` bad，`≥3.0×` critical。
恢复采用**逐级滞回**，不允许跳级：critical→bad 需 `factor < 2.25×`、bad→warn 需 `< 1.5×`、warn→ok 需 `< 0.8×`，每级都需连续 2 次采样满足才回落，避免边界抖动（2026-12-09 边界复验：2.24×2→bad、2.26 保持、1.49×2→warn、1.51 保持、0.79×2→ok、0.81 保持、critical+0.9×2→bad 不跳 ok）。

#### 辅助指标（同一评估器可组合，不单列状态）

- HLS：playlist 中切片数量、`MEDIA-SEQUENCE` 是否递增、是否出现 `#EXT-X-ENDLIST`（异常结束）。
- 推流：TCP 连接是否保持；`-progress` 的 `out_time_ms`、`total_size` 是否增长。
- 文件：文件是否持续增长；FIFO 场景按可读判定。

#### 状态与聚合

- 每个输出一个 `quality_state`：`good / warn / bad / critical / unknown`；频道质量取最差输出（`critical > bad > warn > unknown > good`）。
- `unknown`：无产物、尚未采样、或处于冷启动宽限；不参与告警、不当作故障。
- 冷启动宽限：新实例启动后等待 `max(2×segmentDuration, 5s)` 再判定，避免旧产物误判。
- 采样：每 1s 计算；每 10s 落 `stream_health_samples`（新增 `metric/value/threshold/factor` 列）；原始保留 72h，1 分钟聚合保留 7d。
- **长期历史**：新增 `health_aggregates`（1 分钟 / 1 小时桶），字段含 `min/max/avg/ factor、good/warn/bad/critical 计数、sample_count`；保留策略：1 分钟桶 7d、1 小时桶 90d（可配）。图表窗口支持 24h / 7d / 30d / 90d，默认 24h。
- 图表可发现“什么时候出问题”：在 warn/bad/critical 状态切换、重启、切源处打点；点选标记跳到对应事件与故障日志快照；长时间断档显示为空白并标注 `no data`。
- 计划 `labels` 必须带 `segmentDuration`（HLS/DASH），评估器据此算 `factor`；缺失时退化为绝对阈值 `health.stallTimeout`。
- 升级动作：`warn` 只展示/记录；`bad` 触发告警；`critical` 才进入自愈（重启/切源），避免抖动。连续 N 次 bad 才升级（默认 3），恢复需连续 M 次 good（默认 2）。
- 图表至少包含：指标值、`factor`、质量状态、输出码率、重启次数；与 host 指标分开存储。

**深度质量检查（按频道开启）**：

| 检查 | 数据来源 | 说明 |
|---|---|---|
| 视频/音频流存在 | ffprobe 输出/切片 | 缺失直接告警 |
| 时间戳单调与间隔 | ffprobe packets | 检测回退、跳变、长时间无包 |
| 连续性/丢包 | MPEG-TS CC 计数、ffmpeg 错误摘要 | 累积趋势用于判断是否重启 |
| 解码错误 | ffmpeg stderr 摘要或抽样解码 | 只对指定流开启 |
| 切片完整性 | 切片时长/序号 | 短切片、缺口、ENDLIST 异常 |
| **日志丢包/损坏（新增，按频道可选）** | 当前/最近转码输出日志（建议开启 T4-77「保存完整输出」） | 在检查窗口内统计丢包/损坏/连续性/DTS/解码错误等日志模式（如 continuity error、packet corrupt、non-monotonous DTS、decode error 等）；属额外日志处理；日志不完整时标注“检测可能不完整”；阈值可配（默认窗口内 ≥1 为 warn、持续/≥3 为 bad） |
| **切片大小变化（新增，按频道可选）** | 最近 N 个切片的文件大小（按输出，优先本地产物） | 与滚动基线（默认前 30 片中位数）及上一次检查比较：相对变化 ≥20% warn、≥40% bad（可配），或持续下降/异常波动 → 视为码率/丢包漂移信号；短切片/空切片单列；需要额外 stat/读取，低优先级执行 |

- 默认关闭；开启后作为 `kind=periodic` 的低优先级任务，配置 `quality.interval`、`quality.sampleDuration`、CPU/IO 限制；新检查项（日志丢包、切片大小变化）可按频道单独开关，默认随质量监控启用或由配置决定；额外开销需在界面说明。
- 优先分析本地产物，默认不二次拉源，避免与主转码争抢带宽；日志检查使用当前实例日志/完整输出（依赖 T4-77 记录设置），未开启完整输出时只按现有级别判断并提示不完整。
- 结果写入 `quality_samples`（含新检查项、漂移指标与阈值），并可触发告警；**质量触发重启是可选项**：`quality.action` 默认仅告警（`alert`），显式设为 `restart` 时才按策略触发滚动重启（见 3.15），不得静默修改配置。

#### 2.7.12 输出存储配置与内存盘优先（重新设计，已发布（0.7.0），`2fef0f9`；T4-80~T4-84）

0.6.2 已实现频道级 `storage.type=disk|tmpfs` 与 `storage.root/maxBytes/maxAge`（T4-46）；本设计把**内存盘**提升为 HLS/DASH 输出的**推荐默认**，补齐系统 tmpfs 探测、服务子目录初始化与更严格的清理。**B 批已发布（0.7.0，`2fef0f9`；WSL 1024 / root 1028，Chief 实跑）**；0.6.3 包内仍是 0.6.2 行为；以下保留设计口径并标注实现细节与限制。

**实现（0.7.0 已发布）补充**：输出级 `storage.mode/mount/root`、tmpfs 探测与 `serviceRoot` 目录（保存时 `storage.tmpfs.prepared`，启动复检/重建，挂载丢失 FAILED `storage.tmpfs.unavailable`，停止清空/重启保留/删除移除）、配额 ≤80% 与 422 错误码、`preview.path`（默认 `<paths.media>/preview/<channelId>`，tmpfs 预览 retention ≤30m 或 off，越限 422 `preview.retention.too_long_for_tmpfs`）、内存 `deleteThreshold` 1、`storage.memorySweepSeconds=15`、`storage.memoryHotInterval=1`、`hls.flags`（默认 `temp_file`+`independent_segments`，可选 `program_date_time`，逗号/空格分隔字符串，拒绝项 422 `hls.flag.unsupported`）、新增 `tasks.preview_dir` 列与 `POST /api/v1/system/tmpfs/cleanup`。**快速创建默认**：有推荐 tmpfs 时写 memory、配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）、`storage.maxAge 10m`、`deleteThreshold 1`；无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<id>`、`deleteThreshold 3`；**C 批 T4-87 起：默认输出目录跟随服务访问缺省根**（`publish.root=auto` 时即上述默认，显式根时输出落在该根 `<channelId>/`；高级配置/编辑可覆盖并显示归属与类型）。**限制**：`storage.tmpfs.serviceRoot/preferMount/memorySweepSeconds/memoryHotInterval` 本轮仅 config/env 可改（运行设置页可编辑未实现）；旧频道级 `storage.type=tmpfs` 兼容映射 memory 并沿用 0.6.2 目录与校验，不强制探测/80%；WSL 额外列出 `/run/shm`、`/mnt/wsl`、`/mnt/wslg` 等其他可写 tmpfs。

**1. 配置模型（输出级，兼容 0.6.2）**

`outputs[]` 新增 `storage` 对象（仅 `kind=hls|dash` 文件型输出有效）：

| 字段 | 默认 | 说明 |
|---|---|---|
| `outputs[].storage.mode` | 新配置在检测到可用 tmpfs 时 **`memory`（推荐）**，否则 `disk` 并提示；**旧配置未写 = `disk`**（保持 0.6.2 行为，不静默迁移） | `memory`（内存盘，推荐）或 `disk` |
| `outputs[].storage.mount` | 自动（探测选择，见下） | 仅 `memory`：指定检测到的 tmpfs 挂载点（如 `/dev/shm`、容器内其他 tmpfs） |
| `outputs[].storage.root` | `memory`：`<mount>/<serviceRoot>/<channelId>`；`disk`：`<paths.media>/hls/<channelId>` | 可写自定义目录；规范化、禁止 `..`/符号链接逃逸 |
| `storage.tmpfs.serviceRoot`（全局） | `streaming2026/live-transcoder` | 各 tmpfs 挂载点下的服务专属根目录 |
| `storage.tmpfs.preferMount`（全局） | 空（自动） | 可选首选挂载点；空则按探测顺序 |

- 兼容：频道级 `storage.type=tmpfs` 等价于本频道所有 HLS/DASH 输出 `storage.mode=memory`，`disk` 等价 `disk`；`storage.maxBytes/maxAge` 仍为频道级预算/保留；输出级 `storage.*` 覆盖频道默认。新配置只写输出级字段。
- 内存输出必须 `storage.maxBytes>0`；`storage.maxBytes ≤ 该挂载可用空间 × 80%`（留余量），否则保存 422 `storage.tmpfs.insufficient`；无可用 tmpfs → 422 `storage.tmpfs.unavailable`（提示改用磁盘，**不静默降级**）；指定挂载点不存在/非 tmpfs/不可写 → 422 `storage.tmpfs.invalid`。

**2. 系统 tmpfs 探测（T4-80）**

- 读 `/proc/mounts` 找 `fstype=tmpfs`，再用 `statfs` 魔数 `0x01021994` 复核；过滤只读/不可写、根挂载 `/` 与系统保留挂载；记录挂载点、总容量、可用空间、可写、`serviceRoot` 是否已初始化、频道目录数与占用。
- 自动选择顺序：显式 `storage.tmpfs.preferMount` / `outputs[].storage.mount` 优先；否则 `/dev/shm` 若可用且容量满足，其次按可用空间降序的其它 tmpfs（适配 Docker 中 `/dev/shm` 容量小、`/tmp` 等为 tmpfs 的情况）。
- 只读/探测结果只作推荐与校验；实际写入以所选挂载点为准，不写满内存盘（沿用 80/90/95 保护）。

**3. 初始化与生命周期（T4-80）**

- 配置保存（创建/编辑含 `memory` 输出）：解析挂载点 → 创建 `<mount>/<serviceRoot>/<channelId>/`（权限 0750、属主为运行用户），幂等；事件 `storage.tmpfs.prepared`。
- 启动/preflight 复检：挂载仍为 tmpfs、可写、目录存在；缺失（容器重启后 tmpfs 清空）**自动重建**并记事件；挂载点丢失/只读/容量不足 → 该输出启动失败，明确原因 `storage.tmpfs.unavailable`（FAILED，**不静默写磁盘**）。
- 路径安全：只允许在 `serviceRoot` 下创建/删除；realpath 必须在挂载点内且不是挂载点本身；拒绝符号链接穿越；删除只删 `<serviceRoot>/<channelId>`，不碰系统目录与其它数据。
- 生命周期：频道删除时删 `<serviceRoot>/<channelId>/`；`memory` 输出所在频道**普通停止/禁用时清空其内存输出目录**（内存盘不长期留产物）；重启保留目录；未引用残留目录由 sweep 与系统页「清理未引用目录」处理。
- 接口/CLI：`GET /api/v1/system/tmpfs`、`POST /api/v1/system/tmpfs/prepare`（初始化/重建 serviceRoot，body `mount` 可选；幂等；仅系统页管理员）、`POST /api/v1/system/tmpfs/cleanup`（清理未引用服务目录；系统页按钮用）、`tvatask doctor` 输出 `storage.tmpfs.*`。
- **容器注意**：Docker 默认 `/dev/shm` 可能只有 64MB，探测会因容量不满足而跳过该挂载点并选择其它 tmpfs 或给出 `--shm-size` 提示；部署指引写入文档，不是硬错误。

**4. 内存输出的更严格清理（T4-82）**

- 新增全局键：`storage.memorySweepSeconds`（默认 **15 秒**，范围 5–60；含 `memory` 输出的频道不可关闭）、`storage.memoryHotInterval`（默认 **1 秒**，范围 1–5）。
- 含 `memory` 输出的频道：`cleanup.segments` 按 `storage.memorySweepSeconds`（默认 15s）调度（纯磁盘频道仍 300s），频道启动前先跑一次；`storage.hot` 按 `storage.memoryHotInterval`（默认 1s）做 80/90/95 保护（纯磁盘仍 5s）；`outputs[].deleteThreshold` 内存输出默认 **1**（纯磁盘默认 3，范围 1–100；0 仍拒绝），窗口 ≈ `list+1`；兜底保留窗口下限内存输出 **15 秒**（`max(15, (list_size+delete_threshold) × segment_duration)`；纯磁盘仍 60 秒）。
- 预览图/雪碧图：`memory` 输出的 `preview.path` 默认改到磁盘 `<paths.media>/preview/<channelId>`（不随输出落内存盘）；若显式指向 tmpfs，`preview.retention` 须 ≤30 分钟或 `off`/0（off/0 合法；仅 >30 分钟 422 `preview.retention.too_long_for_tmpfs`）并随 15s sweep 清理。雪碧图同规则（每扩展名保留最新一份不删）。
- 停止/删除与挂载异常按上节处理；写满/暂停/恢复沿用 0.6.2 80/90/95 与 `PAUSED` 机制（因热检查 1s 而更快响应）。

**5. ffmpeg HLS 输出方式补齐（T4-83）**

已用本机 ffmpeg 8.0.1 `-h muxer=hls` 核对；采用与现有设计不冲突的选项：

| 选项 | 取舍 | 说明 |
|---|---|---|
| `-hls_flags temp_file` | **采用（默认开启）** | 切片/playlist 先写临时文件再 rename，避免半成品；对内存输出更安全；遗留临时文件按兜底窗口清理 |
| `-hls_flags independent_segments` | **采用（默认开启）** | 加 `EXT-X-INDEPENDENT-SEGMENTS`；切片独立可解码，TS/fMP4 均可用 |
| `-hls_flags program_date_time` | **可选**（`hls.flags[]` 允许，默认关） | 加 `EXT-X-PROGRAM-DATE-TIME`，便于播放器墙钟定位；不改变切片边界 |
| `-hls_flags single_file` | 拒绝 | VOD 单文件模式，与直播切片/发布/清理模型冲突 |
| `-hls_flags split_by_time` | 拒绝 | 允许非关键帧处切，破坏关键帧对齐与 `EXT-X-TARGETDURATION` 准确口径（与 3.12 冲突） |
| `-hls_segment_size` | 拒绝 | 按大小切片，破坏统一时长/列表长度与固定窗口模型 |
| `-hls_flags round_durations` | 拒绝 | 取整时长与「按实际上报 TARGETDURATION」冲突 |
| `-hls_flags iframes_only` | 拒绝 | 仅 I 帧播放列表，不属于本产品直播形态 |
| `-hls_flags periodic_rekey` / `-hls_enc*` | 保留 | 属「加密流」；2026-12-31 用户方向：AES-128 支持轮换、源站 key URI 由 relayer 保护（T4-37；方案方向已明确，待技术验证，未实现；见 04 §3.20） |
| `-hls_flags second_level_segment_*` | 不采用 | 文件名固定 `%06d.ts`，无 `strftime` 二级目录需求 |
| `-hls_fmp4_init_resend` | 不采用 | `init.mp4` 常驻输出目录且永不删，无重发需求 |

- `hls.flags`（实现为逗号/空格分隔字符串；非重复键列表）对拒绝项校验 422 `hls.flag.unsupported` 并给出可用清单；`hls.initTime` 生效时去 `append_list` 的规则保持不变（不受 `temp_file` 影响）；LL-HLS 仍未实现。

**6. 配置界面与默认/回退（03 §5.3 / §5.8.1、04 §3.5）**

- 新建/编辑向导：HLS/DASH 输出新增「输出存储」二选一：**内存盘（推荐）**（检测到可用 tmpfs 时默认选中）/ 磁盘；显示自动所选挂载点与可用容量、配额输入、预计占用（≈ `(listSize+deleteThreshold) × 平均切片大小`）；未检测到 tmpfs 时默认磁盘并提示；选择内存盘但容量不足/无挂载点时阻止保存并给原因与「改用磁盘」动作。**快速配置默认（已实现，`2fef0f9`）**：有推荐 tmpfs 时默认 memory、配额 `min(1GiB, 可用×50%)`（下限 `min(16MiB, 可用×80%)`）、`storage.maxAge 10m`、`deleteThreshold 1`；无 tmpfs 或 `storageMode:"disk"` 时磁盘 `<media>/hls/<id>`、`deleteThreshold 3`。快速创建载荷新增可选 `storageMode`（`disk` 强制磁盘；错误时可回退磁盘重试）。**C 批 T4-87 起**：默认输出目录取服务访问缺省根（`publish.root=auto` 时即上述默认；显式根时落在该根 `<id>/`），快速配置不询问路径；高级配置/编辑显示「跟随服务访问（默认）」或自定义路径，并显示是否服务访问子目录、前缀/根与类型（内存盘/磁盘/自定义），见 2.9。
- 服务访问页：设置缺省路径、存储根（`auto`/内存盘目录/磁盘目录）、额外前缀与专用端口映射（已验证（真实站点，W105，2026-12-20，`bd4481e`）；含 W104 修复；见 §2.9，T4-87/T4-98）；`outputs[].publish.storage.*` 仅兼容读取；内存盘探测/初始化在系统页 5.8.1 与 T4-80。

### 2.8 扩展新流/协议的步骤

1. 在 `config/plugins.php` 注册新 key。
2. 新建 `src/Plugin/<Name>/Plugin.php`，实现 4 个方法。
3. 在 `schema()` 中声明字段；在 `plan()` 中组合 `SourceAdapter` / `SinkAdapter` / `TranscodeProfile`。
4. 跑 `tvatask lint` → `tvatask plan <channel>`（dry-run）→ `tvatask start <channel>`。
5. 不需要改运行时、不需要写 PID/日志/信号代码。

### 2.9 服务访问与发布（2026-12-08 重构）

**管理面与媒体路径分离**

- 所有管理页面与 API 统一挂 `/admin`：`/admin/signin`、`/admin/channels`、`/admin/legacy`、`/admin/api/v1/...`；根路径不再进入管理台。
- 根路径与 `/live` 留给媒体发布；保留名 `admin`、`api`、`assets`、`legacy`、`live` 禁止作为频道 ID 或流名，ID 生成器与发布校验双重拒绝。

**服务访问默认路径与存储根映射（重新设计，已验证（真实站点，W105，2026-12-20，`bd4481e`）；提交 `b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`；T4-87~T4-88、T4-98）**

服务访问由「**前缀 → 存储根**」的映射表组成；URL 统一为 `<前缀>/<channel_id>/<playlist>`，不再要求先选发布模式。

| 配置 | 默认 | 说明 |
|---|---|---|
| `publish.defaultPath`（缺省路径） | `/` | 缺省前缀：`/` 时频道 `abc` → `/abc/playlist.m3u8`（根目录 URL）；设为 `/live` → `/live/abc/playlist.m3u8`。以 `/` 开头，段仅 `[a-z0-9_-]`（可多段），不含 `..`，首段不得为保留名（`admin/api/assets/legacy`）；空视为 `/`；规范化去尾斜杠 |
| `publish.root` / `publish.storage`（缺省路径的存储根） | `auto`（跟随各频道/输出存储默认根：**内存盘优先** `<挂载点>/<serviceRoot>/`，否则磁盘 `<paths.media>/hls`；T4-80/81 已实现（B 批 `2fef0f9`）） | `auto`：按频道目录生成站点映射，同前缀下各频道可来自不同根；或显式设为内存文件系统目录（如 `/dev/shm/streaming2026/live-transcoder`）、磁盘目录或自定义绝对目录作为该前缀下所有频道的根。须绝对路径、可写、无 `..`/symlink 逃逸；内存盘目录须经 T4-80 探测校验并按内存输出规则保护/清理（1s 热检查、15s 兜底清理、配额与 `PAUSED`） |
| `publish.aliases[]`（额外前缀） | `[]` | 为缺省根或另一个根（`auto`/内存盘目录/磁盘目录）增加前缀，如 `{prefix:"/live", root:auto}` → `/abc/playlist.m3u8` 与 `/live/abc/playlist.m3u8` 同时可访问（按频道输出目录所属 root 生成映射）；前缀规则同缺省路径；重复/重叠/保留名冲突/不安全路径保存 422 |
| 固定服务端口（缺省，服务访问不配置） | **18100（HTTP）/ 18443（HTTPS）** | 两个端口均作为管理端口，提供同一套站点（管理界面、API、静态资源、流发布路径）；**取消独立流端口配置（原 `publish.port` 废弃）**；端口变更属部署配置，不在服务访问页管理 |

- **URL 规则**：HLS 单码率 `<前缀>/<id>/playlist.m3u8`；HLS ABR `<前缀>/<id>/master.m3u8`；DASH `<前缀>/<id>/manifest.mpd`；一律使用 `channel_id`（不得用频道名）。每个前缀生成同样形态的 URL。示例（id=`abc`）：缺省 `/` → `/abc/playlist.m3u8`；再加 `/live` 前缀 → `/live/abc/playlist.m3u8`。
- **频道输出目录与高级覆盖（2026-12-18 补充）**：**新频道（快速配置/默认高级配置）的 HLS/DASH 输出目录默认跟随服务访问的缺省路径存储根**，即 `<缺省根>/<channel_id>/`；`publish.root=auto` 时按 B 批存储默认根（内存盘优先 `<mount>/<serviceRoot>/`，否则磁盘 `<paths.media>/hls`）；**`publish.root` 显式为内存文件系统目录或其他目录时，默认输出也跟随该根**（类型由根决定：tmpfs=内存盘，其他目录=磁盘/自定义目录；快速配置不询问路径，在高级配置/详情显示“跟随服务访问”和解析后的目录类型）。默认输出不是写死的 `media/hls`；服务访问缺省根调整时，跟随默认的频道随之解析（受影响列表列出），自定义目录保持不变。
- **高级配置/编辑的目录归属与类型提示**：频道高级配置可选择「跟随服务访问（默认）」或指定其他输出目录（`outputs[].target`/`outputs[].storage.root`）。服务端对每个输出解析并返回：`followsServiceAccess`（是否跟随默认）、是否落在某个服务访问根下、匹配的前缀/根（缺省路径或额外前缀）、根类型（`memory` 内存盘 / `disk` 磁盘 / `custom` 其他自定义目录）、是否暴露及访问 URL。UI 在路径下方显示状态标签：**「服务访问子目录 · 缺省路径 /（内存盘）」/「服务访问子目录 · 额外前缀 /live（磁盘）」**，或**「自定义目录（用户管理）：不在服务访问根下，不通过服务访问提供」**；修改路径时实时校验（非法/保留/符号链接逃逸 422）。不在任何映射根下的自定义目录由用户自行管理（不生成 URL、不暴露；不随服务访问默认根调整而移动）。落在映射根下的自定义目录按对应前缀暴露；若服务访问根调整导致其落入/离开映射范围，保存前受影响列表会列出。
- **修改影响**：修改缺省路径、存储根或额外前缀会改变受影响频道的 URL 与映射；保存前二次确认并列出受影响频道/输出与新旧 URL；应用走 validate → apply → 探针，失败回滚。仍处于未发布状态的入口返回 404（策略为「仅处理，不发布」或尚未发布，属未发布预期、不计异常；自动发布成功的入口应用后应可访问，URL 实际可访问还要求频道已启动并产出切片）。
- **兼容（0.6.2 及更早）**：旧 `publish.mode`：`root-compat` ≡ 缺省路径 `/`；`dedicated-port` ≡ 同一映射 + 独立流端口；`none` ≡ 不设映射；旧 `live-path` 的 `/live/<id>.m3u8` 与 `/live/<id>/` 保留兼容别名，新配置统一 `<前缀>/<id>/playlist.m3u8`（`/live/<id>/playlist.m3u8` 按新规则）；旧 `outputs[].publish.storage.*` 仅兼容读取；旧配置升级不改写，默认按 `/` 映射读；旧 `publish.mode=dedicated-port` 只保留旧 entry，**不自动转成新 `publish.port`**。
- **API（已验证（真实站点，W105，2026-12-20，`bd4481e`））**：`GET /api/v1/publish/settings`（返回 `defaultPath`、`root`、`storage`、`aliases[]`、`port`，可带 `?channelId=abc` 返回各前缀示例 URL）、`PUT /api/v1/publish/settings`（校验/规范化；`preview:true` 预演；带 `if_digest`；返回受影响频道与新旧 URL）、`POST /api/v1/publish/apply`（应用并发布映射）、`POST /api/v1/publish/path-check`（follow/custom 目录实时校验与归属解析）；发布/应用/探针接口覆盖多前缀。频道详情/输出接口（`GET /api/v1/channels/{name}`）返回每个输出的目录归属解析：`service_access: {followsDefault, inServiceRoot, prefix, root, rootType: memory|disk|custom, exposed, url?, effectiveMaxBytes, derivedMaxBytes}`，供高级配置/详情显示“是否服务访问子目录及类型”；**2026-12-25 追加（实现中/未验证）**：频道详情/列表返回 `publish: {policy, status, url?, reason?, entryId?}`（`policy=auto|none`、`status=published|unpublished|error|publishing`）；新建/编辑保存响应带发布结果，重试发布复用服务访问已有 apply/发布接口。`PUT publish/settings` 受影响列表带 `changeKind: follow|custom` 区分“跟随默认（随根变化）”与“自定义目录（仅重新判定是否落在映射根下）”。
- **实现补充（已验证（真实站点，W105，2026-12-20，`bd4481e`）；提交 `b373412`/`6726dbf`/`d6814de`/`a67586a`/`bd4481e`）**：输出 `pathMode=follow|custom`（follow 时由服务端按 publish 设置推导目录，快速创建写 follow 不写死 path/storage；旧频道无 pathMode 不迁移）；快速配置/默认高级配置的输出默认跟随服务访问缺省根；follow 输出解析为内存盘且未显式配置 `storage.maxBytes` 时按 `min(1GiB, 挂载可用×50%)`（下限 `min(16MiB, 可用×80%)`）**运行时派生默认配额**（不写回 tvlist；显式配额优先；显式 0 或非法仍 422；custom 内存输出仍要求显式配额）；`service_access` 增加 `effectiveMaxBytes/derivedMaxBytes`；`storageMode:"disk"` 回退为 custom 目录；旧频道 `/live` 兼容不变。发布状态通过 `mapping_state` 区分已保存未应用/已应用未发布/已发布；未发布 404 不计 error；新映射入口访问策略默认 `intranet`，同频道/同目录的旧 entry 沿用其 access/allow/deny（本轮不新增访问策略编辑 UI）；旧 per-entry 发布不更新 `mapping_state`；`service_access` 只覆盖 HLS/DASH 输出。**W105（2026-12-20，干净 worktree `bd4481e` + 独立真实 FrankenPHP 站点 18791/18792）已通过真实站点验收（含 R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6 复测与页面走查），T4-88/T4-98 可标已验证（真实站点，W105）；T4-79 浏览器点击走查 W109 已通过（`b47f17d`）。**

**频道级发布策略与自动发布（2026-12-25 用户要求；实现中/未验证）**

- **频道级字段**：`publish.policy`（`auto` 默认 / `none` 仅处理，不发布）。`auto`：频道保存后自动创建/更新该频道的发布入口并应用站点映射；`none`：不自动创建/应用发布映射（此前由自动发布创建的入口在切换为 `none` 时移除/停用并应用；显式在服务访问页手动发布仍可）。缺省值（字段缺失）按 `auto` 解析。
- **单一管理面**：发布入口仍统一存放在服务访问（`config/publish.json` 的 entries）并由「服务访问」页管理，不另建频道级映射存储；自动发布只是由频道新增/编辑/删除触发的自动创建、更新、移除与 apply。自动创建的入口在服务访问页可见，标「自动发布」来源（手动创建的标「手动」），可查看、重新发布或手动删除（手动删除后，若策略仍为 `auto`，下次保存涉及发布路径/输出时会按策略重建）。
- **默认发布路径**：取服务访问缺省设置（`publish.defaultPath`、`publish.root`，默认 `/` + `auto`）；新建频道输出目录默认 `pathMode=follow`，URL 为 `<前缀>/<channel_id>/playlist.m3u8`（ABR `master.m3u8`、DASH `manifest.mpd`）。简单/快速创建不显示发布路径、输出目录、发布策略等高级项。
- **新建频道（两种模式）**：先按原流程保存频道配置（原子写盘；新建默认启用并按 §2.6.4 自动启动，高级配置显式停用除外），保存成功后若策略为 `auto` 且输出为可发布的 HLS/DASH 且位于服务访问根内，自动创建/更新发布入口；**默认组（默认前缀/根/访问策略）只更新视图链接（不 reload）**，例外组走 validate→apply→探针（见「默认发布静态根映射」）。**发布与启动均为独立步骤**：建议先自动发布映射、再触发启动/reconcile，任一失败不回滚配置、不阻塞另一项；**发布失败**时频道保留、发布状态标未发布/发布失败并给原因与「重试发布」，不得静默失败或自动改成 `none`；**启动失败**时保留已保存的启用配置并显示启动失败原因与「重试启动」（见 §2.6.4）。成功页/接口返回发布结果（`policy/status/url/reason`）与启动结果（`state/reason`）。简单模式不显示发布路径/策略，默认 `auto`+`follow`；高级模式可改输出路径（`follow`/`custom`）与策略（默认 `auto`，可显式选「仅处理，不发布」）。
- **「仅处理，不发布」（`policy=none`）**：不创建/不应用发布映射；页面（详情头部、基本视图、创建成功页）明确显示「未发布（仅处理，不发布）」，并给后续路径：在高级配置把策略改为「自动发布」并保存，或到服务访问页手动发布。未发布 404 属预期、不计运行异常。
- **编辑已有频道**：策略为 `auto` 且本次改动涉及发布输入（输出目录 `follow`/`custom`、输出启用状态、HLS/DASH 输出增删/类型、映射缺省路径/存储根变更）时，自动重新创建/更新入口：默认组只更新视图（不 reload），涉及例外/全局设置时 apply/reload；仅改描述/日志等不影响发布则不动作。策略为 `none` 时不自动动映射（切换为 `none` 时移除此前自动创建的入口并应用）。存量频道升级不批量补发布；缺省按 `auto` 解析，首次保存涉及发布路径/输出或切换为 `auto` 时按 `auto` 处理。
- **删除频道**：移除该频道发布入口；**默认组立即移除视图链接（不 reload，旧地址即时不可访问）**，例外组移除入口并重新应用；删除确认对话框列明「将移除该频道的发布入口/访问地址」。清理/应用失败时配置仍归档，服务访问页显示残留入口/视图并给原因与重试；磁盘/自定义输出目录仍不自动删除（2026-12-25 变更，相对 2026-12-24 行为）。
- **状态语义**：`published` 已发布（默认组视图链接已更新/例外入口已应用，探针通过；URL 可访问还要求频道已启动并产出切片）；`unpublished` 未发布（策略 `none` 或尚未发布，404 属预期，不计运行异常）；`error` 发布失败（给原因与重试，不冒充已发布）；`publishing` 发布中（短暂状态）。详情/列表/服务访问页均按真实状态展示；**默认组入口发布/取消/删除即时生效，不进入待应用；例外/全局设置变更仍显示保存→应用状态**（见「默认发布静态根映射」）。
- **接口**：频道详情/列表返回 `publish: {policy, status, url?, reason?, entryId?}`；新建/编辑保存响应带发布结果；**2026-12-28**：新建响应同时带 `start: {state, reason}` 启动结果（见 §2.6.4）；「重试发布」复用服务访问已有 apply/发布接口（不新增独立映射存储）。

**访问协议与访问控制（2026-12-28 用户要求；实现中/未验证）**

- **固定双管理端口**：缺省固定 **18100（HTTP）** 与 **18443（HTTPS）**，两端口均作为管理端口，提供同一套站点：管理界面、API、静态资源、流发布路径（18443 的 `/admin`、`/admin/api`、`/assets` 不再 404，受管理访问控制与登录鉴权）。**取消独立流端口配置**（原 `publish.port` 废弃；旧专用流端口片段升级时移除）；端口变更属部署配置，不在服务访问页管理。服务器仅管理员自行维护证书：默认随安装提供一份本地自签证书保证 18443 可用，管理员可在主机/站点配置替换为正式证书并重启站点。
- **协议选择 `publish.protocol`**（仅作用于流访问路径；管理界面/API/静态资源在两个端口都可用，不受流协议限制）：
  - `both`（默认）：HTTP（18100）与 HTTPS（18443）上的流路径都可访问。
  - `http`：仅 HTTP 流可访问；HTTPS 端口上的流路径返回 **403**（不跳转；管理界面/API/静态资源仍可用）。
  - `https`：仅 HTTPS 流可访问；HTTP 端口上的流路径返回 **403**（不跳转；管理界面/API/静态资源仍可用）。
  - 旧值移除/兼容：原 `allow/redirect/https_only` 不再作为有效配置；读取旧配置时映射 `allow→both`、`https_only→https`、`redirect→https`（旧 HTTP→HTTPS 308 跳转语义取消），PUT/UI 只接受 `http|https|both`；错误码 `publish.protocol.invalid`。内容展示按协议给出 HTTP/HTTPS URL（`both` 两者都展示）。
- **访问控制（两类全局 IP 列表）**：服务访问设置新增 `publish.access.stream`（流访问控制）与 `publish.access.admin`（管理访问控制），结构均为 `{allow:[], deny:[]}`，元素为单个 IP 或 CIDR（IPv4/IPv6 规范化校验）：
  - **流访问控制**：作用于流发布路径（默认静态根与例外入口；18100/18443 两个端口的流路径）；**不作用于**管理界面/API/静态资源。
  - **管理访问控制**：作用于管理界面、管理 API、静态资源（`/admin*`、`/admin/api*`、`/assets*` 等，18100/18443 两个端口）；**不作用于**流路径。
  - **默认语义（按用户口径，标注待确认）**：允许列表为空 = 全部允许，只受屏蔽列表限制；允许列表非空 = 仅允许列表内来源；**屏蔽列表优先**（同时命中 allow 与 deny 时拒绝）。两类列表相互独立：管理被拒不影响流策略判断，流被拒不影响管理访问。页面显示当前生效条目、来源判断与命中策略。
  - **首期粒度**：流访问控制默认**全局一套**，不新增每频道编辑入口；历史入口的 `intranet/custom` 等非 public 访问策略作为兼容例外保留（走受管片段/既有策略），升级时**不得因全局允许列表为空而放宽为公开访问**；是否把例外统一并入全局列表待用户确认。管理访问控制同样全局一套；升级前已生效的管理访问策略保留为例外/迁移项，不因默认 allow 空=全部允许而意外放宽（新装按默认规则）。
- **健康/本机与自测**：`/health` 探活接口及**本机回环来源（127.0.0.1/::1）**的管理/自测请求不受两类访问列表拦截（始终允许，供本机健康检查、自测与救援）；管理 API 其它接口仍要求登录/Token。外部 spug 等探活需按管理/流访问列表放行（或使用不受限的 `/health`）；访问控制使用直连来源 IP，不信任未配置的 `X-Forwarded-For`（如未来经上游反代需显式可信代理配置，当前不实现）。
- **规则应用/回滚/审计**：协议、访问列表、缺省路径/根/别名、默认静态根等全局设置保存后走 validate→reload/规则生效→自测（HTTP/HTTPS 两个端口）→失败回滚旧片段/旧规则；`caddy-access` 不可用时用受管片段生成等价 `remote_ip` allow/deny，仍不可用则拒绝应用并明确报错，不假装生效。默认发布频道增删/发布/取消只更新静态视图，不改配置、不 reload（见「默认发布静态根映射」）。审计记录策略域、列表变更摘要、操作者与时间。
- **证书边界**：服务访问**不管理证书**——移除 `publish.tls`、证书模式（内部/公网自动/已有）、域名/邮箱/证书私钥路径/HSTS/`tls-check` 等配置与界面；管理员自行管理证书（替换默认自签证书或站点 TLS 配置），页面/API/日志/诊断不回显私钥，不提供证书申请/校验操作。证书问题由部署运维处理。
- **接口/错误码**：`GET/PUT /api/v1/publish/settings` 返回/接受 `protocol` 与 `access.stream`/`access.admin`（`allow/deny`）；入口返回 `serving`（view/exception）与访问策略来源（global/exception）；`POST /api/v1/publish/apply` 应用全局设置/规则/例外；默认频道视图更新不调用 apply。校验错误：`publish.protocol.invalid`、`publish.access.invalid`/`publish.access.cidr_invalid`；应用失败 `publish.access.apply_failed`（回滚旧片段/规则）；**不再有 tls/acme/cert 相关接口、字段与错误码**。
- **兼容/部署**：旧 `publish.tls`、`publish.tls-check`、`publish.port`、旧协议值、证书三模式及其 UI/错误码统一移除/忽略；18100/18443 固定站点与静态根由安装/升级一次性生成；8080/8081 站点不受影响。证书替换、端口修改、firewalld/云安全组由运维负责。

**默认发布静态根映射（2026-12-28 用户要求；实现中/未验证）**

- **目标与背景**：当前每个默认频道发布入口都会生成一条 `handle_path /<channel_id>/*` 映射及访问策略块；每新增/删除/修改一个频道都要重写站点片段并 reload FrankenPHP，影响全站。改为：**默认路径/默认发布根的频道由 Caddy 固定静态映射一个稳定「发布视图根」**，URL `<defaultPrefix>/<channel_id>/<file>` 按路径自动命中，增删频道、启停、发布/取消发布只更新视图（符号链接）和状态，**不重写站点片段、不 reload**。仅全局设置与例外入口仍走受管片段。
- **视图根（推荐机制）**：`publish.viewRoot`（可选，默认 `<prefix>/var/state/publish-view`）为运行用户维护的目录；每个符合默认条件的频道在目录内存在一个指向实际输出目录的符号链接：`<viewRoot>/<channel_id> -> <实际默认输出目录>`（follow 内存输出如 `/dev/shm/streaming2026/live-transcoder/<channel_id>`，磁盘默认根同理）。Caddy 站点固定用 `handle_path <defaultPrefix>/* { root * <viewRoot>; file_server }`（关闭目录浏览）提供文件。**不直接把 root 指向 `/dev/shm/...` 物理根**：物理根会暴露所有存在目录的频道（含 `publish.policy=none`、手动抑制、未发布频道）；视图根是发布白名单，只有生效发布且符合默认条件的频道才有链接；目录清空/停止时链接可保持，文件缺失自然 404，启动重新生成后自动可访问。
- **视图管理频道条件（默认根组）**：发布入口使用默认 `publish.defaultPath`、默认发布根/`pathMode=follow`（不含自定义输出目录）、无额外别名/旧 `live-path` 兼容地址、**使用全局流访问控制（无 per-entry 例外）**，且发布状态为生效发布（非 `publish.policy=none`、非 `auto_suppressed`/手动抑制、非错误/未发布）。满足者标记 `serving=view`：不生成每入口 `handle_path`/访问块，只建视图链接与元数据；其余一律为**例外**（自定义输出路径/根、额外前缀/别名、旧 live-path、历史 per-entry intranet/custom 等），仍走受管片段并需应用/重载。旧 `publish.port` 已取消，不再有专用流端口；18100/18443 两端口共用同一视图根。
- **固定配置与访问控制**：默认静态根的路由/访问控制只在全局设置变更时生成一次并重载：
  - 路由顺序：管理面显式路由（`/admin`、`/admin/api`、`/assets` 等）与例外入口块放在静态根 **之前**；静态根仅匹配 `<defaultPrefix>/<channel_id>/<file>`（`channel_id` 为合法 ID、排除保留名），禁止吞掉管理/API/静态资源路径；`defaultPrefix=/` 时同样适用。
  - 访问控制：静态根应用**全局流访问控制** `publish.access.stream`（allow/deny，默认 allow 空=全部允许，待确认）；例外入口在自身受管块内使用历史/例外访问策略并置于静态根之前；不得因全局允许列表为空把历史 intranet/custom 例外放宽为公开；默认策略与例外策略由同一访问策略评估逻辑生成，不得绕过；管理访问控制 `publish.access.admin` 作用于管理界面/API/静态资源，不影响流访问；HTTP 18100 与 HTTPS 18443 两端口使用同一视图根和相同流访问策略（协议只决定流是否在对应端口提供，管理/API 两端口均可用）；`/health` 与本机回环按上述豁免。
  - 例外入口若与默认组同路径冲突，例外优先且该频道不创建视图链接；改为默认组或从默认组改为例外时需一次性更新例外片段并应用/重载（此后默认频道常规变更不再重载）。
- **视图更新/清理（无 reload）**：发布、取消发布、策略 `auto↔none`、手动抑制、删除频道时，原子创建/替换/删除 `<viewRoot>/<channel_id>` 符号链接（临时链接+rename 或 unlink）；目标目录必须在允许的默认发布根内、只使用最终 `channel_id`、校验符号链接/路径穿越、禁止跨频道/根外目标。删除/取消发布/`none`/抑制后立即移除视图，旧 URL 立即不可访问；启动/停止不重写片段（视图指向稳定输出目录，停止清空/启动重建由文件自然反映）。视图写失败只记该频道发布状态 `error` 与原因可重试，不改 Caddy 片段、不影响其他频道；启动/reconcile/doctor 重建并清理孤儿视图链接。目录浏览关闭，仅静态文件读取。
- **全局设置与例外仍应用**：缺省路径、存储根、协议、访问控制列表（`publish.access.stream`/`publish.access.admin`）、额外前缀/别名、视图根或例外入口变更仍需保存→应用（validate→reload→selftest→rollback，失败回滚旧片段与旧视图/状态）。默认根频道的发布/取消/删除/启停**不需要**「应用发布」按钮，状态即时为已生效（无待应用阶段）；服务访问页仍保留「应用」用于全局设置/例外，并提供「重建静态视图」（只管视图、不 reload）。访问控制默认语义按用户口径：allow 为空=全部允许、deny 优先（管理/流各自独立）；历史 per-entry 非 public 例外保留，是否统一并入全局列表待用户确认。
- **迁移与兼容**：首次升级后的一次 apply 计算默认组、创建视图链接，并把默认组原有 `handle_path`/访问块从片段移除（一次性重写+reload）；例外组（如 public/custom、额外前缀、旧 live-path、自定义输出根）原样保留；全部校验/自测失败则回滚旧片段与旧生效状态。回滚/降级时旧版仍按每入口片段工作。`publish.policy=none`/手动抑制/未发布/探针失败的频道不得有视图链接；视图存在不等于文件存在（频道未出流时 404 属预期）。 
- **接口字段（实现中/未验证）**：`GET/PUT /api/v1/publish/settings` 增 `access.stream`/`access.admin`（allow/deny）与 `viewRoot`（可为内部默认值；对外仅返回摘要/非敏感状态）；入口返回 `serving: view|exception`、`applyState`（默认组视图更新后即 `applied`；例外/全局设置仍按 apply）；视图重建/检查可复用 apply/doctor（不新增写映射存储）。默认频道发布/取消/删除的响应直接给即时状态；全局/例外变更返回 apply/回滚结果。

**发布模式（仅 HLS/DASH 文件型输出；0.6.2 现状）**

| 模式 | URL 形态 | 说明 |
|---|---|---|
| `root-compat` | 单码率 `/<id>/playlist.m3u8`；ABR `/<id>/master.m3u8`；DASH `/<id>/manifest.mpd` | 兼容旧平台直接访问根路径，默认推荐 |
| `live-path` | 单码率 `/live/<id>.m3u8`；ABR `/live/<id>.m3u8` 为 master、子档 `/live/<id>-<rendition>.m3u8`；DASH `/live/<id>.mpd` | 以频道 ID 为文件名，挂载前缀可配（默认 `/live`） |
| `dedicated-port` | `http://host:<port>/<id>/playlist.m3u8` | 独立静态站点 |
| `none` | 无 | 仅本地/其他子系统消费 |

- 命名规则：单码率统一 `playlist.m3u8`；只有 HLS ABR 才用 `master.m3u8`；DASH 用 `manifest.mpd`。这是兼容旧平台的关键，不能一律用 master。
- 发布路径必须用 `channel_id`（见 4.5），不得直接使用频道名；频道名受 ASCII 安全字符约束。
- 推送类输出（FLV/RTMP/SRT/UDP）不走此入口。

**发布根路径与存储**

```text
#outputs.0.publish.mode root-compat
#outputs.0.publish.root /              # 或 /live（live-path）
#outputs.0.publish.storage.type tmpfs
#outputs.0.publish.storage.root /dev/shm/live   # 可符号链接到内存盘
#outputs.0.publish.storage.maxBytes 4G
#outputs.0.publish.access.mode intranet
```

- 发布入口必须完整配置：模式 + 根路径（`/` 或可配置前缀，如 `/live`）+ 可选端口；路径唯一、规范化，禁止 `..` 与 symlink 逃逸。
- 发布根目录可位于磁盘或 tmpfs；支持 `/dev/shm/live` 或 `/dev/shm` 下其他子目录（允许用符号链接指向内存盘）。**已发布（0.7.0，`2fef0f9`；T4-80~T4-84，见 2.7.12）**：存储选择归输出级/服务根映射（内存盘为 HLS/DASH 推荐默认，自动探测系统 tmpfs + 初始化服务子目录）；本处 `publish.storage.*` 示例仅兼容读取，不再作为新配置入口；内存输出的清理间隔更严（默认 sweep 15s、热检查 1s、`deleteThreshold` 默认 1）。
- **内存盘容量与频道数**：按 `storage.hotInterval`（默认 5s；**规划：内存输出 1s**）检查使用率（**不检查 inode**）；80% 预警、90% 热清理、95% 拒绝新发布并暂停低优先级频道。按 `quota / 单频道预留` 估算可用频道数上限，在创建/启动时做准入，不允许写满内存盘。
- 输出目标默认引用发布根；自定义其他目录需提示“可能无法通过发布入口访问”。**已验证（真实站点，W105，2026-12-20，`bd4481e`；T4-87/T4-98）**：默认输出目录 = 缺省路径存储根下 `<channel_id>/`（follow 可随根解析）；高级配置自定义到任何映射根之外时不生成 URL、不对外暴露（见上文）。
- 默认组映射由视图根即时创建/清理（不 reload；启动/reconcile/doctor 兜底重建与清理孤儿链接）；例外映射与全局设置由 apply/reconcile 维护；禁止目录列表；修改根/前缀/别名、协议或流/管理访问控制必须提示 URL/暴露变化并走应用。
- **默认自动发布；「仅处理，不发布」为显式选项（2026-12-25 用户要求；实现中/未验证；原「发布是独立步骤/默认不自动发布」口径作废）**：新建频道保存成功后，策略为 `publish.policy=auto`（默认）的频道自动创建/更新发布入口并应用站点映射；选择「仅处理，不发布」（`none`）时不创建/不应用映射。仍处于未发布状态的入口 `published=false`、`status=unpublished`，**不计入异常**（`errors=0`），页面明确标「未发布」并给原因/后续操作。发布失败时频道仍保留，状态标未发布/发布失败并给原因与「重试发布」。「发布」不再要求用户手动点击；服务访问页仍可查看、手动发布、重新应用与删除入口，自动入口标来源「自动发布」。实测基准仍在：发布应用后约 3 秒入口可达（频道启动并产出切片后 URL 可访问），删除入口约 4 秒后 404，重新发布约 3 秒后 200。

**端口与服务边界（2026-12-28 更新）**

- **固定双管理端口**：18100（HTTP）与 18443（HTTPS）均提供同一套站点：`/admin`、`/admin/api`、静态资源、流发布路径；两端口都受管理访问控制与登录鉴权保护；18443 不再只提供发布，`/admin` 不再 404；取消独立流端口（`publish.port` 废弃）；端口变更属部署配置，服务访问页不管理。**证书由管理员自行维护**（默认自签证书保证 18443 可用，可在主机/站点配置替换）；服务访问不管理证书。
- 根目录流路径与管理路径（`/admin`、`/admin/api`、`/assets` 等）由路由顺序与保留名校验隔离，静态根不得吞掉管理路径；8080/8081 站点由 frampp 管理，不受本子系统发布配置影响。

**访问控制（流 / 管理两类）**

- `publish.access.stream`：流访问控制，作用于 18100 与 18443 的流发布路径（默认静态根与例外入口），格式 `{allow:[], deny:[]}`（IP 或 CIDR）；不影响管理界面/API/静态资源。
- `publish.access.admin`：管理访问控制，作用于 18100 与 18443 的 `/admin`、`/admin/api`、静态资源等管理路径；不影响流路径。
- 默认语义（按用户口径，待确认）：**allow 为空=全部允许，只受 deny 限制；allow 非空=仅允许 allow 内来源；deny 优先**；两类列表独立。IP/CIDR 规范化校验，非法 422 拒绝保存。
- 首期流访问控制全局一套，不新增每频道编辑；历史入口 `intranet/custom` 等非 public 例外保留，升级不得因全局 allow 为空而放宽为公开；管理访问控制同样全局；是否统一并入全局列表待用户确认。
- `/health` 与本机回环（127.0.0.1/::1）不受两类列表拦截（本机健康检查/自测/救援）；管理 API 其它接口仍需登录/Token；外部 spug 等探活需按列表放行或使用 `/health`；访问控制使用直连来源 IP，不信任未配置的 `X-Forwarded-For`。
- 规则应用：优先 frampp `caddy-access`；不可用时由受管片段生成等价 `remote_ip` allow/deny；应用走 validate→reload→自测→失败回滚；两者都不可用则拒绝应用，不写已生效。
- 站点片段由控制面管理（18100/18443 固定站点与静态根）；不手改 frampp 主配置；reload 失败回滚旧片段。
- **测试功能**：按流/管理域输入 IP 返回 allowed/denied 与命中规则，不修改列表。
- 规则变更审计：操作者、时间、域、列表变更摘要。

**发布生命周期**

1. 输出启用 → 生成产物 → 按模式创建映射/站点。
2. 探针检查入口（HEAD/GET `playlist.m3u8`/`manifest.mpd`）+ 规则生效。
3. 配置变更 → 校验新 URL/根路径/策略 → 应用 → 清理旧映射。
4. 频道删除 → 停止输出 → 配置归档 → 保留审计。**2026-12-25 口径**：删除频道时自动移除该频道的发布入口并重新应用，旧地址随映射移除失效；清理/应用失败时配置仍归档，服务访问页显示残留入口并可重试；磁盘/自定义输出目录仍不自动删除。**2026-12-28 静态根口径（实现中/未验证）**：默认组删除只移除视图链接即时生效（不 reload）；例外组移除入口并重新应用。

### 2.10 增强能力与落地状态（0.6.0）

| 能力 | 优先级 | 状态（0.6.0） | 设计要点 / 已实现口径与限制 |
|---|---|---|---|
| fMP4 输出 | P2 | **已实现（已验证）**（`b443f0e`） | `hls.segmentType=fmp4`，开关化、默认仍 `mpegts`；已实测出流与 `ffprobe` 解析 |
| LL-HLS 低延迟 | P2 | **未实现** | 设计位保留 `hls.lowLatency=on`；本机 ffmpeg 8.0.1 无 `-hls_part` 等低延迟参数，当前只有「明确报不支持」路径——不静默降级、不假装支持 |
| 按需转码 | P2 | **已实现（已验证）**（`7d45184`；0.6.1 冷启动 `1189f4c`） | 有请求/订阅才启动，空闲超时停止；**空闲停止清理输出根下 playlist/切片**（不递归，保留 `preview/` 与雪碧图），**手动停止不清空**；空闲期请求 → **404**，经访问日志唤醒，约 2–4 秒后重试 → 200 且 `EXT-X-MEDIA-SEQUENCE` 全新；播放中客户端 1–2s 轮询算活动。**限制**：首请求 404 需播放器重试；`503 + Retry-After` 需站点片段参与、未做；依赖访问日志可读，旧站点片段需重装 |
| 按客户端能力选档 | P2 | 未实现 | 需要客户端能力探测与 ABR 选档，0.6.0 未落地（见 02 T6-02 行） |
| multi-pass | P2 | **已实现（已验证；默认关闭）**（`b443f0e` + 收敛修复 `1189f4c`） | 根因：pass1 的 `-an` 使两遍输出流集合不同；音频起点早于视频时 `-r`（CFR）只在 pass2 补帧，帧数差 1–2 导致 x264 mbtree 统计不足（`2pass curve failed to converge`，退出码 187）。修复：**pass1 不再 `-an`**，两遍流一致（代价：pass1 多一次音频编码）。同一素材连续 20 次全过、无 187。**限制**：默认关闭；**仅文件型单输出**，直播/多输出 422 拒绝；0.6.0 已发布包仍为旧行为 |
| 响度归一化 | P2 | **已实现（已验证）**（`b443f0e`） | `audio.loudness=off/ebu/dialnorm`，loudnorm 滤镜；已实测生效 |
| 缩略图/雪碧图 | P2 | **已实现（已验证）**（`3df2cde`；周期刷新 `1189f4c`） | 缩略图 BATCH；雪碧图独立 BATCH，产物声明给 UI。`sprite.refresh`：`off` 默认（与 0.6.0 一致）/`60s`/`5m`；同频道最多一个批处理、重叠串行不堆积；失败走原退避、**不判 DEGRADED**；**间隔无下限保护**（过小会连续占 CPU）；实测 10s 间隔 `generated_at` 每 10–11s 更新并产生 `task.batch.refresh` 事件；管理台暂无入口 |
| 源预检 ffprobe | P1 | **已实现（已验证）**（`3df2cde`） | 启动前探测分辨率/编码/帧率，参数不匹配直接失败 |
| 源中继/双实例热备 | P3 | 不做 | 降低切源空档但复杂度高，v1 不做 |
| **加密流（HLS AES-128 / CENC / DRM）** | **P2 · 方案方向已明确（2026-12-31）** | 未实现 | **AES-128 先行、CENC/DRM 暂缓**；源站频道 HLS 输出 AES-128、随机密钥带 key id/版本、手动/定期轮换、旧 key 保留余量、`#EXT-X-KEY`；密钥文件 webroot 外/0600/不进包/备份/日志/审计明文；管理台状态/轮换/审计与管理员预览取 key；源站 key URI 明文/特别 IP（建议仅 relayer IP），由 **tva-live-relayer（规划阶段，未开发）** 用户鉴权、按用户重写 m3u8 key URI 到受保护 key 端点（含 ABR variant 保护）。待 POC 与细节确认（轮换边界、旧 key 保留、token 归属、URI 策略、MPEG-TS/fMP4、ABR 各档）；未排期、未实现，不阻塞主链路；详见 04 §3.20、02 T4-37 |
| SCTE-35 / 多租户 / 分布式 / NLE | 不做 | 不做 | 超出转码模块边界，由其他子系统或专业组件承担 |

> **加密流方案方向（2026-12-31 用户要求，待技术验证；未排期、未实现）**：AES-128 先行，CENC/DRM 暂缓；源站 tva-live-transcoder 负责频道 HLS AES-128、随机密钥带 key id/版本、手动/定期轮换、旧 key 余量、密钥文件 webroot 外 0600 且不进包/备份/日志/审计明文、管理台状态/轮换/审计与管理员预览取 key；源站 key URI 可明文直接访问或特别 IP 访问控制（建议仅放行 relayer IP）。边缘 tva-live-relayer（规划中，未开发）负责用户鉴权、回源获取 playlist、为不同用户返回不同 m3u8 并重写 `#EXT-X-KEY` URI 到受保护 key 端点，校验 token 后回源取 key、按 key id 支持旧 key，ABR variant 亦需会话保护。先 POC 再 AES-128 MVP；测试机 ffmpeg HLS muxer 列出 `-hls_key_info_file`/`-hls_enc*`/`periodic_rekey`，但 ABR 多档、fMP4、轮换周期、Caddy 路由与真实播放兼容待验证；待确认项见 04 §3.20、02 T4-37。

> **0.6.1（已发布，2026-12-13，tag `v0.6.1`）**：上表三条限制已修复并真机验证（`1189f4c`，core 812），另修两处发版验证问题（`9af1a53`，core **832**）——隔离任务人工恢复（`task.retry`，`restart` 不清隔离）与发布入口「未发布」语义（默认不自动发布，未发布时 `/live` 404 属预期；**历史口径，2026-12-25 起新建频道默认自动发布，见 §2.9**）。**0.6.1 已发布**；对外口径以 `CHANGELOG.md` 与发布说明为准（multi-pass 仍默认关闭、仅文件型单输出，不得声称默认可用）。

P2 能力必须保持开关化、默认关闭、不阻塞主链路，不改变默认 HLS 行为。

**状态口径**：只用「已实现（已验证）／未实现」。**版本状态以 `CHANGELOG.md` 与发布说明为准**；能力行内标注所属版本，未发布的能力不得当作已发布宣传。P2 里的未实现项（LL-HLS、按客户端选档）不得在界面给出可操作的开关或假数据，按 03 第 6.1 节隐藏或明确提示不支持。

### 2.11 频道生成工具（配置期，一次性执行）

用于建频道时减少手填，只在配置阶段执行一次，不进入常驻链路。

**A. 网卡 UDP 捕获**

- 入口：CLI `tvatask capture:udp --iface eth0 --seconds 60`，或新建向导「从网卡捕获」。
- 流程：`tcpdump -i <iface> -s0 -w <tmp>/capture.pcap udp` 抓固定时长 → 列出 UDP 会话（src/dst/port/包数）→ 选一路 → 重组为 TS → ffprobe 解析节目/流 → 生成 `#inputs.0.url udp://<group>:<port>` 草稿与建议频道名。
- 频道名：优先取 TS 的 SDT/节目 `service_name`；缺失时用端口/时间生成，交给用户确认。
- 依赖：`tcpdump` 必需；`tshark`（或等价 pcap 解析）可选。缺 tshark 时降级为“只列会话、URL 手填”，结果中明确标注，不静默假装成功。
- **执行位置**：由 `transcoderd`（root）执行，Web 只提交命令并取结果；设超时与输出上限，不在 Web 进程里跑 tcpdump。

**B. TS/流解析与 PID 选择**

- 入口：CLI `tvatask probe:stream <url|file>`，或输入设置里的「解析流」按钮。
- 输出：ffprobe `-show_programs -show_streams` 的节目、PID、类型（video/audio/data）、编码、语言、码率。
- 用途：建频道时选指定视频/音频 PID；保存为 `inputs[].streams[]`（pid/type/codec/language），计划阶段把 PID 映射为流索引（`-map 0:<index>`），映射不到则 plan 报错，不猜。
- 解析同样由守护进程执行，带超时与探测预算；结果可缓存短时复用。

**C. 一键草稿**

- 选会话/节目后生成 tvlist 草稿（输入 URL、PID 选择、建议频道名/ID），默认停用；必须通过预检后才能启用（**频道生成工具草稿，非新建频道保存即启动流程；新建频道默认启用并自动启动见 §2.6.4**）。
- 工具输出与原始抓包放临时目录，用户确认后清理；不自动写入 tvlist。

### 2.12 运行期钩子（每次启动/停止执行的外挂脚本）

用于每次运行都要做的准备（设置路由、mount 文件系统、准备目录/权限等），由 supervisor 调用，**不在 Web 运行空间执行**。

- 配置：频道级 `hooks[]`，每条 `{phase, script, args[], timeout, fatal}`；`phase` = `pre_start` / `post_start` / `pre_stop` / `post_stop`。
- 执行者：只由 `transcoderd`（`Supervisor`）在启动/停止流程中执行；HTTP/Web 不执行任何脚本。
- 方式：以 argv 数组直接执行脚本（`[script, ...args]`，脚本自带 shebang 或显式 `/bin/sh`），**不经 shell 拼接**；环境变量最小化；stdout/stderr 写实例日志与事件。
- 安全：
  - 脚本必须位于允许目录（`config/hooks/` 或配置的 `hooks.dir`），路径规范化，禁止 `..` 与符号链接逃逸；
  - root 属主、`0750`；仅 root 可改；
  - 参数逐个校验，禁止把任意 `/bin/sh -c` 字符串从 tvlist 传入；
  - 执行前写审计，失败记事件。
- 失败与超时：`fatal=true` 时阻止启动（任务 FAILED，写事件+日志快照）；非 fatal 记警告继续；默认超时 10s，超时终止脚本进程组。
- 与 `prepare` 的分工：`prepare` 是内置文件操作（mkdir/软链/权限探测）；`hooks` 是管理员外挂脚本，二者都在启动前执行，顺序 prepare → pre_start hooks。
- 钩子属于计划的一部分：写入 dry-run 与 `plan_snapshots`，参数或脚本变化触发滚动重启。

---

## 3. 任务运行时

### 3.1 状态机

```
PENDING → STARTING → RUNNING ⇄ DEGRADED
   │         │           │
   │         └→ FAILED ←──┘
   │              │
   └→ STOPPING → STOPPED
                  │
                  └→ BACKOFF → STARTING
FAILED → QUARANTINED（熔断）
任意 → ORPHANED（身份校验失败/无主）
BATCH: PENDING → STARTING → RUNNING → EXITED_OK / FAILED
```

### 3.2 reconcile 单轮

1. 扫描 `config/tvlist/*`，解析并校验。
2. 生成/更新 `TaskPlan`，写入 `plan_snapshots`（可 diff）。
3. 与状态库中的 `desired_state` / `observed_state` 对比。
4. 需要启动：检查单例、依赖、并发上限、熔断状态 → 拉起。
5. 需要停止：按 `StopPolicy` 停进程组。
6. 需要重启：仅重启变化的 `role`，不做全量 stop+clean+start。
7. 探活、更新状态、写事件。

### 3.3 启动

- `ProcessSpec` → 占位符渲染（`${source.url}`、`${channel}`、`${output.dir}`）→ 最终 argv。
- `proc_open`（argv 数组）+ `setsid` 建立独立进程组。
- 记录身份三元组 `(pid, start_ticks, boot_id)` 到 `task_runs`。
- stdout/stderr 重定向到实例日志。
- 启动前执行 prepare（建目录、校验可写、清理过期锁），再执行 `pre_start` hooks（见 2.12），任一 fatal 失败则不 spawn。

### 3.4 判活与健康

- 进程层：身份三元组存在且非僵尸。
- 健康层：`process` + `file-fresh`（playlist mtime）+ `output-progress`（切片增长）；可选 `tcp/http/ffprobe`。
- 合成状态：全部通过 `RUNNING`；进程在但健康失败 `DEGRADED`；达到阈值升级为重启；进程退出且非 0 `FAILED`。

### 3.5 停止与孤儿回收

- 停止：`pre_stop` hooks → TERM 进程组 → 每 100ms 检查 → 超时 KILL 进程组 → 清空才 `STOPPED` → `post_stop` hooks。
- 幂等：重复 stop 返回当前状态。
- 孤儿：定期比对状态库活跃实例与系统进程组；身份不符或无人认领的进程，校验后终止并记录。

### 3.6 退避与熔断

- 指数退避 + 抖动；稳定运行超过阈值后清零。
- 窗口内失败次数超限 → `QUARANTINED`，期间不再拉起，UI/事件显著提示。
- **隔离的人工恢复（0.6.1，`9af1a53`，已发布）**：`QUARANTINED` 且 `next_attempt_at` 为空时熔断门取 `PHP_INT_MAX`，历史数据会永久卡死。提供 `task.retry` 控制动作（CLI `bin/tvatask retry <频道> [角色]`、API `POST /api/v1/channels/<name>/actions/retry`、管理台「重试」按钮）：清 `attempts`/`next_attempt_at`/`next_restart_at`/`stall_since` 与 pid 标记，写 `task.retry` 事件并立即 reconcile；任务在跑时返回 `running`、不误杀。迁移为历史空窗口行补「迁移时间 + 900s」，写 `task.quarantine.backfill`（幂等）。**`restart` 不清隔离**（避免绕过熔断），返回 `quarantined=true` + `retry_hint`。
- 依赖未就绪（如输出目录不可写）不启动下游进程。

### 3.7 日志

- 路径：`var/log/instances/<channel>/<role>.<instanceId>.log`。
- 捕获：ffmpeg 的 stdout/stderr 全部重定向到实例日志（`ProcessBackend` 已实现），不遗漏错误输出。
- **ffmpeg 日志级别与完整输出记录**：0.6.3 默认 `-loglevel warning`、运行设置 `log_ffmpeg_level` 五档（`error/warning/info/verbose/debug`）只全局可改（T4-76，`3dc8296`，已验证）；`info` 及以上保留 `Input #0` 输入流分析与每秒统计；预览图进程固定 `error`。**实现（T4-77 后端已发布（0.7.0），`e1b1411`；T4-78 UI `b4aa621`；T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`）；D1 只读展示凭据脱敏修复 `b47f17d`）**：①级别扩展为 `error/warning/info/verbose/debug/trace`（`trace` 为最高程度），默认由 `warning` 调为 `info`；②新增全局 `log_ffmpeg_full`（默认 `true`）与频道级覆盖 `#log.ffmpegLevel`（`inherit` 或具体级别）、`#log.fullOutput`（`inherit`/`true`/`false`）；③`fullOutput=true` 时每个运行把 stdout/stderr **原始全量**写入独立日志文件，**不截断、不抽样**，不传 `-hide_banner`/`-nostats` 等抑制输出的参数（进度统计保留），`-loglevel` 按所选级别（**2026-12-24 补充（已实现（代码+单测）；真实运行未验证）**：`fullOutput=true` 时有效级别下限为 `info`，`error`/`warning` 自动提升为 `info`；仅关闭完整输出才允许更低级别；旧运行已生成的小日志不追溯变大，新运行/重启后生效；预览图等辅助任务固定 `error` 级）；④每次运行记录最终执行的完整命令（`task_runs.argv`）与日志文件路径（`task_runs.log_path`），日志同目录写脱敏后的 `<日志文件>.cmd` 命令文本（0600）；⑤系统设置/高级模式可修改这些设置，按频道改动触发现有滚动重启、重启后生效。
- 轮转：大小 + 保留数 + 压缩；写入与轮转命名一致；默认保留 7 天、单频道 ≤500MB。
- 日志元数据（实例、起止、退出码）写入 `task_runs`，UI 可按频道/实例检索。
- **运行诊断数据与完整输出（T4-77/T4-78/T4-79 已实现并经真实站点验收（T4-79 W109，`b47f17d`）；2026-12-18 需求调整）**：高级模式的常用功能，用于分析流异常，用户需能获得**实际执行的完整命令**与**完整输出日志**，并能在服务器上找到对应文件；W105 真实页面冒烟通过；W109 真实站点与无头 Edge 真实点击通过（含 D1 凭据脱敏修复）：
  - **完整指令**：`task_runs.argv` 记录启动实例前由运行时渲染后的最终 argv（JSON 数组；**不是** `argv_digest` 也不是模板），包含最终 `-loglevel` 与其他已解析参数、实际执行路径；同时在该次日志同目录写脱敏后的 `<日志文件>.cmd`（0600，清理时随日志一起删）。升级前的历史运行该列为空 → 接口标 `argv_recorded=false`，页面说明未记录，**不得用 `plan_snapshots` 当前计划冒充历史指令**。
  - **完整输出**：`fullOutput=true` 的实例日志文件即 stdout/stderr **原始全量**（`ProcessBackend` 直接重定向写入，不截断/不抽样）；`fullOutput=false` 时仍写普通实例日志，但不保证完整。新增只读分块读取（`offset`/`limit` 的 `next_offset`/`total_bytes`、总行数、时间范围）；大日志不整文件载入；运行中可读已写入部分；日志按保留策略清理后返回明确标记，不返回旧内容或假数据。
  - **输出记录设置**：全局 `log_ffmpeg_level`（`error/warning/info/verbose/debug/trace`，默认 `info`）与 `log_ffmpeg_full`（默认 `true`）；频道级 `#log.ffmpegLevel`（`inherit` 或具体级别）、`#log.fullOutput`（`inherit`/`true`/`false`）。按频道设置改动使配置摘要变化，触发既有滚动重启，下次运行生效；`trace` 输出量很大，界面明确提示磁盘占用。**2026-12-24 补充（已实现（代码+单测）；真实运行未验证）**：完整输出开启时最终生效级别若为 `error`/`warning` 自动提升为 `info`（解析与 argv 生成两处）；关闭完整输出才保留低级别；「下载完整日志」接口按原文件全文返回、不截断（158,890 字节原日志用例），内容少多因历史运行级别低。
  - **文件位置**：每次运行的 `task_runs.log_path` 记录实际日志文件位置；`runs/{run_id}` 返回日志文件路径（服务器上的位置）、级别、是否完整输出。该绝对路径**仅在高级模式「运行输出」诊断视图及其接口中提供**，其他页面/概览/列表/健康/监控不显示。
  - **退出原因**：组合 `task_runs.exit_code/exit_signal/state` + `exit_reason`（或用最近 `task_events` 的 `reason` 兜底）+ 任务级 `attempts/next_attempt_at/quarantined` + `incident_logs` 首尾快照；无原因记录时显式「无具体原因记录」；正常计划内停止不算异常退出。退出码/信号/原因码只在该诊断视图内呈现。
  - **脱敏与保留**：argv、`<日志文件>.cmd`、完整输出、下载与错误详情共用现有脱敏规则（URL 口令、`token=`/`password=` 等）；掩码后保留参数结构；磁盘上的原始实例日志不改写（供本机分析），接口与页面输出统一脱敏。**D1（`b47f17d`）**：带凭据输入源 URL 的**全部只读展示**统一脱敏（`RunOutput::sanitizeText` 复用 `IncidentRecorder::sanitize`；覆盖频道列表文本/title/data-search、总览紧凑行、详情头部、输入源 tab、服务访问页与内嵌 `publish-init` JSON、事件/计划错误/告警、转码与配置诊断 argv、源池 URL、兼容模式列表）；可编辑表单（新建/编辑页、配置 tab 快速修改与原始配置文本域、legacy 编辑表单）与后端 API 语义不变、仍回显/返回原始值（编辑能力所需，属有意设计）。日志保留沿用 `log_keep_days`（默认 7 天）与 `log_max_bytes_per_channel`（默认 500MB）；清理按最旧优先，**不删运行中的日志**，最新一次完成运行与最近一次异常运行的完整日志在保留天数内优先保留（容量上限过小时页面提示调大，不静默截断当前文件）；argv 与侧写命令随运行/日志一同清理，清理后条目仍可显示历史元数据但标 `log_available=false`。
  - **接口**：`GET /api/v1/channels/{name}/runs` 补 `has_argv`/`exit_reason`/`log_available`/`log_bytes`；新增 `GET /api/v1/channels/{name}/runs/{run_id}`（单次运行详情：脱敏 argv、退出原因、日志元数据与服务器日志文件路径、级别、是否完整输出）、`GET /api/v1/channels/{name}/runs/{run_id}/log?offset=&limit=`（分块全文，`download=1` 下载脱敏全文）、`GET /api/v1/channels/{name}/exit-summary`（最近一次异常退出摘要，正常停止返回空）；设置沿用 `POST /api/v1/system/settings`（`log_ffmpeg_level`/`log_ffmpeg_full`）与频道配置保存（`log.ffmpegLevel`/`log.fullOutput`）。

**故障日志快照（incident）**：每次异常必须留下“最初的记录 + 最后面的记录”，避免日志被轮转/覆盖后失去现场。

- 触发：`task.exited`（非 0 或非计划停止）、`task.spawn_failed`、进入 `QUARANTINED`、质量 `critical`、`source.switch` 失败。
- 内容：从**当次实例日志**抓取首部 N 行（默认 50，启动参数/版本/输入信息）与尾部 M 行（默认 200，报错上下文），连同 `reason`、`exit_code/signal`、`run_id`、`log_path`、起止时间写入 `incident_logs`。
- 截断：单条快照 ≤64KB；超长按行截断并在首尾标注 `... (truncated)`；敏感字段脱敏。
- 保留：每频道最近 50 条或 30 天（先到为准）；完整日志仍按 3.7 的 7 天/500MB 策略。
- 读取：UI 事件页/日志页展开首尾片段、一键下载完整日志；API `GET /channels/{name}/incidents`、`GET /incidents/{id}`。
- 性能：快照在守护进程内同步读取文件，限制读取字节数，不阻塞 reconcile。

### 3.8 清理

- 清理由 `CleanupPlan` 或定时任务执行：过期切片、临时文件、旧日志。
- 支持磁盘配额；超限时按最旧优先清理并告警。
- 删除频道：停全部实例 → 确认无存活 → 归档到 `config/tvlist/.archive/` → 清理内存盘输出目录 → 清除源池记录；仍有实例未停止时返回 409 `config.delete_busy`，配置与产物保留、可重试；磁盘/自定义输出目录不自动删除；**2026-12-25 变更（实现中/未验证）**：删除频道时自动移除该频道的发布入口并重新应用，旧地址随映射移除失效；此前 2026-12-24「不逐条删除发布入口」口径作废。

### 3.9 数据库租约与 fencing

`supervisor_lease` 单行表：

| 字段 | 说明 |
|---|---|
| `owner` | `hostname:pid:instance` |
| `pid` | 进程号 |
| `acquired_at` / `updated_at` | 获取/续租时间 |
| `expires_at` | 租约到期时间 |
| `fencing_token` | 每次接管递增 |

规则：

- TTL 默认 5 秒，续租周期不超过 TTL/3。
- 只有持有未过期租约的实例可以写状态库/拉起进程。
- 接管时 `fencing_token + 1`；旧 token 的写入必须被拒绝并记事件。
- 持租约进程 pid 不存在 → 租约视为失效，允许接管。
- supervisor 重启后先接管租约，再 adopt 存活实例；不允许第二个 supervisor 并发拉起。

### 3.10 并发上限与排队

- 三级上限：全局 `--max-processes`、每驱动 `--max-per-driver`、每频道 `resources.maxProcesses` / `schedule.concurrency` / `--max-per-channel` 取最小正数。
- 候选任务按 `priority` 降序、`task_id` 稳定排序。
- 单轮最多拉起 `maxSpawnPerCycle`（默认 3）。
- 容量不足时任务保持 `PENDING`，写 `queued_at` 与一次 `queue.wait` 事件；下一轮容量释放后补位。
- 排队不抢占正在运行的低优先级任务；`priority` 只决定排队顺序。
- 被 kill 的实例先进入 BACKOFF（不占槽），空槽由排队者补上，避免超发。

### 3.11 configDigest 与滚动重启

- 对规范化配置 + 影响进程的参数计算 `config_digest`，写入 `tasks`。
- 配置变化时只重启 digest 变化的 role，不全量 stop+clean+start。
- 重启保留输出目录与切片；成功后更新 `config_digest` 与事件。
- 保存后 UI 显示“已提交，等待下一轮 reconcile”，轮询到 digest 更新且 observed 回到 RUNNING。
- supervisor 重启：从状态库读取活跃实例，身份三元组校验通过则 adopt（不重复拉起），否则按 ORPHANED 处理。

### 3.12 HLS 播放连续性

- HLS 输出默认强制加入 `-hls_flags append_list` 与 `omit_endlist`，不允许 tvlist 覆盖关闭；**例外（0.6.2 已发布）：`hls.initTime` 生效时去掉 `append_list`**——ffmpeg 8.0.1 的 `append_list` 不支持 `hls_init_time`，此时重启后 playlist 以 epoch 序号重写；把 `hls.initTime` 设为 `off` 即恢复原行为与 `append_list`。
- 使用 `-hls_start_number_source epoch`，重启/切源后 `MEDIA-SEQUENCE` 不回退。
- 默认切片文件名使用 `%06d.ts`，避免 `%H%M%S` 在 1 秒切片下撞名。
- 重启、切源、adopt 均不得清理输出目录；prepare 只做 `mkdir`/软链/写权限探测。
- 健康宽限：新实例启动后等待 `max(healthGraceMs, file-mtime maxAge + 500ms)` 再判定，避免旧 playlist 过期误判。
- 播放入口检查：master playlist 可解析、无 `#EXT-X-ENDLIST`、切片数量与序号连续。

### 3.12.1 启动快速起播与过期切片（0.6.2，已发布）

- **`hls.initTime`**（`5879e57`）：频道级键，默认 `1s`，`off`/0 关闭，范围 0–60 秒；**仅当 0 < initTime < segment 时生效**。生效时加 `-hls_init_time`，并用 `-force_key_frames` 的分段表达式对齐关键帧（前 `list` 个切片按 init 间隔，之后按 segment 间隔）。显式 `video.gop` 保留；`copy` 输出只加 `init_time`。实测 segment=6/list=3：关闭时集齐 3 条切片需 **18.65 秒**，开启后 **3.91 秒**。
- **取舍**：ffmpeg 8.0.1 的 `append_list` 不支持 `hls_init_time`，所以 initTime 生效时去掉 `append_list`（重启后 playlist 以 epoch 序号重写）；`hls.initTime off` 恢复原行为。
- **过期切片删除**（`fe53b04`）：HLS 参数统一带 `delete_segments` 与 `-hls_delete_threshold`；新增 `outputs[].deleteThreshold`（范围 1–100，默认 3；**0 会被拒**，ffmpeg 要求 ≥1）。保留窗口 ≈ `list + threshold`；实测连续运行切片数稳定在 `list + threshold`；**断流重启会多留约 `threshold` 个**，由下条周期兜底清理。
- **默认输出路径**（`fe53b04`）：新建向导默认输出改为 `<paths.media>/hls/<频道名>`（落在 `<prefix>/var/media/...` 下），不再写死 `/data/streaming`；后台仍可改 `target`。

### 3.13 源健康与切换细则

源池表在基础字段上增加：

`priority`、`last_probe_at`、`probe_ms`、`switched_away_at`、`suppress_until`；`tasks` 增加 `active_source_id`、`failover_count`、`source_down_since`。

探测：

| 协议 | 判定 |
|---|---|
| RTSP | TCP 建连 + OPTIONS 200 + DESCRIBE 200 + SDP 含 `m=video/audio` |
| RTMP | TCP 建连 + C0/C1 握手 + S0 首字节 `0x03` |
| HLS | HTTP 2xx + `#EXTM3U` + `#EXTINF/#EXT-X-TARGETDURATION` |
| HTTP-TS/FLV | HTTP 2xx + 实际读到 ≥1024 字节 |
| file | 文件存在且 size>0；FIFO 按可读放行 |
| UDP/SRT | 无法无损探测，标记 `skipped=true, ok=true` |

- 探测使用非阻塞 socket + 严格 deadline；单轮总预算默认 2000ms，且不超过租约 TTL/2。
- 运行期健康：HLS `artifact-exists + file-mtime + progress-stall`；录制 `artifact-exists + file-growth`；推流 `process-alive + tcp-connect`。
- `freeze-detect` 只产生 `degrade`，不触发切源；断流类失败才进入 `switchChecks`。
- 防抖：连续 `failureThreshold` 次失败才判死；切走后写 `suppress_until`；每源独立指数退避（2s→60s）；全部不可用则 QUARANTINED，到期重置。
- 切换顺序：标记当前源 DEAD → 估算 `down_since` → 在预算内探测候选 → 停止旧实例（TERM/KILL）→ 替换输入 URL → 启动 → 写 `source.switch` 事件。
- 事件字段：`from/to/reason/probe_ms/downtime_ms/down_since/switched_at/from_protocol/to_protocol`。
- 已知空档：单实例切源约 9–13 秒；多档位依次重启时后切档位更长，UI 必须展示实测值。

### 3.14 计划权威与运行期限定重写

计划（argv、产物、健康、策略）由 Planner 独占生成，运行时只负责渲染与受限替换，**不得重新拼装命令或改变转码语义**。

- `argv` 中的动态值使用白名单占位符：`${source.url}`、`${source.id}`、`${encoder}`、`${channel}`、`${output.dir}`。
- 启动时由运行时一次性渲染为最终 argv（数组，不经过 shell）；记录 `task_runs.argv_digest`，完整计划见 `plan_snapshots`。
- 切源：只更新 `${source.url}` / `${source.id}`，重新渲染后重启实例，不重新 plan。
- 编码器降级：仅当同族编码器的参数集兼容时替换 `${encoder}`；参数集不同（如 NVENC → libx264 的 preset/码控差异）必须重新 plan，禁止只换编码器名。
- 占位符缺失、无法渲染或替换后参数不兼容：停止实例并重新 plan，写 `plan.replanned` 事件说明原因。
- `labels` 契约：每个 `ProcessSpec` 至少包含 `channel`、`role`、`protocol`、`rendition`、`inputIndex`、`sourceId`、`encoder`、`mergeUnit`；供筛选、指标、排队计数与重写定位使用。
- 限定重写只影响被替换的占位符；任何需要改滤镜、映射、封装参数的变化都必须走“配置变更 → 新计划 → digest 变化 → 滚动重启”路径。

### 3.15 重启策略：夜间通用重启 + 频道可选定期/质量重启（2026-12-18 调整；T4-95~T4-97）

用于抑制少量丢包长期累积导致的逐步劣化（如码率/切片质量漂移、PID/时间戳变化等）。**默认必须有通用重启**：supervisor 每天在全局定义的夜间时段对运行中的频道做一次滚动重启；**频道级额外质量监控与更短周期的重启是可选的**。0.6.3 现状：全局/频道 `lifecycle.restartInterval`（默认 `off`）与 `lifecycle.restartJitter`（默认 5m），深度质量检查 `quality.enabled` 默认关；本设计改变默认并扩展。

**1. 全局夜间重启（默认开启）**

- 全局设置（系统设置「运行设置」/`config/runtime.json`）：`lifecycle.nightlyRestart` 默认 **true**；`lifecycle.nightlyRestartAt` 默认 **04:00**（服务器本地时区，HH:MM）；`lifecycle.nightlyRestartSpread` 默认 **30m**（0–120m 错峰窗口）。
- 调度：对每个正在运行且期望运行的频道，每天在 `at + 频道稳定偏移(0..spread)` 触发一次滚动重启；偏移按频道固定/稳定计算，避免所有频道同一秒重启；使用 `Scheduler`，由 `Supervisor` 按正常停止/启动执行，保留输出目录、切片与时移窗口，不删除配置/数据。
- 跳过：启动中/重启中/退避中/隔离中/已暂停/按需空闲/窗口外/已停用/正在停止 → 跳过并记 `restart.scheduled.skipped`（原因），不计异常；同一频道同一时刻只触发一个计划重启。
- 规则：计划重启不计入失败次数、不触发熔断、不改变 `desired_state`；完成后重置失败窗口；与录制窗口结束/外部手动启停冲突时以正常停止/跳过为准，不重复拉起。
- 可观测：事件 `restart.scheduled` / `restart.scheduled.skipped`；频道「健康」页显示生效策略、下次计划重启（时间/剩余）与最近一次计划重启；系统设置显示夜间重启时间与错峰窗口。
- 兼容（旧配置）：保留 `lifecycle.restartInterval`/`lifecycle.restartJitter` 兼容读取；**显式**设 `lifecycle.restartInterval` 非 `off` 的频道/全局按原固定间隔模式（夜间重启不叠加）；**显式 `off` 的频道保持关闭**；未显式设置的频道升级后按新默认启用夜间重启。旧全局默认 `off` 不等于“用户显式关闭”。

**2. 频道可选定期重启**

- 频道高级配置 `#lifecycle.restartMode`：`inherit`（默认，继承全局夜间重启）/ `off`（本频道不做定期重启）/ `interval`（自定义周期）。
- `interval` 时 `#lifecycle.restartInterval`：整数小时（1–24，常用 2/4/6/12/24；默认 6h）与 `#lifecycle.restartJitter`（默认继承全局 5m）。适用于少数需要每几小时重启的频道（如源 PID/时间戳漂移、丢包敏感频道）；启用后该频道不再叠加全局夜间重启。
- 保存后按新策略调度（不作为质量重启、不立即强停正在运行的频道；下次调度生效）。计划重启规则同上（保留数据、不计失败、跳过条件）。

**3. 频道可选质量监控与质量触发重启**

- 深度质量检查按频道可选（`quality.enabled` 默认 false）；检查项扩展见 2.7.11：流存在、时间戳、连续性/丢包、解码、切片完整性，新增**日志丢包/损坏分析**与**切片大小变化**（可选/可配）；`quality.interval` 默认 300s。
- 额外代价：日志/切片分析比普通健康采样重，作为 `kind=periodic` 低优先级任务，不二次拉源；**默认关闭**；建议只对丢包/漂移敏感频道开启。日志丢包检查依赖转码输出（建议启用 T4-77「保存完整输出」并适当提高日志级别；未开启时页面标注“日志可能不完整”，不静默改配置）。
- 质量触发重启（可选）：`quality.action` 默认 `alert`（仅告警/事件）；显式设为 `restart` 时，连续 N 次（默认 2）warn 或出现 bad 且距上次质量重启 ≥ `quality.restartCooldown`（默认 30m）才触发滚动重启；不计失败/不熔断、不改配置；事件 `restart.quality`；不运行/暂停/退避/隔离跳过；质量仍差继续告警，冷却后可再次触发。**默认不自动重启**；`lifecycle.restartMode=off` 只关闭定期重启，质量触发仍由 `quality.action=restart` 显式决定。
- 告警/展示：质量样本记录新检查项与是否由质量触发重启；频道「质量」/「健康」页、事件与告警可查；连续劣化只建议或按显式策略重启，**不得静默修改配置**。

### 3.16 周期任务与资源清理调度

- 分工：`Scheduler` 负责周期/一次性作业，`Supervisor` 只负责常驻 service 进程与重启；周期作业不占常驻进程槽。
- 周期作业：

| 作业 | 默认间隔 | 说明 |
|---|---|---|
| `health.stall` | 1s | 计算各输出 stall，更新状态 |
| `metrics.collect` | 10s | host/network/GPU/task |
| `storage.hot` | 5s | tmpfs/输出目录配额检查与热清理 |
| `log.rotate` | 1h 或按大小 | 日志轮转与过期清理 |
| `cleanup.cold` | 1h | 过期切片、预览图、临时文件 |
| `cleanup.segments` | 300s（`segment_sweep_seconds`，0/off 关闭；**启动先跑一次**） | **0.6.2 已发布：过期切片周期兜底**（`a2cbeef`）：只扫 `hls`/`dash` 输出；被 playlist/manifest 引用的**永不删**；未引用且 mtime 超窗才删；`init.mp4` 永不删；已停止频道的过期清单一并清；运行中不删清单；事件 `storage.sweep`。保留窗口 = `max(60, (list_size + delete_threshold) × segment_duration)` 秒 |
| 预览/雪碧图保留期清理 | 同 `cleanup.segments`（各自异常隔离） | **0.6.2 已发布**（`b08145b`）：`preview.retention`（默认 6h，off/0 关闭）生效；只删过期图片（按 mtime），非图片/子目录/软链不动；雪碧图**每个扩展名永远保留最新一份**；事件 `storage.preview_sweep`；`segment_sweep_seconds=0` 只关切片兜底、预览仍按 300s；`todo.preview_retention` 已移除；**1.0.5（实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））**：保留期独立并与 HLS 共用清理周期/过期判断；共享目录跳过（判定覆盖显式/默认/follow 默认等，含未运行/无任务频道），手动/生命周期清理见 §6.2.5 |
| `preview.export` | 按输出配置 | 生成预览图 |
| `quality.check` | 按频道配置 | 深度质量检查 |
| `restart.scheduled` | 1s 检查 | 到期触发计划重启 |

- 作业约束：`singletonKey` 防重复、重叠抑制、严格超时、低优先级与 nice；单轮预算内切片执行。
- 存储保护（**0.6.2 已发布，T4-46，`9396244`**）：
  - `storage.type=disk|tmpfs`；tmpfs 必须 `storage.maxBytes>0`（否则 422）；`storage.root` 默认派生 `<media>/<channelId>`；`storage.maxAge`（off，默认 0）。
  - 5s hot 检查：≥80% `storage.warn`；≥90% 跨频道清理未引用旧切片到 88%（`storage.high`/`storage.cleaned`）；≥95% 按 priority 升序暂停低优先级频道（`PAUSED`、`storage.pause`/`storage.emergency`），回落后 `storage.resume` 自动恢复。
  - 保护对象：不删 playlist 引用/最新切片、5s 内写入的文件、`init.mp4`、雪碧图。
  - 准入：`capacity = floor(挂载总量×90% / 本频道 maxBytes)`；创建请求 → 422，启动 → `PAUSED` + `storage.admission_denied`。
  - 限制：**不检查 inode**；依赖 Linux `/proc/mounts`；95% 暂停按 `maxBytes` 估算；保护只识别任务行（`tasks.storage_max_age` / `priority`，`channels.storage_paused` / `storage_paused_at`）。
  - 系统页提供内存盘卡片；新建向导提供 storage 字段。
- **内存输出更严格清理（已发布（0.7.0），`2fef0f9`；T4-82，见 2.7.12）**：含 `memory` 输出的频道 `cleanup.segments` 按 `storage.memorySweepSeconds` 默认 **15s**（纯磁盘仍 300s），启动前先跑一次；`storage.hot` 按 `storage.memoryHotInterval` 默认 **1s**（纯磁盘 5s）；`outputs[].deleteThreshold` 内存默认 1（磁盘 3）；兜底窗口下限内存 15s（磁盘 60s）；预览/雪碧图默认落磁盘，显式落内存时 `preview.retention ≤ 30 分钟`；停止/禁用/删除频道清空内存输出目录。
- 日志保留：默认 7 天 + 500MB/频道上限；按大小轮转、按年龄清理；UI 提供最近实例日志尾部。
- 清理与预览/质量任务失败写事件，不阻塞主循环。

### 3.17 外部进程可见性与预期核对（规划，未实现；T4-92~T4-94，2026-12-18 用户要求）

**目标**：能显示本服务当前涉及的全部外部进程，并在频道详情与系统级总览里对照“应运行/实际运行”，特别是发现**应该有转码但没有的进程**与**意外残留进程**，用于判断运行是否正常。

**范围**：本服务 supervisor 启动/管理的外部进程——转码引擎（ffmpeg 转码进程）、预览图/雪碧图批处理、质量检查/探测（ffprobe）、源预检、抓包/解析工具（tcpdump/tshark）、运行期 hooks；以及与本服务运行目录/输出/日志标记匹配的残留进程。**不含**守护进程自身、Web/站点服务与系统其他进程。
- **按需短进程**（预览/雪碧图/质量/探测/抓包/解析/hook 等）只在运行期间列出，退出即移除，**不作为“应有未运行”**。
- **“应有”核对只针对按期望态应常驻的转码引擎进程**：按频道当前期望态（启用、计划窗口内/按需活跃、未被暂停）与当前 `plan` 的进程角色，得到应存在的转码进程集合。

**判定口径**：
- **应有（expected）**：应常驻的转码进程按计划存在；手动停用、窗口外、按需空闲、暂停、删除 → 标「按计划不运行」，不算缺失；启动失败、异常退出、退避、隔离等 → 标「应有未运行」并显示原因（取任务状态与最近事件）。
- **实际（actual）**：supervisor 登记的进程身份 + `/proc` 复核（`(pid, start_ticks, boot_id)` 与 cmdline，防 PID 复用误认）。`/proc` 不可读、守护进程未运行或快照过期 → 「无法核验」，不得显示为 0 或“缺失”。
- **状态**：`running`（应有且实际）、`missing`（应有未运行，附原因）、`unexpected`（实际存在但不被当前计划/登记承认：残留/孤儿/旧运行）、`transient`（按需短进程运行中，不参与缺失核对）。
- **防止瞬时误报**：启动中/重启中的预期进程给启动宽限（默认 5s，或至少 2 个核验周期），连续 2 个核验周期仍缺失且非计划性不运行才记为 `missing`；避免启动/切换瞬间抖动。**正常** = 应有转码进程全部 `running` 且 `unexpected` 为 0。

**数据与更新**：新增**当前快照表** `runtime_processes`（不保留历史）：`key, channel, kind, role, expected, state, pid, pgid, start_ticks, boot_id, argv, started_at, last_seen_at, reason, run_id, log_path, updated_at`；`kind` 为 `transcode|preview|sprite|quality|probe|capture|hook|other`。supervisor 每个核验周期（运行设置 `process_audit` 默认开、`process_audit_interval` 默认 1s，范围 1–10s）刷新/清理快照；所有外部进程启动时登记、退出时注销；`/proc` 中命令行匹配本服务标记但不在登记/预期内的进程列为 `unexpected`（身份校验复用现有孤儿/进程身份逻辑，避免误杀无关进程）。Web/API 只读快照；快照超过 3 个周期未更新标 `stale` 并按「无法核验」展示。`argv` 按统一规则脱敏；`log_path` 仅用于诊断视图关联，不进入普通页面/其他接口。

**接口**：
- `GET /api/v1/channels/{name}/processes`：该频道当前外部进程与对照：`{daemon_ok, stale, updated_at, expected_count, running_count, missing_count, unexpected_count, processes[]}`；每项含 `key, channel, kind, role, expected, state, pid, pgid, started_at, uptime_ms, argv(脱敏), reason, run_id, log_available`；另有 `plan_state`/`schedule_state`（按计划不运行原因）。缺失进程没有 PID；按计划不运行的频道返回空进程并给原因。
- `GET /api/v1/system/processes?status=missing|unexpected|all`：全局总览：`{daemon_ok, stale, updated_at, summary:{expected_transcode, running_transcode, missing, unexpected, transient}, rows[]}`；`rows` 含 channel/kind/role/expected/state/pid/started_at/reason/run_id；`status=missing` 只返回应有未运行，`unexpected` 只返回意外残留。
- 进程视图只读，不新增杀进程动作；残留进程按现有孤儿回收/重启流程处理或从「运行输出」看退出原因；设置项走 `POST /api/v1/system/settings`（`process_audit`/`process_audit_interval`）。

---

## 4. 配置模型

### 4.1 tvlist 规则

- 首行：`#type <key>`。
- 可选 `#id <id>`：频道 ID（小写字母+数字，4–12 位，默认 8）。仅创建时允许显式指定；缺省由系统按频道名生成。**`#id` 只是人工备注、解析器不回读，权威 ID 在状态库**（创建即落库、不可变，见 4.5）。
- 可选 `#description <文本>`（**已发布（0.7.0），`a245f77`，T4-85**）：频道描述，最多 200 字；仅展示/备注，不参与计划与配置摘要，变更不触发重启。
- `#key value`：单值；重复 key 按 list 保存。
- 裸行：一个源 URL（保持旧语义），映射为 `inputs[]` 中的一个输入。
- 旧 `#input.*` 映射为 `inputs[0].*`；旧 `#video.*` / `#audio.*` / `#hls.*` 映射为默认输出参数。
- `#profiles.<n>.*` 定义频道级编码参数；`#outputs.<n>.profile` 引用参数（全局参数见 `config/encoding-params/<name>/v<N>.json`）。
- `#inputs.<n>.streams.<m>.*`：TS PID 选择（pid/type/codec/language），见 2.11。
- `#hooks.<n>.*`：运行期外挂脚本（phase/script/args/timeout/fatal），见 4.6。
- 可选 `#schema <n>` 声明版本。
- 未知字段：报错并列出候选；`deprecated`：告警。
- 所有错误带 `channel + file + line + field`。

### 4.2 示例（新字段）

```text
#type transcode
#inputs.0.url http://127.0.0.1:18091/a.ts
#inputs.0.protocol http-ts
#inputs.0.probesize 512K
#inputs.0.analyzeduration 1
#inputs.0.failoverUrls.0 http://127.0.0.1:18093/a.ts
#failover.mode on-failure
#restart.mode on-failure
#restart.maxAttempts 5
#health.stallTimeout 5
#health.failureThreshold 3

#outputs.0.id hls
#outputs.0.kind hls
#outputs.0.container hls
#outputs.0.target /data/streaming/live-transcoder/channel1
#outputs.0.map.0 0:v:0
#outputs.0.map.1 0:a:0
#outputs.0.video.encoder libx264
#outputs.0.video.encoderPreset veryfast
#outputs.0.audio.encoder aac
#outputs.0.audio.bitrate 96
#outputs.0.hls.segmentDuration 2
#outputs.0.hls.playlistSize 6

#execution.mode per-output
#artifacts.thumbnail true
```

旧格式（`#input.url`、`#video.*`、`#hls.*`、`#outputs.0.urlOrPath`）由 legacy 别名映射到新模型，保证 v2026 tvlist 可直接解析。

### 4.3 字段分组

| 分组 | 内容 |
|---|---|
| capability | ffmpeg 能力探测缓存、编码器/复用器/滤镜候选 |
| inputs | 多输入：URL、协议、格式、输入选项、探测、硬件解码、主备 |
| profiles | 命名编码参数：编码器、码控、分辨率、帧率、音频、滤镜、硬件加速 |
| video | 默认视频参数（无参数时使用）：编码器、码控、preset、GOP、profile/level、分辨率、帧率 |
| audio | 默认音频参数：编码器、码率、采样率、声道、布局 |
| outputs | 多输出：类型、容器、目标、map、每路编码/滤镜/复用器选项、HLS 参数 |
| execution | 多输出执行模式与分组（encode-unit / per-output / single-process / auto） |
| hwaccel | 模式、厂商、设备、降级链 |
| resilience | 重试、退避、熔断、健康阈值、切源 |
| lifecycle | 定期重启间隔、抖动、生效范围 |
| quality | 深度质量检查开关、间隔、采样时长 |
| preview | 预览图开关、间隔、保留、尺寸、格式 |
| storage | 磁盘/tmpfs、配额、热清理间隔 |
| resources | 优先级、并发上限、nice |
| artifacts | 缩略图、封面、清理策略 |

### 4.4 字段补充与默认值

**频道**

| 字段 | 默认 | 说明 |
|---|---|---|
| `id` | 自动 | 频道 ID，4–12 位 `[a-z0-9]`，目标约 8 位（可读时允许更短）；规则见 4.5；创建后可显式指定，之后不可变 |

**输入**

| 字段 | 默认 | 说明 |
|---|---|---|
| `kind` | `url` | `url` / `test`（测试信号） |
| `loop` | `false` | 本地文件 `-stream_loop -1`；测试信号建议开 |
| `readMode` | `realtime` | `realtime` 加 `-re`；文件转码可设 `file` |
| `test.pattern` | `smptebars` | `smptebars/testsrc2/testsrc/color` |
| `test.size` / `test.rate` | `1280x720` / `25` | 测试画面尺寸/帧率 |
| `test.duration` | `0` | 0=无限 |
| `test.audio` / `test.frequency` | `sine` / `1000` | `sine/anullsrc/none`；频率 Hz |
| `test.timecode` / `test.fontFile` | `true` / 空 | 时间码与字体；字体缺失预检 fatal |
| `reconnect` | `true` | HTTP/RTMP 断线重连 |
| `rtspTransport` | `tcp` | `tcp/udp` |
| `probesize` / `analyzeduration` | `512K` / `1s` | 解析探测 |
| `genpts` | `false` | `-fflags +genpts` |
| `ss` / `t` | 空 | 输入定位与时长 |
| `failoverUrls[]` | `[]` | 源池备源 |
| `rotate` | `false` | 多源轮换 |
| `profileHint` | `auto` | 旧 `#srctype/#hdstream` |
| `interface` | 空 | 网卡绑定；不可用时明确报错 |

**视频**

| 字段 | 默认 | 说明 |
|---|---|---|
| `codec` / `encoder` | `copy` / `auto` | 编码器需能力校验 |
| `encodingProfile` | 空 | 编码参数版本引用 `name@N` |
| `qualityMode` | `bitrate` | bitrate/cbr/vbr/crf |
| `bitrate` / `maxBitrate` / `bufSize` | 2000 / 0 / 0 | kbps |
| `crf` | 空 | 仅 crf 模式 |
| `encoderPreset` | `veryfast` | x264/x265 档位 |
| `profile` / `level` | `high` / 空 | H.264/HEVC |
| `gop` | 60 | 帧 |
| `resolution` / `fps` | `input` / 0 | 0 跟随源 |
| `pixelFormat` | `yuv420p` | |
| `deinterlace` | `bwdif` | off/bwdif/yadif；copy 不加 |
| `aspect` | `source` | source/16:9/4:3 |
| `filter` | 空 | 白名单字符 |
| `extraEncoderArgs[]` | `[]` | 受控追加 |

**音频 / HLS**

| 字段 | 默认 | 说明 |
|---|---|---|
| `audio.codec` / `bitrate` | `copy` / 128 | |
| `audio.sampleRate` / `channels` | 48000 / 2 | |
| `audio.trackIndexes[]` | `[0]` | 多音轨 `-map 0:a:N` |
| `audio.loudness` | `off` | off/ebu/dialnorm |
| `hls.segmentDuration` / `initDuration` | 10 / 1 | 秒 |
| `hls.playlistSize` | 5 | 0–100 |
| `hls.segmentType` | `mpegts` | mpegts/fmp4 |
| `hls.flags`（逗号/空格分隔字符串） | 默认含 `temp_file`、`independent_segments`（原 `delete_segments` 仍加） | append_list/omit_endlist 由 HLS 连续性强制；**0.6.2 已发布：`hls.initTime` 生效时去掉 `append_list`**；**B 批已发布（0.7.0，`2fef0f9`，T4-83）**：普通/ABR/tee 三处统一默认 `temp_file+independent_segments`；允许可选 `program_date_time`（默认关）；拒绝 `single_file`、`split_by_time`、`iframes_only`、`round_durations`、`periodic_rekey`、`second_level_segment_*`、`segment_size`、`enc*`（422 `hls.flag.unsupported` 列出可用项）；`temp_file` 遗留 `.tmp` 纳入兜底清理 |
| `hls.segmentFilename` | `%06d.ts` | 避免同秒撞名 |
| `hls.startNumberSource` | `epoch` | 重启/切源接续 |
| `hls.lowLatency` | `off` | LL-HLS **未实现**（ffmpeg 8.0.1 无低延迟参数，只有明确报不支持）；开关保留设计位，不具备能力时不得显示为可用 |
| `hls.playlistPrefix` / `masterPlaylist` | 空 / `master.m3u8` | |
| `hls.initTime` | `1s` | **0.6.2 已发布**（`5879e57`）：off/0 关闭，0–60s；仅 `0 < initTime < segment` 生效；生效时加 `-hls_init_time` + `-force_key_frames` 分段对齐，且**去掉 `append_list`**；显式 `video.gop` 保留，`copy` 只加 `init_time` |

**生命周期 / 质量 / 预览 / 存储**

| 字段 | 默认 | 说明 |
|---|---|---|
| `lifecycle.nightlyRestart` | `true`（T4-95 规划；0.6.3 为 `restartInterval` off） | 全局夜间通用重启默认开启；显式关闭的频道保持关闭 |
| `lifecycle.nightlyRestartAt` / `nightlyRestartSpread` | `04:00` / `30m` | 服务器本地时区 HH:MM；错峰窗口 0–120m，按频道稳定偏移分布，避免同时重启 |
| `lifecycle.restartMode`（频道级） | `inherit` | `inherit`/`off`/`interval`；`interval` 用 `#lifecycle.restartInterval`（1–24h，默认 6h）与 `#lifecycle.restartJitter`（默认继承全局 5m）；适用于需要每几小时重启的少数频道 |
| `lifecycle.restartInterval` / `restartJitter` | `off` / `5m`（0.6.3 现状；兼容保留） | 兼容读：显式非 off（全局/频道）→ 固定间隔模式（夜间重启不叠加）；显式 off 的频道保持关闭；未显式设置按新默认夜间重启 |
| `quality.enabled` | `false`（按频道可选） | 深度质量检查；额外读取日志/切片，默认关 |
| `quality.interval` / `sampleDuration` | `300s` / `10s` | 频率与单次采样时长 |
| `quality.checks[]` | `streams,timestamps,continuity,decode`（0.6.3）→ 新增可选 `segment_size`、`log`（T4-96 规划） | 检查项；`segment_size`=切片大小变化（相对基线 warn 20%/bad 40% 可配）；`log`=日志丢包/损坏（建议开启完整输出，否则提示检测可能不完整） |
| `quality.action` / `quality.restartCooldown` | `alert` / `30m`（T4-96 规划） | `alert`=仅告警（默认）；`restart`=连续 2 次 warn 或 bad 且距上次质量重启≥冷却 → 滚动重启（事件 `restart.quality`，不计失败、不改配置）；仅显式选择时生效 |
| `preview.enabled` / `interval` | `false` / `60s` | 预览图生成；**1.0.5（实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））**：高级配置「预览图」分组可编辑，启用需至少一个 HLS 输出；简单/快速配置不显示 |
| `preview.retention` / `size` / `format` | `6h` / `320x180` / `jpg` | 保留与格式；**0.6.2 已发布：`preview.retention` 真正清理过期图片**（off/0 关闭，雪碧图每扩展名保留最新一份）；**B 批已发布（0.7.0，`2fef0f9`）**：显式落 tmpfs 时 retention 必须 ≤30m 或 off/0（off/0 合法，仅 >30m 越限 422 `preview.retention.too_long_for_tmpfs`）；tmpfs 预览随 15s sweep、磁盘 300s；`tasks.preview_dir` 定位；**1.0.5（实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））**：保留期独立（不合并 HLS 窗口），与 HLS 共用清理周期；手动清理、生命周期清理与共享目录保护见 §6.2.5 |
| `preview.path` | 空（自动） | 可选绝对路径，不得为文件系统根（`/`、盘符根、UNC 根）、不含 `..`；留空按现有规则解析：内存盘输出 `<paths.media>/preview/<channel_id>`，否则 HLS 输出目录 `preview/`（旧只读回落）；显式内存盘目录 retention ≤30m 或 off/0 均合法；共用解析目录不清理；管理员信任路径，不强制限制在 media 根内；1.0.5 分组可编辑 |
| `storage.type` / `maxBytes` / `maxAge` | `disk` / `0` / `0` | **0.6.2 已发布**：tmpfs 必须设置配额（`maxBytes>0`，否则 422）；`maxAge` off/0 关闭。**B 批已发布（0.7.0，`2fef0f9`）**：新配置用输出级 `outputs[].storage`（默认 `memory` 推荐）；频道级 `storage.type=tmpfs` 兼容映射 memory，沿用 0.6.2 目录与校验、不强制探测/80%；`storage.maxBytes` 内存输出必填且 ≤ 可用×80% |
| `storage.root` | 派生 `<media>/<channelId>` | **0.6.2 已发布** 新增，可显式指定；**B 批已发布（0.7.0，`2fef0f9`）**：`memory` 默认 `<mount>/<serviceRoot>/<channelId>`；新磁盘输出默认 `<media>/hls/<channelId>`（旧空 path 保持 `<media>/<channelId>` 不迁移） |
| `storage.hotInterval` | `5s` | tmpfs/配额热检查（80/90/95 与准入见 3.x 存储保护；**不检查 inode**） |
| `storage.tmpfs.serviceRoot` / `preferMount` | `streaming2026/live-transcoder` / 空 | **B 批已发布（0.7.0，`2fef0f9`）**：服务专属子目录名与首选挂载点；自动探测 `/proc/mounts` 的 tmpfs（`/dev/shm` 优先），`statfs` 魔数复核；**本轮仅 config/env（`TVA_TMPFS_SERVICE_ROOT`/`TVA_TMPFS_PREFER_MOUNT`）可改，运行设置页编辑未实现** |
| `storage.memorySweepSeconds` / `storage.memoryHotInterval` | `15s` / `1s` | **B 批已发布（0.7.0，`2fef0f9`）**：含 `memory` 输出的频道清理间隔（5–60，不可关）与热检查间隔（1–5）；磁盘频道仍 300s/5s；**本轮仅 config/env 可改，运行设置页编辑未实现** |

**执行 / 资源 / 产物**

| 字段 | 默认 | 说明 |
|---|---|---|
| `outputs[].alias` | 空 | HLS 软链别名 |
| `outputs[].storage.mode` / `mount` / `root` | 新配置 `memory`（有推荐 tmpfs 时）/ 自动 / 派生；旧配置 `disk` | **B 批已发布（0.7.0，`2fef0f9`，见 2.7.12）**：HLS/DASH 输出存储；内存盘推荐默认；旧配置缺省 `disk` 不静默迁移；memory 要求 `maxBytes>0` 且 ≤ 可用×80%；422 `storage.tmpfs.insufficient/.unavailable/.invalid` |
| `outputs[].deleteThreshold` | `3`（**B 批已实现：memory 输出默认 1**） | **0.6.2 已发布**（`fe53b04`）：`-hls_delete_threshold` 的条数，范围 1–100；**0 会被拒**；保留窗口 ≈ `list + threshold`；**B 批（`2fef0f9`）** 内存默认 1、磁盘 3 |
| `outputs[].container` | `inherit` | mpegts/fmp4/flv/mp4/mkv |
| `hwaccel.decode` / `tonemap` | false / off | 硬解、HDR→SDR |
| `restart.backoff` | `exponential` | fixed/exponential |
| `restart.initialDelay` / `maxAttempts` | 2s / 5 | |
| `restart.circuitOpen` | 900s | |
| `health.stallTimeout` / `failureThreshold` | 30s / 3 | 开 failover 建议 5–10s |
| `health.quality.warnFactor` / `badFactor` / `criticalFactor` | 1.0 / 2.0 / 3.0 | HLS/DASH 相对切片时长的倍数阈值 |
| `health.quality.absolute` | 10s / 30s | 文件/推流的绝对阈值（warn/bad） |
| `health.quality.recoverBelow` | 2.25 / 1.5 / 0.8 | 逐级恢复下界（critical→bad / bad→warn / warn→ok） |
| `health.quality.upgradeAfter` / `recoverAfter` | 3 / 2 | 连续 N 次升级/恢复 |
| `health.aggregate.windows` / `retention` | `1m,1h` / `7d,90d` | 长期历史桶与保留 |
| `log.ffmpegLevel` | 0.6.3 `warning`；**T4-77 已发布（0.7.0，`e1b1411`）默认 `info`** | 全局：`error/warning/info/verbose/debug/trace`（`trace` 最高程度）；频道级 `#log.ffmpegLevel`：`inherit` 或具体级别 |
| `log.fullOutput` | 0.6.3 无此开关；**T4-77 已发布（0.7.0，`e1b1411`）默认 `true`** | 全局 `log_ffmpeg_full` / 频道级 `#log.fullOutput`（`inherit`/`true`/`false`）；`true`=原始 stdout/stderr 全量保存、不截断不抽样、不传 `-hide_banner`/`-nostats`；`false`=普通实例日志（允许裁剪，不保证完整） |
| `log.incidentHeadLines` / `incidentTailLines` | 50 / 200 | 故障快照首尾行数；单条 ≤64KB |
| `log.incidentKeep` | 50 条 / 30d | 每频道快照保留 |
| `failover.failbackSuppress` / `probeTimeout` / `rwTimeout` | 600s / 1s / 5s | |
| `resources.cpuWeight` / `memoryLimit` / `maxProcesses` / `nice` | 100 / 0 / 0 / 0 | |
| `resources.priority` / `schedule.concurrency` / `schedule.onDemand` | 50 / 0 / false | |
| `artifacts.output.dir` / `temp.dir` | 频道目录 / 空 | |
| `cleanup.mode` / `retention` | `on_stop` / 7200s | |
| `artifacts.thumbnail` / `thumbnailAt` / `sprite` | true / 10s / false | BATCH |
| `watermark.items[]` | `[]` | 图片/文字水印项，见 2.7.8 |
| `overlay.watermark` | 空 | deprecated；不再支持，校验报错并提示迁移到编码参数 |
| `tools.ffmpeg` / `tools.ffprobe` | `/usr/bin/...` | 核心工具路径，见 2.6.1 |
| `tools.tcpdump` / `tools.tshark` / `tools.ip` | 系统默认 / 空 | 抓包、解析、网卡路由工具 |
| `inputs[].streams[]` | `[]` | PID 选择（见 2.11）；空表示自动选流 |
| `hooks[]` | `[]` | 运行期外挂脚本（见 4.6）；默认无 |

**校验错误结构**：`{field, message, suggestion?, line?}`；服务端返回字段级错误，UI 定位到输入框/行。

### 4.5 频道 ID（用于 URL，与频道名解耦）

**频道名规则（2026-12-24 用户要求；已实现（代码+单测）：服务端校验、表单规则提示与提交前校验、tvlist 文件名加载校验；真实运行/浏览器未验证）**：`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`——以字母或数字开头，仅允许字母、数字、点、下划线、短横线，最长 128 字符；**不支持中文、空格及其他符号**。新建、编辑、快速配置、高级配置、legacy 与 API 创建/保存统一校验，非法返回 422 `channel.invalid`；表单输入框下方提示允许字符，并在提交前校验。频道名会用作 tvlist 文件名与归档名、实例日志目录 `var/log/instances/<name>/`、管理路由 `/channels/<name>` 等路径；**凡以频道名生成路径、文件名或路由，都必须先通过同一校验**。**读取 `config/tvlist/*.tvlist` 时文件名同样受此规则约束**——不合规的手工/存量文件不得自动加载为频道或用于路径/路由，应给出明确错误并跳过（2026-12-24 已实现（代码+单测）；真实运行未验证）。对外发布 URL、输出目录仍一律使用 `channel_id`，不使用频道名。

每个频道保留独立、稳定、短小的 `channel_id`，用于 URL 与存储路径（频道名与 URL 解耦；频道名本身已受上述 ASCII 安全字符约束，不再允许中文/空格/符号）。

**格式**：`^[a-z0-9]{4,12}$`；目标长度约 8 位，**名称本身可读且唯一时允许短到 4 位**（如 `cctv1`、`demo`），最长 12 位；只允许小写字母与数字，禁止 `_`、`-`、点与中文。

**生成算法**（创建时在守护进程内执行，单写者保证唯一；实现见 `src/Kernel/ChannelId.php`）：

1. 取频道名，转小写；保留其中的 ASCII 字母与数字，截断到 12 位（如 `CCTV1-HD` → `cctv1hd`，`News-HD` → `newshd`）。
2. 若为空（历史遗留或异常来源）：用 `ch`。
3. 不足 4 位时补 `sha1(name)` 前几位，补到 4 位。
4. 冲突检查所有**在用与已归档**频道 ID；冲突时截短基串并追加 2 位 `sha1(name:i)` 摘要，重试直到唯一（最多 1000 次）。
5. 保留名 `admin/api/assets/legacy/live` 跳过；显式 `#id` 校验格式与保留名。

示例：`cctv1` → `cctv1`；`demo` → `demo`；`CCTV1-HD` → `cctv1hd`；历史遗留异常名派生为空时 `ch` + 摘要补到 4 位；`admin` → 追加摘要避让保留名。

**语义**：

- **不可变**：ID 生成后不随频道名修改；改名不改 URL。确有需要时只能显式“重新生成”，UI 二次确认并提示 URL 会变化，旧 ID 保留为历史（不复用）。
- `#id` 显式指定仅用于创建；必须符合格式且全局唯一，否则校验失败。
- 唯一性作用域：本机所有在用 + 已归档频道；删除频道不释放 ID，避免旧 URL 指向新频道。
- 保留名：`admin`、`api`、`assets`、`legacy`、`live`（以及配置的 live 前缀）不得作为频道 ID 或流名；生成器跳过并递增，显式 `#id` 校验拒绝。
- 迁移：历史频道没有 ID 时，首次 reconcile 生成并写回 tvlist，记事件 `channel.id.assigned`；重复执行幂等。
- 用途：发布 URL（`/live/<id>/`、独立端口 `/<id>/`）、默认输出目录建议 `media/<id>`、预览/巡检链接；管理 API 仍以频道名为准，返回体带 `id` 字段。

**校验与冲突**：`channel_id` 建唯一索引；生成/写入失败进入 `INVALID` 并给字段级错误，不静默回退到频道名。

**实现口径（B 档，2026-12-12，`254017b`，已验证）**：

- **占用集合**：`ChannelIdResolver::occupied()` = 状态库全部 `channel_id` + 仅 tvlist 存在、尚未落库的频道按名派生（按名排序）。这覆盖「tvlist 有、库里还没有」的窗口，避免重复 ID。
- **创建可指定、创建即落库**：`config.save` 接受 `channel_id`，创建时可显式指定或按名派生；创建成功**立即 `upsertChannel` 落库**，不再依赖 reconcile 回填（与上文「首次 reconcile 生成并写回」的旧口径不同，以创建即落库为准；reconcile 仍会对历史频道补齐）。
- **不可变**：状态库写入用 `COALESCE(NULLIF(channels.channel_id,''), excluded.channel_id)`，已有非空 ID 永不被覆盖；编辑时提交不同 ID → **422 `channel_id.immutable`**。
- **`#id` 仅作备注**：写入 tvlist 的 `#id` 供人工阅读，**解析器不回读**；频道 ID 的权威来源始终是状态库。创建时在计算 digest 之前注入 ID，保证响应 digest 与落盘一致。
- **错误码**（均 422 字段级、不静默回退）：`channel_id.invalid`（格式/为空）、`channel_id.reserved`（保留名）、`channel_id.taken`（重复）、`channel_id.immutable`（编辑改 ID）。
- **UI**：频道列表在频道名下方显示 `#<id> · 类型`；详情头部显示「频道 ID」与「发布地址 `/live/<id>/`」并各带复制；新建/编辑的频道名输入框下方提示「仅字母、数字、点、下划线、短横线，不支持中文和空格」，提交前校验；新建向导提供「频道 ID」输入 + 「重新生成」（`GET /api/v1/channels/id/suggest`，生成规则只在服务端），编辑态只读。
- **C 档未实现**：改名（`channel.rename`）、旧 ID 保留历史（不复用），留到 0.6.0 之后；在补齐前，「重新生成」入口不提供。

### 4.6 运行期钩子配置（hooks）

```text
#hooks.0.phase pre_start
#hooks.0.script /opt/streaming2026/live-transcoder/hooks/set-route.sh
#hooks.0.args.0 eth0
#hooks.0.args.1 239.1.1.1
#hooks.0.timeout 10s
#hooks.0.fatal true
```

| 字段 | 默认 | 说明 |
|---|---|---|
| `phase` | `pre_start` | `pre_start/post_start/pre_stop/post_stop` |
| `script` | 必填 | 脚本绝对路径，必须在 `hooks.dir`（默认 `config/hooks/`）内 |
| `args[]` | `[]` | argv 参数，逐个传递，不经 shell |
| `timeout` | `10s` | 超时终止脚本进程组 |
| `fatal` | `false` | true 时失败阻止启动 |

- 校验：脚本存在、可执行、root 属主、路径在允许目录内且无 symlink 逃逸；`args` 禁止换行与 shell 元字符注入用途（按 argv 传，不拼 shell）。
- 执行顺序：`prepare` → `pre_start` hooks → spawn ffmpeg；停止时 `pre_stop` hooks → 停止进程 → `post_stop` hooks。
- 钩子输出写实例日志；失败/超时写 `task_events`，fatal 失败同时触发日志快照（见 3.7）。
- 钩子随计划快照保存，变更触发该频道滚动重启。

---

## 5. 状态模型（SQLite）

```sql
PRAGMA journal_mode = WAL;

CREATE TABLE channels (
    name            TEXT PRIMARY KEY,
    channel_id      TEXT NOT NULL UNIQUE,   -- 小写字母+数字，4–12 位
    plugin_key      TEXT NOT NULL,
    config_digest   TEXT NOT NULL,
    enabled         INTEGER NOT NULL DEFAULT 1,
    last_parsed_at  INTEGER,
    last_error      TEXT
);

CREATE TABLE tasks (
    task_id         TEXT PRIMARY KEY,
    channel         TEXT NOT NULL,
    role            TEXT NOT NULL,
    desired_state   TEXT NOT NULL,   -- running|stopped|removed
    observed_state  TEXT NOT NULL,   -- pending|starting|running|degraded|failed|backoff|quarantined|stopped
    plan_digest     TEXT,
    singleton_key   TEXT,
    active_source_id TEXT,
    failover_count  INTEGER NOT NULL DEFAULT 0,
    source_down_since INTEGER,
    attempts        INTEGER NOT NULL DEFAULT 0,
    next_attempt_at INTEGER,
    queued_at       INTEGER,
    last_progress_at INTEGER,
    stall_since     INTEGER,
    next_restart_at INTEGER,
    quality_state   TEXT,           -- good|warn|bad|critical|unknown
    quality_metric  TEXT,           -- segment-lag/manifest-lag/growth-lag/progress-lag/artifact-lag/process
    quality_value   REAL,           -- 指标值（秒）
    quality_factor  REAL,           -- lag / segmentDuration
    quality_at      INTEGER,
    updated_at      INTEGER NOT NULL
);

CREATE TABLE task_runs (
    run_id          TEXT PRIMARY KEY,
    task_id         TEXT NOT NULL,
    attempt         INTEGER NOT NULL,
    pid             INTEGER,
    pgid            INTEGER,
    start_ticks     INTEGER,
    boot_id         TEXT,
    state           TEXT NOT NULL,
    started_at      INTEGER NOT NULL,
    ended_at        INTEGER,
    exit_code       INTEGER,
    exit_signal     INTEGER,
    argv_digest     TEXT,
    argv            TEXT,             -- T4-77 已发布（0.7.0，e1b1411）：本次运行渲染后的最终 argv，JSON 数组；返回前脱敏；同目录写 <日志文件>.cmd
    exit_reason     TEXT,             -- T4-77 已实现：本次退出原因码（如 task.exited/spawn.failed/preflight.failed/task.stopped），缺失时关联 task_events
    log_path        TEXT,             -- 本次实例日志文件（服务器位置；高级模式「运行输出」诊断视图/接口返回）
    log_level       TEXT,             -- T4-77 已实现：本次运行实际使用的日志级别（error..trace）
    log_full        INTEGER           -- T4-77 已实现：本次运行是否完整输出（1/0）
);

-- 规划（未实现，T4-92）：外部进程当前快照（仅当前状态，每核验周期刷新，见 3.17）
CREATE TABLE runtime_processes (
    key             TEXT PRIMARY KEY, -- channel|kind|role|run_id/expect_key
    channel         TEXT,
    kind            TEXT NOT NULL,    -- transcode|preview|sprite|quality|probe|capture|hook|other
    role            TEXT,
    expected        INTEGER NOT NULL DEFAULT 0,
    state           TEXT NOT NULL,    -- running|missing|unexpected|transient
    pid             INTEGER,
    pgid            INTEGER,
    start_ticks     INTEGER,
    boot_id         TEXT,
    argv            TEXT,             -- 脱敏后的命令
    started_at      INTEGER,
    last_seen_at    INTEGER,
    reason          TEXT,
    run_id          TEXT,
    log_path        TEXT,
    updated_at      INTEGER NOT NULL
);

CREATE TABLE task_events (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    task_id         TEXT,
    channel         TEXT NOT NULL,
    kind            TEXT NOT NULL,
    from_state      TEXT,
    to_state        TEXT,
    reason          TEXT,
    detail          TEXT,
    at              INTEGER NOT NULL
);

CREATE TABLE control_audit (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id      TEXT NOT NULL,
    actor           TEXT NOT NULL,
    action          TEXT NOT NULL,
    channel         TEXT,
    result          TEXT NOT NULL,   -- ok|error
    code            TEXT,
    detail          TEXT,
    at              INTEGER NOT NULL
);

CREATE UNIQUE INDEX idx_control_request ON control_audit(request_id);
CREATE INDEX idx_control_at ON control_audit(at);

CREATE TABLE source_pool (
    channel         TEXT NOT NULL,
    source_id       TEXT NOT NULL,
    ordinal         INTEGER NOT NULL,
    protocol        TEXT NOT NULL,
    url             TEXT NOT NULL,
    priority        INTEGER NOT NULL DEFAULT 100,
    state           TEXT NOT NULL DEFAULT 'UNKNOWN',
    failures        INTEGER NOT NULL DEFAULT 0,
    last_probe_at   INTEGER,
    last_ok_at      INTEGER,
    last_error      TEXT,
    probe_ms        INTEGER,
    next_probe_at   INTEGER,
    suppress_until  INTEGER,
    switched_away_at INTEGER,
    updated_at      INTEGER NOT NULL,
    PRIMARY KEY (channel, source_id)
);

CREATE TABLE supervisor_lease (
    id              INTEGER PRIMARY KEY CHECK (id = 1),
    owner           TEXT NOT NULL,
    pid             INTEGER NOT NULL,
    acquired_at     INTEGER NOT NULL,
    updated_at      INTEGER NOT NULL,
    expires_at      INTEGER NOT NULL,
    fencing_token   INTEGER NOT NULL
);

CREATE TABLE plan_snapshots (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    digest          TEXT NOT NULL,
    plan_json       TEXT NOT NULL,
    created_at      INTEGER NOT NULL
);

CREATE TABLE stream_health_samples (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    output          TEXT,
    at              INTEGER NOT NULL,
    stall_ms        INTEGER NOT NULL,
    state           TEXT,
    bitrate_kbps    INTEGER,
    progress_bytes  INTEGER,
    metric          TEXT,           -- segment-lag/manifest-lag/growth-lag/progress-lag/artifact-lag
    value           REAL,           -- 指标值（如 lag 秒）
    threshold       REAL,           -- 触发阈值
    factor          REAL            -- 相对倍数（lag / segmentDuration）
);
CREATE INDEX idx_health_channel_at ON stream_health_samples(channel, at);

CREATE TABLE quality_samples (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    output          TEXT,
    at              INTEGER NOT NULL,
    ok              INTEGER NOT NULL,
    checks_json     TEXT NOT NULL,
    detail          TEXT
);
CREATE INDEX idx_quality_channel_at ON quality_samples(channel, at);

CREATE TABLE health_aggregates (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    channel       TEXT NOT NULL,
    output        TEXT,
    metric        TEXT NOT NULL,
    bucket        TEXT NOT NULL,   -- 1m|1h
    bucket_at     INTEGER NOT NULL,
    vmin          REAL,
    vmax          REAL,
    vavg          REAL,
    factor_max    REAL,
    good_count    INTEGER NOT NULL DEFAULT 0,
    warn_count    INTEGER NOT NULL DEFAULT 0,
    bad_count     INTEGER NOT NULL DEFAULT 0,
    critical_count INTEGER NOT NULL DEFAULT 0,
    sample_count  INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX idx_health_agg ON health_aggregates(channel, output, metric, bucket, bucket_at);

CREATE TABLE incident_logs (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    channel       TEXT NOT NULL,
    task_id       TEXT,
    run_id        TEXT,
    role          TEXT,
    reason        TEXT NOT NULL,   -- task.exited/spawn_failed/quarantined/quality.critical/source.switch_failed
    exit_code     INTEGER,
    exit_signal   INTEGER,
    log_path      TEXT,
    head          TEXT,            -- 首部 N 行
    tail          TEXT,            -- 尾部 M 行
    truncated     INTEGER NOT NULL DEFAULT 0,
    at            INTEGER NOT NULL
);
CREATE INDEX idx_incident_channel_at ON incident_logs(channel, at);
```

原则：状态库是权威；日志、进程、状态三者可对账。

---

## 6. 接口

### 6.1 CLI

```bash
tvatask plugin:list
tvatask lint
tvatask capabilities [--json] [--refresh]
tvatask plan <channel> [--json]
tvatask metrics [--json]
tvatask alerts [--json]
tvatask alert:test <rule> [--target=…]
tvatask start <channel>
tvatask stop <channel>
tvatask restart <channel>
tvatask status [channel] [--json]
tvatask channel:create|update|delete|duplicate   # duplicate 未实现，仅规划
tvatask source:switch|disable|recover <channel> <source_id>
tvatask profile:list|show|create|switch
tvatask watermark:list|upload|delete
tvatask publish:list|apply|remove
tvatask logs <channel> [--tail=100]
tvatask health <channel> [--window=24h]
tvatask preview:list <channel>
tvatask quality:check <channel>
tvatask reconcile [--once]
tvatask doctor
transcoderd run [--interval=1000]
```

### 6.2 HTTP API（最小集）

> 2026-12-08：管理 API 统一前缀 `/admin/api/v1`；下文路径省略 `/admin` 前缀，仅示意资源。根路径与 `/live` 只放媒体，不放管理 API。**2026-12-30（BL-10）**：对外文档与集成以 **`/admin/api/v1`** 为准；旧 `/api/v1`（含省略 `/admin` 前缀地址）继续作为兼容别名，同一鉴权与访问控制；不再新增不带 `/admin` 前缀的对外文档写法。

| 方法 | 路径 | 作用 |
|---|---|---|
| GET | `/api/v1/health` | supervisor/租约/schema 版本/任务计数 |
| GET | `/api/v1/overview` | 总览聚合：状态分布、进程数、异常频道、最近事件、GPU 摘要 |
| GET | `/api/v1/host/metrics?range=5m\|30m\|1h\|6h\|24h` | **2026-12-28 用户要求；实现中/未验证**：总览主机资源历史序列（CPU/内存/网络/GPU），只读、沿用登录/Token 鉴权；服务端降采样每序列 ≤720 点，返回 `sampling`/`series`/`stats`，见 §7.8 |
| GET | `/api/v1/schema/{driver}` | Schema 元数据（分组/类型/枚举/默认/advanced） |
| GET | `/api/v1/drivers` | 可用驱动列表 |
| GET | `/api/v1/channels` | 频道与任务状态（**已发布（0.7.0），`a245f77`**：含 `description`，T4-85）；**2026-12-30 BL-10（已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：不带 `view` 保持现有完整响应兼容；`view=summary` 提供稳定只读投影与分页筛选（见 §6.2.1）；API Key（`channels:read`）访问时固定 summary 投影 |
| GET | `/api/v1/channels/{name}` | 详情、源池、最近事件、runs（**已发布（0.7.0），`a245f77`**：含 `description`，T4-85） |
| GET | `/api/v1/channels/{name}/config` | tvlist 规范化值 + digest + mtime |
| GET | `/api/v1/channels/{name}/plan` | 任务计划（argv/产物/策略） |
| GET | `/api/v1/channels/{name}/playlist` | master 地址与摘要 |
| GET | `/api/v1/channels/{name}/health` | stall/码率/状态 24 小时曲线（`window=24h`） |
| GET | `/api/v1/channels/{name}/quality` | 深度质量检查结果与最近样本 |
| GET | `/api/v1/channels/{name}/previews` | 预览图列表（时间、尺寸、URL） |
| POST | `/api/v1/channels/{name}/actions/quality-check` | 手动触发一次质量检查 |
| GET | `/api/v1/channels/{name}/runs` | 实例列表（**已发布（0.7.0），`e1b1411`，T4-77**：安全摘要 + `has_argv`/`exit_reason`/`log_available`/`log_bytes`/`log_level`/`log_full`/`retention`） |
| GET | `/api/v1/channels/{name}/runs/{run_id}` | 单次运行详情（**已发布（0.7.0），`e1b1411`，T4-77**）：脱敏后完整 argv、退出原因、日志元数据（总字节/行数/可用性/运行中、级别、是否完整输出、服务器日志文件路径与 `.cmd` 位置） |
| GET | `/api/v1/channels/{name}/runs/{run_id}/log?offset=&limit=` | 完整输出分块读取（**已发布（0.7.0），`e1b1411`，T4-77**）；`download=1` 下载，均走脱敏 |
| GET | `/api/v1/channels/{name}/exit-summary` | 最近一次异常退出摘要（**已发布（0.7.0），`e1b1411`，T4-77**）；正常停止返回空 |
| POST | `/api/v1/channels` | 新建（**2026-12-28 起默认启用并自动启动；显式停用不自动启动**）；**已发布（0.7.0），`a245f77`（T4-85）**：支持快速载荷（`name` 必填；`channel_id?`、`inputs[0].url`、`profile?`、`description?`，其余取默认） |
| PATCH | `/api/v1/channels/{name}/basic` | **已发布（0.7.0），`a245f77`（T4-85）**：快速编辑基础字段（`inputUrl`/`profile`/`description`，带 `if_digest`）；只改基础字段、其余配置原样保留，返回新 `digest` |
| PUT | `/api/v1/channels/{name}` | 编辑；必须带 `if_digest`，冲突返回 409 |
| DELETE | `/api/v1/channels/{name}` | 停全部实例 → 确认无存活 → 归档 tvlist → 清内存盘输出目录与源池；有实例未停稳返回 409 `config.delete_busy`（2026-12-24 已实现（代码+单测）） |
| POST | `/api/v1/channels/{name}/actions/enable\|disable\|restart\|duplicate` | 控制动作（**`duplicate` 未实现，仅规划**） |
| GET | `/api/v1/channels/{name}/logs` | 日志尾部（完整输出见 `runs/{run_id}/log` 与高级模式「运行输出」，规划未实现） |
| GET | `/api/v1/channels/{name}/processes` | **规划（未实现，T4-92）**：频道当前外部进程与应有/实际对照（`expected/running/missing/unexpected/transient`、PID/PGID/启动时间/脱敏命令/原因/run_id、按计划不运行原因）；见 §3.17 |
| GET | `/api/v1/events` | 全局事件（支持 type/channel/since） |
| GET/POST | `/api/v1/profiles` | 编码参数列表/新建 |
| GET/POST | `/api/v1/profiles/{name}/versions` | 版本列表/新增版本 |
| DELETE | `/api/v1/profiles/{name}/versions/{n}` | 被引用则 409 |
| GET/POST | `/api/v1/publish` | 服务访问入口 |
| GET/PUT | `/api/v1/publish/settings` | **已验证（真实站点，W105，2026-12-20，`bd4481e`；提交 `b373412`/`d6814de`）**：服务访问缺省路径/存储根/额外前缀（`defaultPath`、`root`、`storage`、`aliases[]`）；GET 带 `channelId` 返回各前缀示例 URL；PUT 校验/规范化，`preview:true` 预演，返回受影响频道新旧 URL（`changeKind: follow|custom`），带 `if_digest`；**2026-12-28 用户要求；实现中/未验证**：字段改为 `protocol`（http\|https\|both，默认 both；旧 allow/redirect/https_only 读取映射兼容）、`access.stream`/`access.admin`（`{allow:[],deny:[]}` IP/CIDR）与 `viewRoot`；**移除 `tls`、`port`/专用流端口配置**；返回视图/访问控制摘要与生效状态 |
| POST | `/api/v1/publish/apply` | **已验证（真实站点，W105，2026-12-20，`bd4481e`）**：应用并发布当前映射（专用端口片段同步/移除；validate→restart→selftest→rollback）；含 W104 修复（R1/R2/R3/P1-4a/P1-4b/P1-5/P2-6） |
| POST | `/api/v1/publish/path-check` | **已验证（真实站点，W105，2026-12-20，`bd4481e`；提交 `6726dbf`/`d6814de`）**：输出目录实时校验：follow 返回推导目录；custom 校验绝对路径/`..`/保留名/符号链接链，422 `publish.invalid`，返回归属/类型/URL 与派生配额 |
| GET | `/api/v1/system/capabilities` | 编码器/GPU 三态与探测时间 |
| GET | `/api/v1/system/tmpfs` | **已发布（0.7.0），`2fef0f9`（T4-80）**：系统 tmpfs 探测列表（挂载点/总容量/可用/可写/推荐）、`default`/`serviceRoot`/`sweep`/`hot`、serviceRoot 初始化状态与频道目录占用 |
| POST | `/api/v1/system/tmpfs/prepare` | **已发布（0.7.0），`2fef0f9`（T4-80）**：初始化/重建 serviceRoot（body `mount` 可选；幂等；仅管理员）；返回各挂载点服务目录状态 |
| POST | `/api/v1/system/tmpfs/cleanup` | **已发布（0.7.0），`2fef0f9`**：清理未引用的服务目录（系统页「清理未引用目录」按钮；仅管理员）；返回清理结果 |
| GET | `/api/v1/system/processes?status=missing\|unexpected\|all` | **规划（未实现，T4-92）**：全部频道外部进程总览（应运行/运行/应有未运行/意外残留/按需短进程计数 + 列表，缺失/残留筛选）；快照过期或守护进程离线时标 `stale`/无法核验；见 §3.17 |
| GET | `/api/v1/openapi.json` | **2026-12-30 BL-10（已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：OpenAPI 3.0.3 JSON 文档（见 §6.2.3）；**公开只读**（无需登录/凭据），不含密钥/真实域名/内部信息 |
| GET/POST | `/api/v1/system/api-keys` | **2026-12-30 BL-10（已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：列出/创建 API Key；仅管理员会话 + CSRF；创建明文仅返回一次（见 §6.2.2） |
| POST | `/api/v1/system/api-keys/{id}/rotate\|revoke` | **2026-12-30 BL-10（已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：轮换（旧立即失效）或吊销；仅管理员会话 + CSRF |
| DELETE | `/api/v1/system/api-keys/{id}` | **2026-12-30 BL-10（已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：删除 Key 记录（仅管理员会话 + CSRF；管理页 1.0.3 默认仅对已吊销/已过期记录暴露，需二次确认） |
| GET/HEAD | `/api/v1/channels/{name}/preview/{file}` | **2026-12-31 用户要求（已实现（代码+单测）；QA 复测通过（1405 passed / 11 failed 环境/时序项；预览断言 24 条 PASS）；已发布（commit `cf462d8c`、tag `v1.0.4`）并已部署测试系统（1.0.4，验收 PASS）；登录后真实浏览器播放待验收）**：管理面只读预览流代理（playlist/master/variant/切片/init；管理员会话+管理 ACL；未登录 401、兼容令牌/API Key 403；见 §6.2.4） |
| GET/HEAD | `/api/v1/channels/{name}/preview-image/{file}` | **2026-12-31 用户要求（已实现（代码+单测）；QA 复测通过（1405 passed / 11 failed 环境/时序项；预览断言 24 条 PASS）；已发布（commit `cf462d8c`、tag `v1.0.4`）并已部署测试系统（1.0.4，验收 PASS）；登录后真实浏览器播放待验收）**：管理面只读预览图代理（jpg/jpeg/png/webp；管理员会话+管理 ACL；未登录 401、兼容令牌/API Key 403；见 §6.2.4） |
| POST | `/api/v1/channels/{name}/previews/cleanup` | **2027-01-01 用户确认（1.0.5，实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））**：按 `preview.retention` 清理该频道过期预览图；仅管理员会话 + CSRF，未登录 401、有效 API Key/legacy token 403、管理 ACL 生效；`off/0` 返回 `deleted=0`、`reason=retention_off` 并提示（不删除）；无目录返回 `deleted=0`、`reason=no_dir`；共享目录返回 409 `preview.dir_shared`；成功返回 `deleted`/`bytes`/`retention`/`reason` 等结果（旧 `/api/v1` 兼容；见 §6.2.5） |
| GET | `/api/v1/channels/{name}/service-summary` | **已发布（0.7.0），`a245f77`（T4-90）**：详情基本视图汇总（状态、切片情况、缓存大小、更新情况） |
| GET | `/api/v1/channels/{name}/update-history?limit=&since=&kind=` | **已发布（0.7.0），`a245f77`（T4-90）**：更新历史记录分页/筛选（保留 24h/500 条） |

#### 6.2.1 频道列表对外只读投影与分页（2026-12-30，BL-10；已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项），待部署验证）

- **基路径**：对外文档与集成以 `/admin/api/v1` 为准；旧 `/api/v1` 为兼容别名（同一鉴权、同一响应与访问控制），不新增不带 `/admin` 前缀的文档写法。
- **兼容**：现有 `GET /admin/api/v1/channels` 不带 `view` 时保持当前完整响应（管理员会话/兼容令牌）；`view=summary` 为稳定对外投影。
- **查询参数（`view=summary` 时生效）**：
  - `view=summary`：启用稳定摘要投影；其他 `view` 值返回 422（`channels.invalid_query`）。参数大小写与空白按实现规范处理（`view` 小写、`state` 大写、`publish` 小写）。
  - `limit`：默认 **50**，范围 **1–200**；`offset`：默认 0，须为非负整数（实现上限 1,000,000,000）；非法返回 422 `channels.invalid_query`。
  - `q`：按 `name`/`channel_id`/`description` 做大小写不敏感子串过滤（可选）。
  - `state`：按 `observed_state` 过滤；合法值 `RUNNING`/`STARTING`/`DEGRADED`/`PENDING`/`FAILED`/`QUARANTINED`/`ORPHANED`/`BACKOFF`/`STOPPED`/`IDLE`/`PAUSED`（大小写不敏感，非法值 422）。
  - `publish`：按 `publish.status` 过滤（`published|unpublished|publishing|error`，非法值 422）。
  - 排序固定按 `name` 升序（`strcmp` 稳定），保证分页结果可重复；空字符串按未传处理。
- **响应**：`{"ok":true,"data":{"channels":[...],"total":N,"limit":50,"offset":0}}`；`total` 为过滤后总数（分页前）；`channels` 为切片后的当前页。
- **summary 频道对象字段**（固定字段，不包含 argv/路径/日志/事件原文/凭据/内部诊断/管理台全量字段）：

| 字段 | 类型 | 说明 |
|---|---|---|
| `name` | string | 频道名（现有频道名规则） |
| `channel_id` | string | 最终频道 ID（用于发布 URL/输出目录，与频道名解耦） |
| `description` | string | 描述，可为空串 |
| `enabled` | boolean | 配置启用状态 |
| `desired_state` | string | 期望状态：`on` 或 `off` |
| `observed_state` | string | 运行时观测状态：`RUNNING`/`STARTING`/`DEGRADED`/`PENDING`/`FAILED`/`QUARANTINED`/`ORPHANED`/`BACKOFF`/`STOPPED`/`IDLE`/`PAUSED`（与运行时枚举及 OpenAPI 一致） |
| `publish` | object | `{status, url, urls}`：`status` 为 `published|unpublished|publishing|error`（无发布信息默认 `unpublished`）；`url` 为主发布地址（无发布地址为空串 `""`；有 `urls` 时取首个）；`urls` 为字符串数组（可空）；不含错误诊断原文 |
| `updated_at` | string\|null | ISO 8601 UTC（秒精度，如 `2026-12-30T14:00:00Z`）；无时间戳为 `null` |

- **API Key 强制 summary**：持有 `channels:read` 的 API Key 访问 `GET /admin/api/v1/channels` 时，即使未带 `view=summary` 也按 summary 语义返回并支持上述筛选/分页，避免向 Key 暴露管理台全量字段；管理员会话/兼容令牌不带 `view` 保持原完整响应，带 `view=summary` 同样返回 summary 与分页。

#### 6.2.2 API Key 认证、权限与管理（2026-12-30，BL-10；已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项），待部署验证）

- **认证方式**：`Authorization: Bearer <credential>`（兼容旧 `X-API-Token` 头）；credential 可为多 Key 的 API Key、旧全局 API 令牌（兼容令牌）、或管理台登录会话 Cookie（写操作需 `X-CSRF-Token` 或 `_csrf`，缺失 403）。API Key 与登录口令、CSRF、管理台会话分离；`/health` 与 `/openapi.json` 公开只读。
- **Scope（首批）**：JSON 字段为 `scopes` 数组，仅支持 `["channels:read"]`（界面显示“频道只读”）。权限矩阵：
  - 允许：`GET /admin/api/v1/channels`（强制 summary 投影，支持筛选/分页）。
  - 拒绝：其他 `/admin/api/v1/**`（含频道详情、配置、日志、事件、写操作、`system/api-keys` 等）返回 **403 `forbidden`**；管理台页面（含 `/system/api`）不向 API Key 开放。
  - **API Key 不支持写操作**；写接口仍仅管理员会话（+ CSRF）或按既有兼容规则由旧令牌调用，不授予 API Key。
- **Key 生命周期**：
  - 创建：名称（trim 后 1–60 字符，禁止控制字符 `\x00-\x1f`/`\x7f`；名称用于辨识，不强制唯一）、`scopes` 数组（缺省 `["channels:read"]`，其他 scope 返回 422）、可选有效期（`expires_in_days` 1–3650 天，或 `expires_at` Unix 秒且须晚于当前时间且不超过 3650 天；未提供为永不过期）；默认最多 **50 个有效（active）Key**（未吊销且未过期；已吊销/已过期记录保留显示、不占额度）；超限 422 `apikey.limit`。
  - 明文仅创建（及轮换）响应返回一次（响应字段 `key`）；之后仅展示 Key ID（8 位十六进制 `[a-f0-9]{8}`）与展示用前缀（`tva_` 开头，掩码展示），不提供再次查看；不写日志、审计、错误消息、诊断或导出文件。
  - 轮换：同一 Key ID 换新密钥，**旧 Key 立即失效**，新明文仅显示一次；可重新指定有效期；**未显式提供正的 `expires_in_days`（>0）或 `expires_at` 时保留原 `expires_at`（原无过期仍无过期；不得静默清除或延长）；原 Key 已过期时必须提供新有效期，否则 422 `apikey.expiry_invalid`**；已吊销 Key 轮换返回 409 `apikey.revoked`；轮换动作二次确认。**管理页轮换流程**：确认框后弹出可选的有效期天数输入（1–3650 的整数）；留空提交时不带 `expires_in_days`、保留原 `expires_at`；填写正整数则以 `expires_in_days` 提交并更新有效期；**已过期 Key 留空会得到 422 `apikey.expiry_invalid`，填写新天数即可成功轮换**；轮换若会使有效 Key 超过 50 个返回 422 `apikey.limit`（QA 修正）。
  - 吊销：立即失效且不可恢复；记录保留显示为“已吊销”（`status=revoked`）；吊销动作二次确认。
  - 过期：到有效期后自动失效（`status=expired`，401）；不自动删除记录。
  - 删除记录：`DELETE /api/v1/system/api-keys/{id}` 可删除 Key 记录（API 允许删除任意记录；管理页仅对已过期/已吊销记录显示「删除记录」并二次确认，有效 Key 不显示）；删除后 404。
  - 存储：仅存 Key 哈希等不可逆校验材料、展示前缀与 ID，不存明文；哈希算法等实现细节不在文档暴露；认证成功时更新“最近使用时间”；每次认证失败不泄露 Key 是否存在。
- **审计**：Key 管理动作（创建、轮换、吊销、删除记录，`apikey.*`）记录操作者/来源/Key ID/名称/动作/时间，**不含密钥明文**；使用情况只更新“最近使用时间”（不逐请求写审计以免膨胀）。**认证失败（401/403）当前不写审计/事件**，属审计功能缺口，列为后续优化（见 CHANGELOG Known limitations）；不得在文档/界面宣称认证失败已审计。
- **鉴权结果**：缺失/格式错误/未知/已吊销/已过期统一返回 **401 `unauthorized`**（不区分原因，防枚举）；有效凭据但 scope 不足返回 **403 `forbidden`**；CSRF 失败返回 **403 `csrf_invalid`**；错误响应不暴露资源内容或 Key 是否存在。
- **管理接口鉴权**：Key 管理只接受管理员会话 + CSRF；**有效 API Key 访问 Key 管理接口返回 403 `forbidden`**（QA 修正），兼容令牌访问同样 403 `forbidden`；**未登录/无效或过期凭据返回 401 `unauthorized`**；没有 CSRF 的写请求 403 `csrf_invalid`。
- **兼容令牌**：旧 `TVA_API_TOKEN` / `var/state/api-token.txt` 全局单令牌继续有效，在 `/system/api` 与系统页标为“兼容令牌”；现有 `POST /admin/api/v1/system/token/rotate` 保留；兼容令牌不进入多 Key 列表（列表返回 `legacy_token` 来源/标签信息），建议保持可轮换并在后续版本引导迁移。
- **访问控制**：18100（HTTP）与 18443（HTTPS）两管理端口均提供 API；API 路径受管理访问控制（`publish.access.admin`）与前述鉴权约束，IP 被拒时由站点层返回 403，API Key 不绕过 ACL；`/health` 与本机回环豁免沿用既有规则。
- **管理接口（设计，路径省略 `/admin` 前缀，与 6.2 约定一致；实际路由 `/admin/api/v1/...`，旧 `/api/v1/...` 兼容）**：
  - `GET /api/v1/system/api-keys`：返回 `api_keys[]`（`id`、`name`、`prefix`、`scopes[]`、`status`=active|expired|revoked、`created_at`/`expires_at`/`last_used_at`/`revoked_at`（ISO 8601 UTC 或 null）、`created_by`）、`limit`（50）、`active`（当前有效数）、`legacy_token:{source,label}`；不含明文/哈希。
  - `POST /api/v1/system/api-keys`：body `name`、可选 `scopes`/`expires_in_days`/`expires_at`；成功返回一次性 `key`（明文）与 `api_key` 公共记录及提示；建议响应 `Cache-Control: no-store`。
  - `POST /api/v1/system/api-keys/{id}/rotate`：轮换（可带 `expires_in_days`/`expires_at`）；未带有效有效期时保留原 `expires_at`；已过期且未带新有效期返回 422 `apikey.expiry_invalid`；若轮换后有效 Key 数将超过 50 返回 422 `apikey.limit`；返回新 `key`（仅一次）与 `api_key`；已吊销 409 `apikey.revoked`。
  - `POST /api/v1/system/api-keys/{id}/revoke`：吊销并保留记录。
  - `DELETE /api/v1/system/api-keys/{id}`：删除记录。
  - 以上均仅管理员会话 + CSRF；校验错误码：`apikey.name_invalid`/`apikey.scope_invalid`/`apikey.expiry_invalid`/`apikey.limit`（422）、`apikey.not_found`（404）、`apikey.revoked`（409）、`forbidden`/`csrf_invalid`（403）、`unauthorized`（401）。

#### 6.2.3 API 文档与 OpenAPI（2026-12-30，BL-10；已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项），待部署验证）

- **管理台文档页**：`/system/api` 的「API 文档」标签（见 03 §5.8.3），仅管理员会话可见；中文文档，内容至少包括：API 基路径（`/admin/api/v1` 为准，`/api/v1` 兼容别名）、18100/18443 两管理端口与管理访问控制/登录约束、`Authorization: Bearer`/`X-API-Token` 与管理员会话 Cookie+CSRF 认证、Key 创建与一次性显示说明、兼容令牌说明、`GET /admin/api/v1/channels` 的参数/字段/分页/排序、请求与响应示例、curl 示例、错误码（401 `unauthorized`/403 `forbidden`/422 `channels.invalid_query`，Key 管理另有 422/404/409）、只读范围与 scope 限制、版本/弃用政策。示例密钥一律占位/脱敏，不显示任何真实 Key 或部署私密路径。
- **OpenAPI 3 JSON（公开只读）**：`GET /admin/api/v1/openapi.json`（旧 `/api/v1/openapi.json` 兼容），OpenAPI `3.0.3`；描述稳定对外契约：`/channels`、`/health`、`/openapi.json` 自身；`servers` 使用相对路径 `/admin/api/v1` 与 `/api/v1`；仅含接口元数据，不含密钥/真实域名/内部管理台完整响应字段。**无需登录/凭据即可读取**（公开只读；配合文档页与外部工具导入）；不返回任何密钥或部署敏感信息。**安全方案与响应契约（QA 修正）**：`securitySchemes` 同时声明 `bearerAuth`（Bearer）与 `X-API-Token`（apiKey in header），并说明管理员 Cookie 会话可调用全部 API（写操作需 CSRF）；`/channels` 响应 schema 明确为 **summary 稳定契约**，兼容令牌/管理员会话不带 `view` 时返回旧完整响应的兼容规则写在描述中、不混入 summary schema；`state`/`observed_state` enum 含 `PENDING`。文档页提供该地址的复制/打开入口。
- **版本与弃用**：`/admin/api/v1` 作为 v1 稳定接口；新增字段/端点保持向后兼容；删除字段、改类型、改语义需升 API 版本或提供过渡期，并在文档页与 CHANGELOG/发布说明中提前说明；旧 `/api/v1` 兼容别名与 `/admin/api/v1` 同语义，不单独扩展新能力。
- **一致性**：文档页/OpenAPI 与实际路由、参数、字段、错误码保持一致；契约测试与真实请求验收覆盖；文档首批中文，英文与其他语言随 BL-09 后续。错误码与字段若实现阶段微调，必须同步更新文档页、OpenAPI 与 01/04 设计记录，保持稳定。

#### 6.2.4 预览流与预览图只读代理（2026-12-31 用户要求；已实现（代码+单测）；QA 复测通过（1405 passed / 11 failed 环境/时序项；预览断言 24 条 PASS）；已发布（commit `cf462d8c`、tag `v1.0.4`）并已部署测试系统（1.0.4，验收 PASS）；登录后真实浏览器播放待验收）

- **目的**：让管理台频道详情可实际播放 HLS 预览、显示真实预览图；修复 `View::detailPreview()` 仅有 `▶` 占位与文件路径、`serviceBasicView()` 无预览、前端无 `<video>`/HLS 播放器，以及 `previewsPayload()` 读 `<media>/<name>/preview` 与实际目录不一致的问题（设计说明见 03 §5.4.4、04 §3.19）。
- **接口（路径省略 `/admin` 前缀；旧 `/api/v1` 兼容）**：
  - `GET /api/v1/channels/{name}/preview/{file}`：读取该频道 HLS 输出目录中的 `playlist.m3u8`/`master.m3u8`/variant `.m3u8`/切片 `.ts`/`.m4s`/`init.mp4` 等预览所需文件。
  - `GET/HEAD /api/v1/channels/{name}/preview-image/{file}`：读取该频道预览目录下的 `jpg/jpeg/png/webp` 图片。
- **文件与路径校验**：`{file}` 仅允许安全相对路径：单 basename 或 1–4 层安全子目录（每段 `[A-Za-z0-9._-]+`，禁止 `\`、`.`、`..`、空段、空名、控制字符；ABR 的 `rendition_0.m3u8` 与 `rendition_0/seg_*.ts` 需可在同一预览路径下播放）；仅允许白名单扩展名（预览流：`.m3u8`、`.ts`、`.m4s`、`.mp4`、`.aac` 等实现支持的 HLS 类型；预览图：`.jpg`、`.jpeg`、`.png`、`.webp`）；解析后的真实路径必须位于该频道的 HLS 输出目录（含其允许的 variant/init 子目录）或解析出的预览目录内，拒绝符号链接/`..` 越界；不提供目录列表、不读取其它频道或任意主机路径。校验失败返回 403/404（不泄露绝对路径）；实现按允许类型/路径校验保持一致并在文档/测试中覆盖。
- **认证/权限**：仅管理员会话 Cookie（同源 `<video>`/`<img>` 自动携带）；**未登录 401，兼容令牌与 API Key 403**，不向 API Key/兼容令牌开放；受管理访问控制（`publish.access.admin`）与 18100（HTTP）/18443（HTTPS）两管理端口约束；不能绕过 ACL。仅 GET/HEAD，只读，不写文件、不启动/停止任务、不修改发布/访问策略；不要求频道已发布，`publish.policy=none`/未发布频道管理员仍可预览且不改变公开状态；预览访问与对外发布 URL 相互独立。
- **预览目录解析（修复）**：按实际生成位置读取——优先显式 `preview.path`；否则内存盘输出频道使用 `<paths.media>/preview/<channel_id>`；否则使用该频道 HLS 输出目录下的 `preview/`；旧 `<paths.media>/<name>/preview` 若存在可作为只读回落。必须使用最终 `channel_id` 而非仅频道名；不得读取其它频道目录。预览图保留/清理沿用既有 `preview.retention`，不改变生成逻辑。**预览流目录解析**：优先主任务行已解析的 `output_target`（覆盖默认/内存盘/服务访问解析后的实际目录），其次配置内第一个 HLS 输出 `path`；入口优先 `playlist.m3u8`，ABR/旧目录回落 `master.m3u8`（`previewStreamFor` 已修复）。
- **响应与缓存**：返回对应媒体类型（`m3u8` 为 HLS 播放列表 MIME；`ts/m4s/mp4/aac` 为对应视频/音频 MIME；图片为 `image/jpeg|png|webp`）；`Cache-Control: no-store`、`X-Content-Type-Options: nosniff`、`Content-Length`，大文件按流式/分块读取，HEAD 只发头，避免整文件载入内存；**未实现 `Range`/206（仅完整文件流式），Safari fMP4 Range 未验证**；`streamPreviewFile` 未调用 `session_write_close()`，传输期间持会话锁（单管理员影响有限，后续优化）；错误响应不缓存；失败返回中性错误，不包含 Cookie/密钥/绝对路径。
- **安全/兼容**：预览接口只读并纳入现有管理鉴权、CSRF（写操作无关）与访问控制；不在 URL 中携带密钥；不改变频道配置、发布入口、流/管理 ACL 与任务状态；不影响主转码、清理与状态采集；不新增外部可见端口或 CDN 依赖；页面不显示物理路径，但 `previewsPayload()` 管理 API 响应仍含绝对 `path` 字段（仅管理员会话/兼容令牌可见，页面不展示；后续可移除）；ABR 目录若同时残留旧 `playlist.m3u8` 与新 `master.m3u8`，当前优先 `playlist.m3u8`（正常仅一个入口时无影响，真实 ABR 待验收）。
- **前端依赖（已实现）**：浏览器原生 HLS 支持时直接 `<video>` 播放；否则懒加载随包本地 `hls.js` **1.5.17**（`public/assets/vendor/hls.light.min.js`，296,474 字节；`public/assets/vendor/hls.LICENSE`，Apache-2.0；归属已写入 `NOTICE`；不引用外部 CDN）；无原生 HLS 且 hls.js 不可用/加载失败时显示明确提示；不自动播放；频道停止/未运行显示实际状态提示、已有可读切片仍可播放；不支持 DRM/加密流；真实浏览器（Chrome/Firefox hls.js、Safari 原生 HLS）与登录后预览播放待验收。详见 03 §5.4.4。
- **部署验收（2026-12-31，测试系统 1.0.4，RESULT PASS，退出码 0）**：`VERSION=1.0.4`，daemon PID `3734979`，启动注入 `TVA_INTERNAL_SAN=src.leotv.tvata.com`，备份 `releases/1.0.4/backup-20261231-133443`；HTTP 18100/HTTPS 18443 管理面（`/admin` 303、`/admin/signin` 200、`/api/v1/health` 与 `/admin/api/v1/health` 200、`/nonexistent` 与 `/admin/plugins` 404）及 8080/8081 通过；`hls.light.min.js`（296,474 字节）与 `hls.LICENSE`（1,338 字节）HTTP/HTTPS 200、Content-Type `text/javascript`、哈希一致；预览流/预览图未登录 401、legacy token（含 `X-API-Token`）403；`afc1` 200、`Aodhd` 回环 200/接口来源 403；片段/Caddy PID/`publish.json`/`config/app.php`/afc/Aodhd tvlist/静态视图未变，未调用 `apply_mapping`、未重载 Caddy；OpenAPI `info.version=1.0.4`、`api_keys` 0 行、主机曲线正常；无管理员会话，登录后简单/高级预览播放、会话下预览流/预览图实际显示与真实浏览器待验收。证据 `DEPLOY_RESULT-1.0.4.txt` 等在 `releases/1.0.4/`。


#### 6.2.5 预览图生成配置与清理（2027-01-01 用户确认；1.0.5 实现完成；QA 复测通过；已发布（commit `a3807310…`，tag `v1.0.5`）并已部署测试系统（VERSION=1.0.5，部署验收 PASS，退出码 0；daemon PID `3471708`））

- **配置入口与分组**：高级配置（新建高级向导、频道编辑向导）在输出步骤新增「预览图」分组；字段与默认值：`preview.enabled=false`、`preview.interval=60s`、`preview.size=320x180`、`preview.format=jpg|png|webp`（默认 jpg）、`preview.retention=6h`（`off`/`0` 关闭）、`preview.path`（可选绝对路径，不得为文件系统根（`/`、盘符根、UNC 根）、不含 `..`；留空按现有规则；管理员信任本地路径，不强制限制在 media 根内）。简单/快速配置不显示；已有配置编辑回显，不改变已有频道默认值。
- **校验**：启用需至少一个 HLS 输出；无 HLS 时后端预检警告 `preview.no_hls`（保存/校验展示警告详情，不阻断保存），不生成预览；`preview.path` 必须为绝对路径、不得为文件系统根（`/`、盘符根、UNC 根）且不含 `..`（词法规范化重复分隔符与 `.` 后校验；管理员信任的本地路径，不强制限制在 media 根内；`resolveImageDir`/`cleanPreviewDirectory` 对 realpath 根兜底）；显式内存盘目录时 `preview.retention ≤ 30m` 或 `off`/0 均合法，仅 >30m 越限 422 `preview.retention.too_long_for_tmpfs`；保存后按现有配置生效/重启规则，无独立“立即生成”接口。
- **清理规则与 HLS 关系**：保留独立 `preview.retention`，不与 HLS 的 `list_size`/`deleteThreshold` 窗口合并；与 HLS 共用清理周期及基于 mtime 的过期判断。自动清理仅处理预览目录顶层 jpg/jpeg/png/webp/bmp/gif，超过保留期才删除；非图片/子目录/符号链接不动；雪碧图每扩展名保留最新一份；`off`/`0` 关闭自动清理。解析后的预览目录被多个频道引用时视为共享目录；判定覆盖显式 `preview.path`、内存盘默认 `<media>/preview/<channel_id>`、HLS 输出目录 `preview/`、旧 `<media>/<name>/preview` 及 `pathMode=follow` 默认目录（含未运行/无任务行频道，结合已解析任务与配置/规划解析）；自动清理跳过，手动 409 `preview.dir_shared`，生命周期清理跳过；不删除任何频道图片。
- **手动清理接口**：`POST /admin/api/v1/channels/{name}/previews/cleanup`（旧 `/api/v1` 兼容；主文档以 `/admin/api/v1` 为准）；仅管理员会话 Cookie + CSRF；未登录 401、有效 API Key/legacy token 403；管理访问控制（`publish.access.admin`）生效；请求不接收自定义目录/路径。按上述规则只删除过期图片，成功返回 `deleted`/`bytes`（并含 `retention`、`reason`、`deleted_files` 等）；`preview.retention=off/0` 返回 `deleted=0`、`reason=retention_off` 并提示，不删除；无预览图目录返回 `deleted=0`、`reason=no_dir` 并提示；共享目录返回 409 `preview.dir_shared`；失败返回中性错误；手动清理写入控制审计（含操作者；成功 detail 记录 result/channel/deleted/bytes/retention/reason，失败/共享拒绝记录错误结果与原因，不含敏感信息）；`storage.preview_sweep` 事件仅在实际删除（deleted>0）时写。
- **界面与空态**：简单模式预览卡片与高级模式「预览」tab 提供「清理过期预览图」按钮；确认（按频道预览图保留期清理已过期图片，正在生成的预览图不会被删除）后调用接口，成功显示清理数量/释放空间并刷新图库（0 条显示已清理 0 张）；保留期关闭时点击清理提示未删除；无预览图目录/失败/共享目录显示明确提示。仅无图时按状态显示空态：未开启→「未开启预览图生成」+「高级配置 → 预览图」入口；已开启但无 HLS→无法生成；已开启且有 HLS 但暂无图→「暂无预览图」；已有历史图片时即使未开启也继续显示图库（并附「预览图生成未开启（历史图片仍可查看）」提示，不以未开启空态遮盖）；不伪造数据。见 03 §5.4.5。
- **生命周期清理**：显式停止/停用（`desired_state=off`）清理该频道预览目录顶层图片（雪碧图每扩展名保留最新一份）并保留目录；删除频道清理全部预览图片（含雪碧图），仅系统派生的预览目录在清理后为空时移除，显式 `preview.path` 目录保留；普通滚动重启/配置重载不触发。失败或共享目录跳过，不阻断停止/停用/删除主流程，按现有模式记事件/日志/提示。不改变 HLS 产物、预览播放器位置与其它清理。`preview.retention=off/0` 只关闭自动/手动过期清理，不豁免生命周期清理。
- **一致性**：预览图保留窗口独立，不与 HLS 列表窗口合并；“与 HLS 同样规则”的落地口径为同一清理周期与过期判断；所有清理只删除图片，不删除 HLS/播放列表/切片；不改变既有 1.0.4 预览播放/只读代理行为。

**API 实现状态（以 `src/Http/HttpKernel.php::handleApi()` 为准，2026-12-07 复核）**：

- **已实现（代码存在，运行态未验证）**：`/api/v1/health`、`/metrics`、`/alerts`、`/alert/check`、`/overview`、`/drivers`、`/schema/{driver}`、`/system`、`/channels`、`/events`；`/channels/{name}` 与子资源 `plan|health|quality|events|runs|logs|previews|playlist|sources|outputs`、`config`(GET/PUT/DELETE)、`validate`、`actions/start|stop|restart`、`quality-check`；`/profiles`(GET/POST)、`/profiles/{name}`、`/profiles/{name}/versions`、`/profiles/{name}/assign`；`/services`、`/publish`(GET/POST)、`/publish/test`、`/publish/{id}/apply`、`/publish/{id}`(DELETE)。
- **〔未落地〕**：`/api/v1/system/capabilities` 独立端点（能力信息合并在 `/system` 返回）。
- 控制面 `ControlServer` 实际 action（22 个）：`ping`、`channels`、`status`、`plan`、`health`、`start`、`stop`、`restart`、`config.save`、`config.delete`、`profile.create|version|delete|assign`、`settings.save`、`publish.save|delete|test|apply`、`quality.check`、`reconcile`、`doctor`。本文 6.3 表中 `channel.*`、`source.*`、`query.*` 仍为**设计目标、未落地**；`profile`/`publish` 相关已按不同 action 名落地。
- 新增 `user.passwd`（新界面改密页用：校验旧密码、写凭据、递增 `auth_version`、记审计），已落地（提交 `41b9b1a`，控制面 action 共 **23 个**）；**需重启守护进程**才生效。见 03 第 5.10 节与 02 T4-23。

错误语义：

| 状态 | 场景 |
|---|---|
| 400 | 参数非法、频道名非法 |
| 401 | 未认证（登录会话缺失，或 Bearer Token/API Key 缺失、无效、已吊销/已过期；2026-12-30 BL-10 统一 `unauthorized`，不区分原因） |
| 403 | 已认证但无权限（API Key scope 不足、兼容令牌访问仅管理员/管理 Key 接口、CSRF 失败 `csrf_invalid`、管理访问控制拒绝等；BL-10 统一 `forbidden`） |
| 404 | 频道/动作不存在 |
| 409 | `config.conflict`、重名、删除等待超时 |
| 422 | Schema 校验失败，返回 `errors[{field,message,suggestion,line}]` |
| 503 | `control.unavailable`（transcoderd 未运行）或状态库不可用 |

写操作需要认证（管理台用户名密码会话 + CSRF，或 API Bearer Token）；默认仅本机访问，外部访问由 frampp 站点 + IP 过滤控制。
**鉴权（2026-12-07 复核：已落地，代码存在）**：管理台为**用户名 + 密码**登录，凭据存 `var/state/admin-user.json`（`AdminUserStore`），密码以 `password_hash(..., PASSWORD_BCRYPT)` 哈希落盘、`password_verify` 校验；改密递增 `auth_version`，旧会话立即失效。CLI `bin/tvatask user:init` / `user:passwd` 负责初始化与重置（支持 `--stdin` 避免口令进 argv）。暂单用户，未来少量系统管理员。API Bearer Token 与登录口令分离，二者不共用明文。**2026-12-30（BL-10，已实现（代码+单测）；QA 复测通过（1384 passed / 7 failed 已知环境项）；待部署验证）**：在旧全局令牌（兼容令牌，`TVA_API_TOKEN`/`var/state/api-token.txt`，可继续使用与轮换）基础上新增多 API Key（`scopes` 首批 `channels:read`、可选有效期、轮换/吊销/删除记录、仅存哈希、明文只显示一次；401 `unauthorized`/403 `forbidden`）；管理页 `/system/api` 与 Key 管理接口仅管理员会话 + CSRF；API Key 不能访问管理页/写接口/其他 API。详见 §6.2.2。运行态未验证。
HTTP/CLI 不直接 kill/spawn/写状态库/改 tvlist，统一通过 `ControlClient` 调用 `var/run/transcoder.sock`；守护进程串行执行并返回统一错误码。

### 6.3 控制命令（内部）

请求：

```json
{
  "request_id": "uuid",
  "actor": "ui:admin@10.0.0.8",
  "action": "config.save",
  "payload": {},
  "if_digest": "sha256:..."
}
```

响应：

```json
{ "ok": true, "request_id": "uuid", "code": "ok", "data": {} }
```

| action | payload 要点 | 说明 |
|---|---|---|
| `config.save` | `channel`、`tvlist` 或表单值、`force` | 校验/预检/写盘/digest/reconcile |
| `channel.enable` / `channel.disable` / `channel.restart` / `channel.duplicate` / `channel.delete` | `channel` | 删除需先停实例，有实例未停稳返回 409 `config.delete_busy`；`channel.duplicate` **未实现，仅规划** |
| `source.switch` / `source.disable` / `source.recover` | `channel`、`source_id` | 写事件并触发重启 |
| `profile.switch_version` | `channel`、`output`、`profile`、`version` | 只影响该频道 |
| `publish.apply` / `publish.remove` | `id` 或 `channel/output/mode` | 应用/回滚 Caddy 规则 |
| `query.status` / `query.plan` / `query.logs` | 过滤条件 | 只读查询，避免 Web 直连写连接 |
| `reconcile.once` | — | 运维触发一轮对账 |

- 相同 `request_id` 重复提交返回首次结果，不再执行副作用。
- 所有命令记录 `actor/action/request_id/result` 审计；失败也记录。
- 未知 action、payload 超限、socket 权限不符直接拒绝。

### 6.4 兼容模式路由（旧版绿色界面，迁移用）

- 目的：便于 old 用户迁移，提供熟悉界面与最小功能集；不是主界面。设计见 [03-ui-design.md 5.9](03-ui-design.md#59-兼容模式旧版绿色界面迁移用)。
- 路由（2026-12-08 起统一挂 `/admin`）：`GET /admin/legacy`（列表）、`GET|POST /admin/legacy/add`、`GET|POST /admin/legacy/edit/{name}`、`POST /admin/legacy/del/{name}`、`POST /admin/legacy/start|stop/{name}`、`POST /admin/legacy/startall|stopall`、`GET /admin/legacy/logs/{name}`。
- 静态资产：`public/legacy/assets/`（从 old 复制 `style.css` 与图片，**只复制不修改 old**）。
- 数据与写入：只读走 SQLite/tvlist；写操作复用既有控制面 action（`config.save`/`config.delete`/`start`/`stop`），禁止直写库或改 tvlist。
- 鉴权：复用新会话 + CSRF；不引入 old 的 `inc/auth.php`。
- 范围：仅转码频道的列表/增改删/启停/日志；不含旧 `/streams/op/api/*`、分组、快照、P2P/STUN/CDN。
- **落地状态（2026-12-07）**：已实现，提交 `41b9b1a`（`handleLegacy()` + `LegacyView` + `public/legacy/assets`）；实现方 Linux 端到端通过。**2026-12-08 起路由统一迁 `/admin/legacy`**（T4-44），旧 `/legacy` 302 跳转。

---

## 7. 监控与告警

> **落地状态（2026-12-06；2026-12-28 补充）**：当前实现为 `AlertEvaluator` **实时计算**（daemon 离线、频道失败/降级、stall 超阈、质量失败）＋只读接口（`/metrics`、`/alerts`、`/alert/check`）＋`/monitor` 页面；`HostSampler` 已实现 host CPU/内存/网络/GPU/磁盘实时采集并用于监控页主机卡片。
> **2026-12-28 新设计（用户要求；实现中/未验证）**：总览页 Netdata 风格主机资源历史曲线——daemon 每 2 秒采样写入 `host_metrics_samples`、只读接口 `GET /api/v1/host/metrics`、服务端降采样到每序列 ≤720 点（见 §7.8）。**〔仍未落地〕**：`metrics_samples`/`alerts` 持久化与清理、`shared/monitor` 采集器/规则引擎、阈值持续时间判定与去重、监控自检；第 7.3 表结构、第 7.4 规则表、第 7.5 JSON 示例中未在 §7.8 列出的部分仍为设计目标。

### 7.1 目标与边界

- 转码对 CPU/GPU/内存/磁盘/网络敏感，需要持续观测；默认使用内置轻量采集，不强制部署 netdata / Prometheus / Grafana / node_exporter。
- 规模较大或需要专业分析时，可选用外部监控；优先选择单二进制、低开销、易部署的方案，且必须可关闭。
- 采集、存储、规则判定、接口默认内置于子系统；采集器、规则引擎、接口处理器复用 `shared/monitor/` 的共享实现。
- 通知交给 spug。
- 采集开销目标：单机空闲时 < 1% CPU；任务/规则采样默认 10–30 秒一次；**总览主机资源历史曲线单独按 2 秒采样**（轻量单条 `INSERT` + WAL，见 §7.8），不得阻塞频道调度。

### 7.2 采集内容

| 范围 | 指标 | 来源 |
|---|---|---|
| host | CPU 使用率、load1/5/15、内存、磁盘容量、inode | `/proc/stat`、`/proc/loadavg`、`/proc/meminfo`、`statvfs` |
| network | 接口 rx/tx 速率与累计字节、错误/丢包、接口状态、链路速率 | `/proc/net/dev`、`/sys/class/net/*/statistics`、`/sys/class/net/*/speed` |
| GPU | 利用率、显存、温度（可选） | `nvidia-smi`；AMD 可选 `rocm-smi`；不可用则标记 `unavailable` |
| task | 进程组 CPU、内存、IO、重启次数、状态、输出新鲜度 | `/proc/<pid>/{stat,status,io}`、状态库 |
| 输出 | HLS playlist mtime、切片增长率 | 文件 stat |
| stream | stall 秒数、码率、状态、重启次数、质量检查结果 | `stream_health_samples`、`quality_samples` |

采样由 `transcoderd` 内置的 `MetricsCollector` 执行，不启动额外进程（GPU 查询除外）。**总览主机资源历史采样（2026-12-28；实现中/未验证）**：单独按默认 2 秒采样 CPU/内存/网络/GPU；网络按非 `lo` 且 UP 的接口聚合 rx/tx，可从 `/sys/class/net/<iface>/speed` 读取时同时计算占链路百分比，否则只记速率、百分比为 `null`；GPU 无 `nvidia-smi` 时明确记 `available=false` 与原因，不写 0。表结构与 API 见 §7.8。

### 7.3 存储

```sql
CREATE TABLE metrics_samples (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    scope    TEXT NOT NULL,      -- host|network|gpu|task
    target   TEXT,               -- host|eth0|gpu0|taskId
    metric   TEXT NOT NULL,      -- cpu.percent / mem.used / disk.free.percent …
    value    REAL NOT NULL,
    at       INTEGER NOT NULL
);
CREATE INDEX idx_metrics_scope_at ON metrics_samples(scope, target, at);

CREATE TABLE alerts (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    rule        TEXT NOT NULL,
    target      TEXT,
    level       TEXT NOT NULL,   -- warning|critical
    status      TEXT NOT NULL,   -- firing|resolved
    message     TEXT NOT NULL,
    since       INTEGER NOT NULL,
    updated_at  INTEGER NOT NULL,
    detail      TEXT
);
```

- 默认保留 72 小时；每小时清理一次过期样本。
- 频道健康另存 `stream_health_samples`：10s 原始样本保留 72h，1 分钟聚合保留 7 天；`quality_samples` 保留 7 天。
- **总览主机资源历史另存 `host_metrics_samples`（2026-12-28；实现中/未验证）**：每 2 秒一行宽表，保留 **24h**，按时间清理；不复用 `metrics_samples` 的长表结构（见 §7.8）。
- 告警状态持久化，服务重启后不重复通知（状态从 `alerts` 恢复）。

### 7.4 默认规则

| 规则 | 条件 | 级别 |
|---|---|---|
| `cpu.high` | CPU > 85% 持续 60s | warning |
| `load.high` | load1 > 核数 × 1.5 持续 120s | warning |
| `mem.high` | 内存使用 > 90% 持续 60s | critical |
| `disk.low` | 可用空间 < 10% 或 < 5GB | warning / critical |
| `stream.stall` | stall > 10s 持续 15s | critical |
| `stream.degraded` | stall > 3s 持续 30s | warning |
| `storage.high` | tmpfs/输出目录 > 90% | critical |
| `quality.failed` | 连续 2 次质量检查失败 | warning |
| `inode.low` | inode 使用 > 90% | warning |
| `net.rx.high` / `net.tx.high` | 单接口 rx/tx 速率持续超过配置阈值 | warning |
| `net.errors` | 错误/丢包增长率超过阈值 | warning |
| `net.interface.down` | 配置关注的接口状态为 down | critical |
| `gpu.util.high` | GPU 利用率 > 95% 持续 120s | warning |
| `gpu.mem.high` | 显存使用 > 90% | warning |
| `task.failed` | 任务进入 FAILED | critical |
| `task.degraded` | DEGRADED 持续 60s | warning |
| `task.restart_storm` | 10 分钟内重启 ≥ 3 次 | critical |
| `output.stale` | playlist 超过阈值未更新 | critical |
| `orphan.process` | 发现无主进程 | critical |
| `monitor.collector_failed` | 连续采集失败 ≥ 3 次 | critical |

规则阈值在 `config/monitor.php` 中配置，状态与历史落 SQLite。

### 7.5 接口

**`GET /api/v1/metrics`**

```json
{
  "ok": true,
  "at": 1767225600000,
  "host": {
    "cpuPercent": 42.1,
    "load1": 2.3,
    "memUsedPercent": 61.2,
    "diskFreePercent": 38.5
  },
  "network": {
    "interfaces": [
      { "name": "eth0", "rxBytesPerSec": 12500000, "txBytesPerSec": 8300000, "rxErrors": 0, "txDropped": 2, "state": "up" }
    ]
  },
  "gpu": [
    { "index": 0, "utilPercent": 75, "memUsedPercent": 40, "status": "ok" }
  ],
  "tasks": [
    {
      "taskId": "ch1-hls",
      "channel": "ch1",
      "state": "running",
      "cpuPercent": 120.3,
      "memBytes": 536870912,
      "restarts": 0,
      "outputAgeMs": 1200
    }
  ]
}
```

**`GET /api/v1/alerts`**

```json
{
  "ok": true,
  "alerts": [
    {
      "rule": "cpu.high",
      "level": "warning",
      "status": "firing",
      "target": "host",
      "message": "CPU 92% > 85%，持续 60s",
      "since": 1767225540000
    }
  ]
}
```

**`GET /api/v1/health`**

- 正常：`200 {"ok":true,"status":"ok"}`
- 异常：`503 {"ok":false,"status":"degraded","critical":2}`

**`GET /api/v1/alert/check`（spug 专用）**

- 无 critical：`200 {"ok":true,"status":"ok","warnings":1}`
- 有 critical：`503 {"ok":false,"status":"critical","critical":2,"warnings":1}`

鉴权：`X-API-Token`；默认仅本机，外部由 frampp 站点与 IP 控制。

### 7.6 spug 接入

1. 在 spug 新建 HTTP 监控。
2. URL：`http://<host>:18100/admin/api/v1/alert/check`（管理端口，见部署章节）。
3. Header：`X-API-Token: <token>`。
4. 周期：60s；超时：5s。
5. 判定：HTTP 200 为正常，非 200 触发告警；需要明细时轮询 `/api/v1/alerts`。

### 7.7 自监控

- 采集器连续失败 → `monitor.collector_failed`，并在 `/health` 中降级。
- GPU 不可用不算故障，只标记 `unavailable`。
- SQLite 写入失败 → 记内核日志，`/health` 返回 degraded，避免“监控静默失效”。

### 7.8 主机资源历史与总览曲线数据源（2026-12-28 用户要求；实现中/未验证）

**目标**：总览页展示 Netdata 风格的主机资源历史曲线（CPU、内存、网络、GPU），由本服务自采、自存、自绘；不依赖外部 Netdata/Prometheus，不引入 CDN/新框架。磁盘可沿用监控页现有数据，不属于本项必需。

- **采样**：`transcoderd` 独立周期任务默认 **每 2 秒**采样一次，读 `/proc/stat`、`/proc/meminfo`、`/proc/net/dev`、`/sys/class/net/*/speed`；GPU 仅在检测到 `nvidia-smi` 时查询（带超时）。CPU 使用率与网络速率为相邻两次累计值差分（首个样本无差分 → 记 `null`，不伪造 0）；内存使用率 = `1 - MemAvailable/MemTotal`。网络按**非 `lo` 且 UP 的接口聚合** rx/tx 字节速率；占链路百分比仅在参与聚合的接口链路速率全部可读且 >0 时计算（`速率 ÷ 合计链路速率 × 100`），否则记 `null`。采样任务独立调度、不进入 reconcile/控制面请求路径，不阻塞频道启停与调度；SQLite 每条样本单条 `INSERT`（WAL），不写事件表；GPU 查询失败只记录不可用原因，不拖慢主循环。
- **存储**（`host_metrics_samples`，宽表，一采样一行）：

```sql
CREATE TABLE host_metrics_samples (
    id                          INTEGER PRIMARY KEY AUTOINCREMENT,
    at                          INTEGER NOT NULL,       -- Unix 秒（2s 粒度）
    cpu_percent                 REAL,                 -- null=首个样本/不可用
    mem_used_percent            REAL,
    mem_total_bytes             INTEGER,
    mem_available_bytes         INTEGER,
    net_rx_bytes_per_sec        REAL,                 -- 非 lo 接口聚合；null=不可用
    net_tx_bytes_per_sec        REAL,
    net_link_speed_bytes_per_sec INTEGER,             -- 参与接口合计；null=链路速率不可用
    gpu_available               INTEGER NOT NULL DEFAULT 0,
    gpu_util_percent            REAL,
    gpu_mem_used_mb             REAL,
    gpu_mem_total_mb            REAL,
    gpu_reason                  TEXT
);
CREATE INDEX idx_host_metrics_at ON host_metrics_samples(at);
```

- **保留与存储量**：保留 **24 小时**；清理任务（每小时或随 `cleanup.*` 调度）删除 `at < now-86400` 的行；另设行数安全上限（默认 50,000 行）防采样过密/时钟异常，超限从最旧行裁剪。按 2 秒采样 24h 约 **43,200 行**，单行约 100–200 字节量级，约 **5–10 MB/天**（SQLite 页面与 WAL 另计，以实际库文件为准）。
- **查询与降采样**：只读接口 `GET /api/v1/host/metrics?range=5m|30m|1h|6h|24h`（默认 `30m`，沿用现有登录会话/API Token 鉴权，不新增任何写接口）。服务端仅查询所选范围，按固定桶降采样：`bucket = max(2, ceil(range_seconds / 720))`，每序列最多 **≤720 点**；桶内取均值，无样本的桶输出 `null`（断档 > 3×采样间隔即断开，不跨停机连线）。`stats {current, avg, max}` 按所选范围内的原始样本计算（无样本为 `null`）。
- **响应结构**：

```json
{
  "ok": true,
  "data": {
    "range": "30m",
    "sample_interval": 2,
    "retention_hours": 24,
    "sampling": { "state": "running", "last_sample_at": 1790000000, "stale": false },
    "series": {
      "cpu":     { "available": true, "unit": "%", "points": [[1790000000, 12.4], [1790000002, null]], "stats": { "current": 12.4, "avg": 18.2, "max": 64.0 } },
      "memory":  { "available": true, "unit": "%", "points": [], "stats": { "current": 41.0, "avg": 40.5, "max": 43.1 } },
      "network": { "available": true, "unit": "B/s", "rx": { "points": [], "stats": { "current": 1024.0, "avg": 900.0, "max": 4096.0 } }, "tx": { "points": [], "stats": { "current": 512.0, "avg": 480.0, "max": 2048.0 } }, "link_speed_bps": null, "rx_link_percent": null, "tx_link_percent": null },
      "gpu":     { "available": false, "reason": "未检测到 GPU（nvidia-smi 不可用）", "util": null, "memory": null }
    }
  }
}
```

  - `sampling.state`：`running|stopped`；daemon 未运行或 `now - last_sample_at > max(3×sample_interval, 10s)` 时标 `stopped`/`stale=true`，页面显示「采样停止 · 最近采样时间」并断开曲线；无任何历史样本时返回空数组与原因，页面显示「暂无历史数据，采样将在数秒后开始」。
  - `network` 的 `rx/tx` 各为独立序列（各 ≤720 点）；`link_speed_bps` 或任一链路速率不可读时，`*_link_percent` 为 `null`，只显示速率并注明「链路速率不可用」。
  - `gpu.available=false` 时 `util/memory` 为 `null` 并带 `reason`（如未检测到 `nvidia-smi`/无 GPU/查询失败）；页面明确显示不可用，不画 0 曲线。
- **权限与性能**：只读接口与 `/api/v1/metrics` 使用相同鉴权（登录会话或 API Token），不新增写接口；查询仅走 `at` 索引与 24h 范围，不重载整个历史；页面自动刷新 2–5 秒只更新图表区块（推荐 3 秒），页面隐藏时暂停；自绘 SVG/Canvas，无外部 CDN。采样与写入不得阻塞频道调度，单次采样/写入失败只记不可用/保留上次值，不导致频道异常。

### 7.8.1 页面展示与阈值（UI 口径见 03 §5.1）

- 图表卡：CPU 使用率、内存使用率、网络 rx/tx、GPU 使用率与显存；**默认 2 列（2×2 两行，宽屏同样 2 列）、窄屏（<760px）1 列**（2026-12-28 用户反馈调整，取消宽屏 4 列）；图表高度约 96–110px（当前约 100px），卡片保持紧凑；每卡显示指标名、当前值/单位、所选范围峰值/均值、最近采样时间、状态色（正常/高负载/不可用/采样停止）。
- 状态色（**展示阈值，非新增告警规则**）：CPU、内存、GPU 使用率/显存、网络占链路 ≥ **80%** 标「高负载」；低于为「正常」；链路速率不可用时不判网络高负载；不可用/采样停止单独标识，不显示 0 值。范围默认 **30 分钟**，可选 5 分钟/30 分钟/1 小时/6 小时/24 小时；图表 hover/tooltip 显示时间与数值，支持时间轴与网格。
- 无数据/采集器不可用（如非 Linux、无 `/proc`、无 GPU）显示空态与原因，不伪造曲线；daemon 停止显示「采样停止 · 最近采样 HH:MM:SS」并断开曲线。

## 8. 目录布局

```
live-transcoder/
├─ htdocs/                  # 管理台、播放页；legacy/ 兼容模式（旧版绿色界面）资产（实现目录为 public/）
├─ config/
│  ├─ app.php               # 路径、端口、ffmpeg、日志、配额
│  ├─ plugins.php           # 插件注册表
│  ├─ encoding-params/      # 编码参数 name/v<N>.json
│  └─ tvlist/               # 频道配置
├─ src/
│  ├─ Application/          # ChannelService、ProfileService、PublishService、SystemService
│  ├─ Control/              # ControlServer、CommandBus、ControlClient
│  ├─ Contract/             # PluginInterface、TaskPlan、ProcessSpec…
│  ├─ Kernel/               # Reconcile、Planner、Supervisor、Scheduler、Health、Source
│  ├─ Adapter/              # SourceAdapter、SinkAdapter、ProfileResolver、WatermarkBuilder、PublishDriver
│  ├─ Infrastructure/       # StateStore、Migrator、ProcessBackend、Fs、Clock、Logger、CaddyAccessClient
│  └─ Plugin/
│     ├─ Transcode/         # 统一转码插件
│     └─ Legacy/            # 旧插件适配器
├─ bin/
│  ├─ tvatask               # CLI
│  └─ transcoderd           # 常驻任务管理器
├─ var/
│  ├─ state/transcoder.sqlite
│  ├─ run/transcoder.sock   # 控制 socket（0600）
│  ├─ log/{instances,kernel}/
│  └─ media/                # 默认输出（可配置到数据盘）
└─ VERSION
```

---

## 9. 部署

### 9.1 形态

- frampp 应用：`/opt/streaming2026/live-transcoder/{htdocs,config,src,var}`。
- 运行用户：root；目录默认 `root:root`（`config/`、`var/` 为 `0700`，控制 socket 为 `0600`）。
- systemd：`streaming2026-live-transcoder.service` 运行 `bin/transcoderd`，默认 `User=root`。**0.6.2 起托管是可选项**：`install.sh --supervisor` 默认 `none`（不写 unit、不启服务），显式 `systemd|systemd-user|auto` 才装；见 9.2。
- Web 站点：frampp Caddy 站点，端口段 18100–18199。

| 进程 | 运行方式 | 职责 |
|---|---|---|
| `transcoderd` | systemd（可选）或 `bin/start.sh` 直启，单实例 | 配置/状态唯一写者、 reconcile、进程与探针 |
| frampp Web/API | frampp 站点 | 管理台、HTTP API、只读查询、控制客户端 |
| ffmpeg / ffprobe | `transcoderd` 子进程 | 转码、探测 |
| Caddy | frampp 内嵌 | 静态发布、访问控制 |

启动顺序：目录与迁移 → `transcoderd` → 等待 `var/run/transcoder.sock` 就绪 → frampp 站点健康检查。

| 端口 | 用途 |
|---|---|
| 18100 | **固定管理端口（HTTP）**：管理界面、`/admin/api/v1/*`、静态资源、流发布路径（两端口同一站点） |
| 18443 | **固定管理端口（HTTPS）**：与 18100 同一站点（管理界面、API、静态资源、流发布路径）；默认自签证书保证可用，证书由管理员维护；不再只提供流 |
| 独立流端口 | **已取消**（原 `publish.port`/18101 废弃，服务访问不再配置）；旧专用流端口片段升级时移除 |

- 共享环境：调用 `shared/install/*` 完成 PHP/ffmpeg/SQLite/目录/服务安装。

### 9.2 安装顺序

1. `shared/install/check-env.sh --subsystem live-transcoder`
2. `shared/install/install-runtime.sh --subsystem live-transcoder`（PHP/扩展/ffmpeg）
3. `shared/install/init-dirs.sh --subsystem live-transcoder`
4. 部署代码到安装目录（`bin/src/public/shared`）
5. 初始化 SQLite（执行迁移）
6. （可选）`shared/install/install-service.sh --subsystem live-transcoder`——**0.6.2 起默认不装服务**，只有显式 `--supervisor systemd|systemd-user|auto` 才装；不装时用 `bin/start.sh` 启动
7. `shared/install/verify.sh --subsystem live-transcoder`
8. 卸载：`shared/install/uninstall.sh --subsystem live-transcoder`；升级/回滚见 9.3

**托管与启停（0.6.2 已发布，`0dcda6e`）**：`install.sh --supervisor` 默认 `none`——不写 unit、不启服务，安装结束提示用 `bin/start.sh|stop.sh|status.sh`；`none` 模式冒烟非 strict（健康检查记 WARN）。安装器把 PHP 路径写入 `var/state/php-path`，`start.sh` 优先使用；`start` 前检查 `var/run`；存在 unit 时 `stop.sh`/`status.sh` 给提示。`upgrade.sh` 在无 unit 时改用 `start.sh`/`stop.sh` 启停。INSTALL 模板改为 install → `start.sh`，systemd 作为可选最后一步。**取舍**：默认不留系统服务、不自动开机自启，把「是否常驻托管」交给部署方显式选择。

### 9.3 升级与回滚（已落地）

脚本位于 `shared/install/`（`check-env.sh` `6322a85`、`init-dirs.sh` `8a5d3c5`、`install-runtime.sh` `ff83642`、`install-service.sh` `d849708`、`verify.sh` `5dfc9d5`、`uninstall.sh` `bb2394c`、`upgrade.sh` `59a7b5c`）。

- 升级（`upgrade.sh`）：`VACUUM INTO` 快照状态库 + 备份配置 + 旧代码 + manifest → 只替换 `bin/src/public/shared`（0.4.0 起含 `plugins`；回滚时备份/旧目录无 `plugins` 则移除升级装入的插件，`a212fdb`；`config`/`var` 原地，包内 config 只补新增不覆盖）→ 迁移 → 冒烟 → 起服务；任一步失败自动回滚。
- 回滚：`--rollback` 还原上一版本；`--restore-channel` 单频道恢复；`--check` 只检查；`--list-backups` 列出备份。
- SQLite 迁移向前兼容一个版本；大版本升级前强制备份。
- 验收：沙箱前缀 33 项自测全过（含“冒烟失败→自动回滚后版本/状态库/配置均恢复”）；真实环境 `--check` 10 PASS / 1 WARN / 0 FAIL；本机 WSL 的 systemd 实测运行。

### 9.4 版本号规则

- 版本文件：`live-transcoder/VERSION`，当前 `0.7.0`（已发布，2026-12-20）；采用 **SemVer `MAJOR.MINOR.PATCH`**。
- 阶段：`0.x` 为开发期（允许接口调整）；`1.0.0` 为第一个稳定版；`1.x` 内保持向后兼容。
- 递增：修 bug / 兼容补丁 → PATCH；新增功能且兼容 → MINOR；破坏性变更或需人工迁移 → MAJOR，并在升级说明中写迁移步骤。
- **版本历史**：
  - `0.1.0`（2026-12-09）：首版发布包。
  - `0.2.0`（2026-12-09）：发布映射修复（T4-45 输出目录内 `master.m3u8` 别名不再判越权）、GPU 设备探测（T4-49）、`/health` 200/503 契约（T4-68），并含 0.1.0 全部内容。
  - `0.3.0`（2026-12-09）：离线授权（授权属商用插件范围，细节见私有仓）；包 `live-transcoder-0.3.0-linux-x86_64.tar.gz`（sha256 `3f8eee4b…ca106a98`，tag `v0.3.0` → `d764945`）；**安装手册缺站点步骤，不用于真机部署，由 0.3.1 取代**。
  - `0.3.1`（2026-12-10）：真机安装缺口修复（显式 PHP、`install-site.sh`、脚本发现 `/opt/frampp/bin/php`、`verify --strict-health`、INSTALL 步骤完善），包 `live-transcoder-0.3.1-linux-x86_64.tar.gz`（224,629 字节 / 108 条目，sha256 `cf42bb32…120ccce`，tag `v0.3.1` → `8964c7d`）；含 0.3.0 全部内容。
  - `0.4.0`（2026-12-10）：社区/商用双版本（插件骨架与授权搬家 `cbb3385`、双构建 `951f991`、能力目录与置灰 `db35d5f`、未注册路径 404 `dda4fd7`、包固化 edition `7d86899`、JS 置灰与标准版 7 天事件保留 `d28feb9`、商用插件测试拆分 `81a11df`、升级覆盖 plugins `a212fdb`）；已发布，tag `v0.4.0` → `a212fdb`——标准版 `live-transcoder-0.4.0-linux-x86_64-community.tar.gz`（217,253 字节 / 115 条目，sha256 `fdb725dd…0101c8`）；商用版由私有仓另行分发；真跑：标准版无授权代码装完即用、商用版激活后可用、0.3.1→0.4.0 升级/回滚 13/13；测试 core 520（商用插件测试不在公开仓）。
  - `0.5.0`（2026-12-10）：标准版 + 商用插件包（插件签名安装器与 CLI `1c7a52c`、插件管理页 `998e8e5`、插件包构建与标准版发行 `420a8c0`）；已发布，tag `v0.5.0` → `2785d62`——标准版 `live-transcoder-0.5.0-linux-x86_64.tar.gz`（223,340 字节 / 118 条目，sha256 `10111f11…36cfa`，`MANIFEST edition: standard`）；商用插件包由私有仓另行分发；真跑：标准版装完即用、上传插件→重启→激活、卸载回标准版、负例 `hash_mismatch`；测试 core 530（商用插件测试不在公开仓）。0.4.0 及更早包/tag 冻结。
  - `0.5.1`（2026-12-10）：`HttpKernel` knownPath 补 `/` 与 `/channels/<name>`（修 `/admin`、频道详情 404）、`install-service.sh` enable 后 `systemctl start`；已发布，tag `v0.5.1` → `0cb5cca`；社区服务器复验六项全过、升级 PASS=17 WARN=3 FAIL=0；公开树 core 535/0。
  - `0.5.2`（2026-12-10）：FIX-3 `install-site.sh` 可选 `--manage-allow`/`--access-rules-file` 注入 `/admin*` 访问控制（非白名单 403）、FIX-4 `verify.sh` 非 root 降级 WARN、FIX-5 注释统一 `/api/v1/health`、FIX-6 favicon data URI、`upgrade.sh` 升级/回滚同步替换 `install/`（**已装机器升级后 install/ 同步刷新**）；已发布，tag `v0.5.2` → `71a4323`——标准版 `live-transcoder-0.5.2-linux-x86_64.tar.gz`（224,230 字节 / 118 条目，sha256 `d4397eb7…59e136`）；测试 core 538（商用插件测试不在公开仓）。0.5.1 及更早包/tag 冻结。
  - `0.5.3`（早于 0.6.0）：FIX-4 收口（`verify.sh` 非 root 目录检查改 WARN/SKIP）、站点片段注释按是否启用访问控制区分；已发布，tag `v0.5.3` → `62214da`——标准版 `live-transcoder-0.5.3-linux-x86_64.tar.gz`（224,650 字节 / 118 条目，sha256 `68bab7f6…a6176769`）；测试 core 538。取代 0.5.2，社区服务器运行在 0.5.3。
  - `0.6.0`（2026-12-13）：安装简化（零参数 `install.sh`、可选托管与直接启停、`--no-site` 不误判回滚）、系统页 5.8、频道 ID B 档、转码日志级别、P2 能力（fMP4、按需转码、响度归一化、缩略图/雪碧图与源预检、源池）、shared 多子系统支持；已发布，tag `v0.6.0`——标准版 `live-transcoder-0.6.0-linux-x86_64.tar.gz`（**277,071 字节 / 131 条目**，sha256 `87b0587c2fd72f7a5bf649cb6697491b5b8c269b56222f049f1c09aabac03d3b`，`MANIFEST edition: standard`）；测试 core **794**；发版验收：新装 PASS=8、0.5.3→0.6.0 升级 PASS=21 WARN=3、回滚 PASS=10、`--no-site` PASS=17 WARN=4。**未实现/实验性**：LL-HLS（ffmpeg 无低延迟参数）、multi-pass（默认关闭、仅文件型单输出，**0.6.1 已修复收敛根因**）、按客户端能力选档。0.5.3 及更早包/tag 冻结。
  - `0.6.1`（2026-12-13）：multi-pass 收敛根因修复（仍默认关闭、仅文件型单输出）、雪碧图 `sprite.refresh` 周期刷新、按需转码空闲唤醒 404→2–4 秒可取新列表、`LICENSE`/`NOTICE` 随包分发并由安装器部署到前缀（`e7455e4`）；另含**隔离任务人工恢复**（`task.retry`）与**发布入口「未发布」语义**（默认不自动发布，未发布时 `/live` 404 属预期；**历史口径，2026-12-25 起新建频道默认自动发布，见 §2.9**）。已发布，tag `v0.6.1`——标准版 `live-transcoder-0.6.1-linux-x86_64.tar.gz`（**285,403 字节 / 133 条目**，sha256 `f32262631668309cc7d4df0d8de5f0438aade015696c93c983b7a0af1f9bf251`，`MANIFEST edition: standard`、`files 111`）；测试 core **832**（含 2 条许可部署断言）；发版验收 24/24：新装 PASS=8、0.6.0→0.6.1 升级 PASS=21 WARN=3、回滚 PASS=10、`--no-site` PASS=17 WARN=4；CLI 含 `retry`。0.6.0 包/tag 冻结。
  - `0.6.2`（2026-12-17）：**已发布**，tag `v0.6.2`——标准版 `live-transcoder-0.6.2-linux-x86_64.tar.gz`（**307,581 字节 / 134 条目**，sha256 `5e7ce6e1017e0d57c70549826c12931d971ed1eee88859901ac67c3d87285b18`，`MANIFEST edition: standard`、`files 112`，含 `LICENSE`/`NOTICE`，无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`）；提交 `0dcda6e` 安装默认不装 systemd、`fe53b04` HLS 过期切片删除与默认输出路径、`a2cbeef` 过期切片周期兜底、`b08145b` 预览/雪碧图保留期清理、`5879e57` 启动快速起播 `hls.initTime`、`9396244` tmpfs 存储配额与保护 T4-46）：core **944**（root 下含真实 tmpfs 用例 **947**）；0.6.2 已发布，发版状态以 `CHANGELOG.md` 为准；已被 0.6.3 取代。
  - `0.6.3`（2026-12-17）：**已发布**，tag `v0.6.3` → `682bbce`——标准版 `live-transcoder-0.6.3-linux-x86_64.tar.gz`（**307,669 字节 / 134 条目**，sha256 `4adc7bcce66f0c96bef7bd93ef64918bcfc1f7adf199d30c00ebb22bf5efbe5f`，`MANIFEST edition: standard`、`files 112`，含 `LICENSE`/`NOTICE`，无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`）；修复 0.6.2 管理台按钮全部失效：`app.js` 的 click 监听在非 `async` 函数里使用 `await`，整份脚本语法错误（`7593bf0` 改为 `async` 并加窄断言）；发版验收：默认不装 systemd 新装 → `start.sh` → `/health` 200、0.6.2→0.6.3 升级 `PASS=18 WARN=3 FAIL=0`、回滚 `PASS=10 FAIL=0`、`node --check` 0.6.3 包通过/0.6.2 包失败；测试 core **947**（WSL 默认用户，root 未单独跑）。0.6.2 及更早包/tag 冻结。
  - `0.7.0`（2026-12-20）：**已发布**，tag `v0.7.0`——标准版 `live-transcoder-0.7.0-linux-x86_64.tar.gz`（**393,697 字节 / 141 条目**，sha256 `3ec0c5086fa25c15809e597434c368a5b1b65143af290cfd91d6273a2ff3f18f`，`MANIFEST edition: standard`、`files 119`（实际 120 个文件，含 MANIFEST 之后生成的 INSTALL.md），包内 VERSION 0.7.0，含 `LICENSE`（sha256 `a254def42cf676c65ff954665ad7eb8cba3002a1f77558ac6cac088b708bfe79`）/ `NOTICE`（sha256 `8e4c923ffb3d06b6abc40c62b829b71f0cc3a186aa7545fd8dfdbebe7131bbbc`），无 `plugins/`/`maintain/`/`*.pem`/`*.key`/`*.tpkg`，`bin/` 8 个文件 755，包内 `app.js` 与仓库一致且 `node --check` 通过）；发版验收（WSL 独立前缀/站点端口 18795–18798，未动共享 8080/18100 与社区服务器）：全新安装 0.7.0（root，`--supervisor none`）rc=0、安装冒烟 `PASS=7 WARN=1 FAIL=0`（WARN 为启动前 health 503，属预期）、`start.sh` 后 health 200、`verify.sh --strict-health` `PASS=8 WARN=0 FAIL=0`；`--run-as` 非 root（tvata）+ `--supervisor none` 新装 rc=0、verify 8/0/0，root 执行 `start.sh` 自动降权，进程/pid/日志/socket 属运行用户，非 root status rc=0、stop 可停；0.6.3→0.7.0 升级 `--check` `PASS=11 WARN=2 FAIL=0`、升级 rc=0 `PASS=18 WARN=3 FAIL=0`（生成备份、旧 PID 退出、VERSION 0.7.0、health 200、verify 8/0/0、LICENSE/NOTICE 更新、无 `.upgrade-*` 残留）；回滚 `PASS=10 WARN=0 FAIL=0`（VERSION 0.6.3、health 200、verify 8/0/0、LICENSE/NOTICE 恢复 0.6.3、进程/pid 属运行用户，用 0.7.0 包内 `upgrade.sh`）、再升级 PASS=18 WARN=3 FAIL=0；systemd 模式在 11e4a02 包上 W112 验证（W114 未重复，R1 修复未改 systemd 分支）；EPERM：root 进程 + 非 root status rc=0 标出「由其他用户 root 运行」，非 root stop rc=4 不删 pid 且进程仍活，root stop 正常。**R1 修复 `58fd17a`**：W112 在 11e4a02 包发现 `--run-as` 非 root + 脚本启停时 root 跑 upgrade/rollback/start.sh 仍以 root 起 daemon、非 root status 误报 stopped rc=3、stop 删 pid 但进程继续（P1）；已修 start.sh 自动降权、upgrade.sh svc_start/svc_stop 按前缀属主降权、status/stop 区分 EPERM/ESRCH、stop 无权限 rc=4 不删 pid；W114 用新包 `3ec0c508…` 复验 R1-a/b/c 与 root 回归全通过。**已知边界**：回滚到 0.6.3 后前缀恢复旧 0.6.3 的 start.sh/status.sh/stop.sh；若回滚后直接以 root 执行旧 `bin/start.sh`，仍按旧行为起 root 进程；用 0.7.0 的 upgrade.sh 启停/回滚则按运行用户降权；已记录在验收报告，不修旧包。测试（提交 `58fd17a`）：WSL core **1201 passed / 0 failed**（默认用户）、root **1212 passed / 0 failed**（含 4 条真实 tmpfs 用例与 root 专属 R1 真实脚本用例），`node --check` 通过。内容：**A 批**（T4-85/86/89/90/91，`a245f77`）快速配置与 `#description`、简单/高级模式、详情基本视图与 `stream_update_history`（24h/500 条）、`service-summary`/`update-history` 接口，并修 tvlist 非 UTF-8 拆行；**B 批**（T4-80~T4-84，`2fef0f9`）内存优先输出、tmpfs 探测与目录、15s/1s 清理与 `preview.path`、HLS flags、系统页探测卡与 tmpfs API/doctor；**C 批**（T4-87/T4-88/T4-98，`b373412`/`6726dbf`/`d6814de`/`a67586a` + W92 修复 + W103/W104 修复 `bd4481e`）服务访问缺省路径/额外前缀/存储根映射、`publish.port` 专用流端口、默认输出跟随与服务访问归属/类型提示、发布状态三态，T4-88/T4-98 已验证（真实站点，W105，2026-12-20）；**D 批**（T4-77 `e1b1411` / T4-78 `b4aa621` / T4-79 已验证（真实站点，W109，2026-12-20，`b47f17d`））运行输出完整命令/完整输出/输出记录设置/退出原因、D1 只读展示凭据脱敏修复、真实浏览器点击走查；`b81eb2e` bin 可执行位。0.6.3 已被 0.7.0 取代（其包事实保留为历史）。
- 升级与回滚以 `VERSION` + manifest 为准：正常升级只允许版本递增；回滚恢复备份时的版本号与代码/状态库，不“就地降级”。与人沟通回滚目标时用完整版本号（如 `0.5.3`）。
- 发布流程：改代码 → 递增 `VERSION` → 更新 manifest/迁移说明 → `upgrade.sh --check` → 冒烟 → 发布。
- **版本形态（标准版/商用插件）**：许可、功能矩阵、分发与额度口径见 [11-editions.md](11-editions.md)（唯一准据）；**`1.0.0` 已发布（tag `v1.0.0`，2026-12-29；0.7.0 已被取代）；`1.0.1` 已发布（tag `v1.0.1`，2026-12-29）；`1.0.2` 已发布（tag `v1.0.2`，2026-12-29；移除社区版插件管理 UI、系统页版本卡改中性版本信息；提交/tag 推送与测试系统部署待执行）**；**社区版（标准版）采用 Apache License 2.0，可商用**；**社区版包含全部直播流管理功能**（1.0.1 起核心能力全部开放、不再置灰；能力目录 `CapabilityCatalog` 与能力提供者接口已移除；1.0.0 仍含置灰）；商用版仅保留授权管理、集群管理（多服务器）与更多模块集成，按单独商业协议分发（版本、校验值与安装细节不在公开文档）；**公开仓只发标准版**；标准版装完即用、无授权门禁。同源升级/回滚会同步刷新 `install/` 脚本。剩余 T6-08 公开仓库推送、T6-14/15 后续。**1.0.2**：社区管理台移除插件管理页与侧栏「插件」入口（`/admin/plugins` 404），插件扩展机制保留。

新增安装步骤（`shared/install/`）：`install-runtime.sh` 安装 PHP/扩展/ffmpeg 等运行时；`uninstall.sh` 卸载服务与目录；`upgrade.sh` 见 9.3。

---

## 10. 架构参考与取舍

本设计参考了既有流媒体管理器（old/v2026 与 new2026）的架构经验，但**只借鉴设计，不复用其代码实现**。

| 参考点 | 本设计的采纳方式 | 取舍 |
|---|---|---|
| 插件只产出计划 | 插件 `plan()` 为纯函数；运行时独占进程与状态 | 采纳 |
| 单轮 reconcile | 期望/观测对比、最小变更、可重入 | 采纳；同时展示 desired/observed |
| 数据库租约 + fencing | 单行 `supervisor_lease`、TTL、接管递增 token | 采纳；TTL 默认 5s |
| 计划预检 | `TaskPlan.preflight`，fatal 阻断启动 | 采纳 |
| 运行期限定重写 | 白名单占位符 + 重渲染，不重算计划 | 采纳；参数不兼容时 re-plan |
| 源池与协议探测 | `priority/ordinal`、分协议探测、单轮预算 2000ms | 采纳 |
| 编码参数版本化 | `name@N` 不可变、裸名钉最新并写回 | 采纳 |
| HLS 连续性 | `append_list`、`omit_endlist`、epoch 起始 | 采纳 |
| 每输出独立进程 | 默认按参数合并为转码单元 | 不采纳为默认；`per-output` 作为可选模式 |
| 单仓多模块共享 supervisor | 每个子系统独立安装、独立状态库 | 不采纳 |
| 参考实现的管理台 | 按本目录 [03-ui-design.md](03-ui-design.md) 重建 | 不采纳 |
| 水印/服务访问/访问控制 | 本设计补齐并纳入验收 | 参考实现未完成 |

结论：可借鉴的是“计划与执行分离、状态库权威、单轮对账、受限重写、可观测”这些结构；具体代码、页面与模块耦合不进入本子系统。

## 11. 非目标

- 对外分发、鉴权播放、CDN。
- mediamtx / go2rtc：不安装、不集成、不调用；分发子系统负责。
- 录制计划、回看、点播索引。
- 多节点调度、多租户。
- 把复杂监控栈作为运行依赖；外部监控只能是可选增强，通知渠道由 spug 负责。
- 完整的旧管理页面复刻（先 CLI 与最小 API，UI 后续）。
