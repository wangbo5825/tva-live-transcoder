# Changelog

All notable changes to TVATA Live Transcoder are documented here.
Version status, verification results and known limitations live in this file and in
release notes — not in the README.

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
