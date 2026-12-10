# 09 运维接入：spug 监控（HTTP 探针）

> 面向运维：把 `live-transcoder` 的只读监控接口接进 spug 的「监控 → HTTP 监控」。
> 代码依据（2026-12-09 核对）：`src/Http/HttpKernel.php` 的 `handleApi()`（约 512–565 行）、`authorize()`（约 2274–2296 行）、`healthPayload()`/`metricsPayload()`；`src/Kernel/AlertEvaluator.php`。
> 本系统只提供接口与实时告警计算；**短信/邮件/IM 通知、告警落库与历史曲线由 spug 负责**。

---

## 1. 接口清单

正式前缀是 `/admin/api/v1/*`（管理面）。旧前缀 `/api/v1/*` 作为兼容别名保留给已有脚本，**新接入一律用 `/admin/api/v1/*`**。

| 接口 | 方法 | 鉴权 | 用途 |
|---|---|---|---|
| `/admin/api/v1/health` | GET | **不需要** token | 存活/完整性/daemon 租约/频道计数 |
| `/admin/api/v1/metrics` | GET | 需要 | 频道、任务、磁盘、host、每频道健康与质量的快照 |
| `/admin/api/v1/alerts` | GET | 需要 | 当前告警明细 + 计数 |
| `/admin/api/v1/alert/check` | GET 或 POST | 需要 | 供外部监控轮询：**有 critical 时返回 503** |

默认监听端口 `18100`（`TVA_SITE_PORT` 可改），下例统一写 `http://10.0.0.10:18100`。

## 2. 鉴权：`X-API-Token` 与 `Bearer` 的区别

两种写法等价，服务端都校验同一个 API token：

- 标准写法：`Authorization: Bearer <token>`
- spug 等只需填一个自定义请求头时：`X-API-Token: <token>`

规则（按代码）：

1. 先读 `Authorization: Bearer ...`；**两者同时出现时以 Bearer 为准**。
2. 只有 Bearer 缺失或为空时才读 `X-API-Token`。
3. 两种都不带时，若浏览器已登录管理台且是只读方法，也放行；**改数据的请求还需要 `X-CSRF-Token`**（spug 不要用这种路径）。
4. token 取值来源（`ApiToken::resolve()`）：`TVA_API_TOKEN` 环境变量 → `var/state/api-token.txt`（安装脚本随机生成、`0600`）→ 仅 `TVA_ENV=dev` 时用 `dev-token`。
5. token 与管理台登录口令完全分离，互不复用。

## 3. 状态码语义

| 接口 | 200 | 其他 |
|---|---|---|
| `/health` | daemon 正常且状态 `ok` → 200 | **503**：degraded（状态库完整性非 ok）或 daemon 离线；body 带 `data.status` 与 `data.reason`（`integrity_*` / `daemon_offline`） |
| `/metrics` | 200 | 401 未带/带错 token |
| `/alerts` | 200（无告警时 `alerts: []`、`counts.total = 0`） | 401 |
| `/alert/check` | 200，且 `ok=true`、`counts.critical=0`（**只有 warning 也是 200**，`status=warning`） | **503**：`ok=false`、`status=alerting`、`counts.critical>0`；401；方法不是 GET/POST 时 405 |

> **`/health` 的状态码契约**：按 `shared/README.md` 第 7 节，正常 200、异常 503，body 保留 `data.status` 与 `data.reason` 便于定位；已由 **T4-68（`bf457de`）** 实现。真跑证据：daemon 正常 → 200；停掉 daemon → 503；恢复后 200。
> 站点整体不可达时由 spug 记为连接失败，不会拿到 503。

## 4. 响应示例

`GET /admin/api/v1/health`（免 token；正常 → 200）：

```json
{
  "ok": true,
  "data": {
    "status": "ok",
    "reason": "",
    "time": 1765000000,
    "daemon": true,
    "integrity": "ok",
    "channels": {"total": 3, "running": 2, "degraded": 0, "failed": 0, "stopped": 1}
  }
}
```

daemon 离线或完整性异常时：HTTP **503**，`ok=false`，例如 `data.status="degraded"`、`data.reason="daemon_offline"` 或 `"integrity_..."`。

`GET /admin/api/v1/alert/check`（带 token，有 critical 时）：

```json
{
  "ok": false,
  "status": "alerting",
  "time": 1765000000,
  "counts": {"critical": 1, "warning": 2, "total": 3},
  "alerts": [
    {"level": "critical", "rule": "channel.failed", "target": "cctv1", "message": "频道处于 FAILED 状态", "since": 1764999990}
  ]
}
```

