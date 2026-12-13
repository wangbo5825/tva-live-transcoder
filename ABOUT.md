# About — TVATA Live Transcoder

本文件是 GitHub 仓库「About」面板与对外介绍的取词来源。修改这里的文案后再同步到 GitHub。

## Repository description（GitHub About，≤350 字符）

Linux live transcoding and HLS publishing subsystem for the TVATA streaming platform —
built on the original TVATA streaming server architecture. Apache-2.0 community core,
proprietary plugins for the commercial edition.

## 仓库简介（中文）

TVATA 流媒体平台的 Linux 直播转码与 HLS 发布子系统，沿用原 TVATA 流媒体服务器架构。
社区版以 Apache 2.0 开源，商用能力以闭源插件提供。

## Topics（GitHub topics）

```
live-streaming
transcoding
hls
ffmpeg
rtsp
rtmp
srt
frankenphp
php
streaming-server
video
broadcast
apache-2-0
```

## 一句话介绍（英文）

A Linux live-transcoding subsystem that ingests RTSP/RTMP/SRT/HTTP/UDP and publishes HLS,
with a single-owner task runtime, control plane, web console and install/upgrade tooling.

## 一句话介绍（中文）

接入 RTSP/RTMP/SRT/HTTP/UDP 并输出 HLS 的 Linux 直播转码子系统，具备单一状态持有者的任务运行时、
控制面、管理台与安装升级工具。

## 详细介绍（英文，用于文章/社交）

TVATA Live Transcoder is the live-transcoding subsystem of the TVATA streaming platform. It
follows the original TVATA streaming server architecture: one supervisor process owns the
state database and every worker process, all writes go through a single control plane, and
running processes are continuously reconciled against the desired configuration instead of
being trusted. That model gives predictable restarts, bounded failure handling (backoff and
circuit breaking), orphan reclamation and observable state end to end.

The community edition covers single-rendition CPU transcoding to HLS, channel lifecycle,
preflight and dry-run, on-demand transcoding, scheduled restarts, access rules for the admin
surface, health and metrics endpoints, and a zero-argument installer with upgrade, rollback
and verify. The commercial edition adds GPU acceleration, ABR laddering, multi-input
failover, runtime hooks, advanced watermarks, access policies, quality history, RBAC,
encrypted streams and high availability through signed closed-source plugins.

## 详细介绍（中文）

TVATA 直播转码器是 TVATA 流媒体平台的直播转码子系统。它采用原 TVATA 流媒体服务器架构：
单一守护进程持有状态库与全部工作进程，所有写操作经统一控制面，运行中的进程持续按期望状态
收敛而不是被信任。这一模型带来可预期的重启、有界的失败处理（退避与熔断）、孤儿进程回收，
以及端到端可观测的运行状态。

社区版覆盖单码率 CPU 转 HLS、频道生命周期、预检与 dry-run、按需转码、定期重启、
管理面访问规则、健康与指标接口，以及零参数安装与升级、回滚、校验。
商用版通过签名闭源插件提供 GPU 硬编、ABR 多码率、多输入故障切换、运行期钩子、
高级水印、访问策略、质量历史、RBAC、加密流与高可用。

## Links

- Documentation: [`docs/`](docs/)
- Operations: [`09-operations.md`](09-operations.md)
- License: [`LICENSE`](LICENSE) · [`NOTICE`](NOTICE)
- Commercial licensing: wangbo@tvata.com

## 同步到 GitHub

```bash
gh repo edit wangbo5825/tva-live-transcoder \
  --description "Linux live transcoding and HLS publishing subsystem for the TVATA streaming platform — built on the original TVATA streaming server architecture. Apache-2.0 community core, proprietary plugins for the commercial edition." \
  --add-topic live-streaming --add-topic transcoding --add-topic hls --add-topic ffmpeg \
  --add-topic rtsp --add-topic rtmp --add-topic srt --add-topic frankenphp \
  --add-topic php --add-topic streaming-server --add-topic video --add-topic broadcast \
  --add-topic apache-2-0
```