无 critical 时：`ok=true`、`status="ok"`、`counts.critical=0`，HTTP 200；`warning` 仍会出现在 `counts.warning` 与 `alerts[]` 里。

`GET /admin/api/v1/metrics`：`data` 含 `status/daemon/integrity/channels/tasks/disk/host/details[]`，`details[]` 每项有 `name/observed/desired/health/quality`。

## 5. 在 spug 里怎么配

路径：**监控 → HTTP 监控 → 新建**。建议建两条：

### A. 告警探针（主监控，按状态码）

| 项 | 取值 |
|---|---|
| 监控地址 | `http://10.0.0.10:18100/admin/api/v1/alert/check` |
| 请求方式 | GET |
| 自定义请求头 | `X-API-Token: <token>` |
| 周期 | 60s |
| 超时 | 5s（跨机房可 10s） |
| 匹配状态码 | 200 |
| 判定 | 非 200 即告警（critical 时是 503） |
| 告警阈值 | 连续 2 次失败再告警，避免单次抖动 |

### B. 存活/健康探针（`/health`）

| 项 | 取值 |
|---|---|
| 监控地址 | `http://10.0.0.10:18100/admin/api/v1/health` |
| 周期/超时 | 60s / 5s |
| 匹配状态码 | 200 正常、503 异常（直接用状态码，`reason` 在 body 里便于定位） |
| 内容匹配（可选） | 想区分「完整性降级」与「daemon 离线」，可匹配 `"reason":"daemon_offline"` 等；一般不必 |

通知：**告警接收人、通知渠道（短信/邮件/钉钉/企业微信）、重复提醒与恢复通知都在 spug 侧配置**，本系统不发通知。

## 6. 自检与排错

```bash
# 免 token 自检
curl -sS -m 5 http://10.0.0.10:18100/admin/api/v1/health | head -c 400; echo

# 带 token 自检（-w 打印状态码）
curl -sS -m 5 -o /tmp/check.json -w '%{http_code}\n' \
  -H "X-API-Token: $TVA_API_TOKEN" \
  http://10.0.0.10:18100/admin/api/v1/alert/check
cat /tmp/check.json
```

排错对照：

| 现象 | 含义 | 处理 |
|---|---|---|
| 401 + `令牌未配置` | 没有 `TVA_API_TOKEN`，也没有 `var/state/api-token.txt` | 运行安装脚本生成 token，或设置环境变量 |
| 401 + `令牌无效（长度不足 8 位）` | 令牌文件被写成弱值，按未配置处理 | 重新生成 ≥8 位随机 token |
| 401 + `请提供 Bearer Token 或登录管理台` | 带了 token 但值不对（或头名写错） | 核对 spug 自定义头名拼写与 token 值；注意 Bearer 与 `X-API-Token` 同时存在时以 Bearer 为准 |
| 503（仅 `/alert/check`） | 有 critical 告警 | `GET /alerts` 看明细；频道 FAILED 或 daemon 离线最常见 |
| 503（`/health`） | daemon 离线 / 状态库完整性非 ok | 看 body 的 `data.status`、`data.reason`（`daemon_offline` / `integrity_*`）、`data.daemon`；查 daemon 与状态库 |
| 405 | 方法不对 | 用 GET（POST 也支持，但无 body 要求） |
| 连不上/超时 | Web 服务未运行或端口/防火墙不对 | 检查服务状态与 `TVA_SITE_PORT` |

token 轮换后记得同步改 spug 的自定义请求头。

## 7. 边界

- 本系统不实现短信/邮件/IM 通知，也不维护告警历史；spug 负责通知与通知记录。
- `/alerts`、`/metrics` 是**实时快照**，不是时序库；要曲线请在 spug 侧按周期采集或另接监控体系。
- `shared/monitor` 的采集/规则引擎/历史曲线尚未实现（见 02 的 M5 与「待验证清单」）。
- `/health` 的 200/503 契约已实现（**T4-68**，`bf457de`）：daemon 正常 200、degraded/daemon 离线 503，body 带 `status`/`reason`。改契约时需同步更新本文第 3、4、5、6 节与 spug 配置。
- 授权（`10-license.md`，未实现，B 方案）：未授权时 `/health` 仍可访问并在 body 带 `license` 状态，供 spug 继续监控；其余管理 API 返回 403 `license.required`，启动新任务被拒绝，已运行频道继续出流。实现后本节与第 3 节需同步。
