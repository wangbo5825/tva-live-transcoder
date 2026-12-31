<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

use PDO;

final class Migrator
{
    public function up(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS channels (
    name            TEXT PRIMARY KEY,
    type            TEXT NOT NULL,
    digest          TEXT NOT NULL,
    enabled         INTEGER NOT NULL DEFAULT 0,
    desired_state   TEXT NOT NULL DEFAULT 'off',
    observed_state  TEXT NOT NULL DEFAULT 'STOPPED',
    updated_at      INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS tasks (
    id              TEXT PRIMARY KEY,
    channel         TEXT NOT NULL,
    role            TEXT NOT NULL,
    state           TEXT NOT NULL DEFAULT 'PENDING',
    desired_state   TEXT NOT NULL DEFAULT 'on',
    spec_hash       TEXT NOT NULL,
    pid             INTEGER,
    pgid            INTEGER,
    start_ticks     INTEGER,
    boot_id         TEXT,
    attempts        INTEGER NOT NULL DEFAULT 0,
    next_attempt_at INTEGER,
    queued_at       INTEGER,
    last_progress_at INTEGER,
    stall_since     INTEGER,
    next_restart_at INTEGER,
    run_id          TEXT,
    output_kind     TEXT,
    output_target   TEXT,
    stall_timeout   INTEGER,
    preview_retention INTEGER,
    storage_type    TEXT,
    storage_max_bytes INTEGER,
    updated_at      INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_tasks_channel ON tasks(channel);

CREATE TABLE IF NOT EXISTS task_runs (
    id              TEXT PRIMARY KEY,
    task_id         TEXT NOT NULL,
    attempt         INTEGER NOT NULL,
    state           TEXT NOT NULL,
    pid             INTEGER,
    pgid            INTEGER,
    start_ticks     INTEGER,
    boot_id         TEXT,
    started_at      INTEGER NOT NULL,
    ended_at        INTEGER,
    exit_code       INTEGER,
    exit_signal     INTEGER,
    argv_digest     TEXT,
    log_path        TEXT
);
CREATE INDEX IF NOT EXISTS idx_runs_task ON task_runs(task_id, started_at);

CREATE TABLE IF NOT EXISTS task_events (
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
CREATE INDEX IF NOT EXISTS idx_events_channel_at ON task_events(channel, at);

CREATE TABLE IF NOT EXISTS control_audit (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id      TEXT NOT NULL,
    actor           TEXT NOT NULL,
    action          TEXT NOT NULL,
    channel         TEXT,
    result          TEXT NOT NULL,
    code            TEXT,
    detail          TEXT,
    at              INTEGER NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_control_request ON control_audit(request_id);

CREATE TABLE IF NOT EXISTS source_pool (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    url             TEXT NOT NULL,
    priority        INTEGER NOT NULL DEFAULT 0,
    ordinal         INTEGER NOT NULL DEFAULT 0,
    disabled        INTEGER NOT NULL DEFAULT 0,
    last_probe_at   INTEGER,
    probe_ms        INTEGER,
    switched_away_at INTEGER,
    fail_count      INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_source_channel_url ON source_pool(channel, url);

CREATE TABLE IF NOT EXISTS plan_snapshots (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    digest          TEXT NOT NULL,
    plan_json       TEXT NOT NULL,
    created_at      INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_plan_channel ON plan_snapshots(channel, created_at);

CREATE TABLE IF NOT EXISTS stream_health_samples (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    output          TEXT,
    at              INTEGER NOT NULL,
    stall_ms        INTEGER NOT NULL,
    state           TEXT,
    bitrate_kbps    INTEGER,
    progress_bytes  INTEGER
);
CREATE INDEX IF NOT EXISTS idx_health_channel_at ON stream_health_samples(channel, at);

CREATE TABLE IF NOT EXISTS quality_samples (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    output          TEXT,
    at              INTEGER NOT NULL,
    ok              INTEGER NOT NULL,
    checks_json     TEXT NOT NULL,
    detail          TEXT
);
CREATE INDEX IF NOT EXISTS idx_quality_channel_at ON quality_samples(channel, at);

CREATE TABLE IF NOT EXISTS supervisor_lease (
    id              INTEGER PRIMARY KEY CHECK (id = 1),
    owner           TEXT NOT NULL,
    pid             INTEGER NOT NULL,
    acquired_at     INTEGER NOT NULL,
    updated_at      INTEGER NOT NULL,
    expires_at      INTEGER NOT NULL,
    fencing_token   INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS health_aggregates (
    channel         TEXT NOT NULL,
    output          TEXT,
    window_seconds  INTEGER NOT NULL,
    bucket_start    INTEGER NOT NULL,
    samples         INTEGER NOT NULL DEFAULT 0,
    min_factor      REAL,
    max_factor      REAL,
    avg_factor      REAL,
    avg_value       REAL,
    warn_count      INTEGER NOT NULL DEFAULT 0,
    bad_count       INTEGER NOT NULL DEFAULT 0,
    critical_count  INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (channel, output, window_seconds, bucket_start)
);
CREATE INDEX IF NOT EXISTS idx_agg_channel_time ON health_aggregates(channel, window_seconds, bucket_start);

-- T4-90：频道更新历史（轻量，采样/切片更新/播放列表更新/异常/重启/清理/暂停恢复/源切换）。
CREATE TABLE IF NOT EXISTS stream_update_history (
    id                      INTEGER PRIMARY KEY AUTOINCREMENT,
    channel                 TEXT NOT NULL,
    at                      INTEGER NOT NULL,
    kind                    TEXT NOT NULL,
    latest_seq              INTEGER,
    playlist_entries        INTEGER,
    actual_segment_duration REAL,
    update_age_ms           INTEGER,
    cache_bytes             INTEGER,
    status                  TEXT,
    note                    TEXT
);
CREATE INDEX IF NOT EXISTS idx_update_history_channel_at ON stream_update_history(channel, at);
CREATE TABLE IF NOT EXISTS incident_logs (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    channel         TEXT NOT NULL,
    task_id         TEXT,
    run_id          TEXT,
    reason          TEXT NOT NULL,
    exit_code       INTEGER,
    exit_signal     INTEGER,
    log_path        TEXT,
    head            TEXT,
    tail            TEXT,
    bytes           INTEGER NOT NULL DEFAULT 0,
    created_at      INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_incident_channel ON incident_logs(channel, created_at);
CREATE TABLE IF NOT EXISTS host_metrics_samples (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    at              INTEGER NOT NULL,
    cpu_pct         REAL,
    mem_pct         REAL,
    mem_used_bytes  INTEGER,
    mem_total_bytes INTEGER,
    disk_pct        REAL,
    net_rx_bps      REAL,
    net_tx_bps      REAL,
    net_link_pct    REAL,
    net_link_available INTEGER,
    gpu_pct         REAL,
    gpu_mem_used_mb REAL,
    gpu_mem_total_mb REAL,
    gpu_available   INTEGER,
    extra           TEXT
);
CREATE INDEX IF NOT EXISTS idx_host_metrics_samples_at ON host_metrics_samples(at);

-- BL-10（2026-12-30）：系统 API Key；只保存 sha256 哈希，明文只在创建/轮换时返回一次。
CREATE TABLE IF NOT EXISTS api_keys (
    id              TEXT PRIMARY KEY,
    name            TEXT NOT NULL,
    prefix          TEXT NOT NULL,
    secret_hash     TEXT NOT NULL,
    scopes          TEXT NOT NULL DEFAULT 'channels:read',
    created_at      INTEGER NOT NULL,
    expires_at      INTEGER,
    last_used_at    INTEGER,
    revoked_at      INTEGER,
    created_by      TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_api_keys_prefix ON api_keys(prefix);
SQL);
        $this->ensureTaskColumns($pdo);
        $this->ensureTaskRunColumns($pdo);
        $this->ensureSourcePoolColumns($pdo);
        $this->ensureHealthColumns($pdo);
        $this->ensureChannelId($pdo);
        $this->ensureChannelLifecycleColumns($pdo);
        $this->ensureIncidentColumns($pdo);
        $this->ensureStorageColumns($pdo);
        $this->ensureQuarantineRetryWindow($pdo);
    }

    /**
     * T4-77：运行记录补充最终 argv、退出原因、本次日志级别与是否完整记录。
     * 历史运行保持 NULL（接口标 argv_recorded=false，不拿当前计划冒充）。
     */
    private function ensureTaskRunColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(task_runs)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        $columns = [
            'argv' => 'TEXT',
            'exit_reason' => 'TEXT',
            'log_level' => 'TEXT',
            'log_full' => 'INTEGER',
        ];
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE task_runs ADD COLUMN {$name} {$definition}");
            }
        }
    }

    /**
     * W70/T4-46：tmpfs 存储保护状态（频道暂停标记）与任务级存储标签（保留期、优先级）。
     */
    private function ensureStorageColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(channels)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        foreach ([
            'storage_paused' => 'INTEGER NOT NULL DEFAULT 0',
            'storage_paused_at' => 'INTEGER',
        ] as $name => $type) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE channels ADD COLUMN {$name} {$type}");
            }
        }
    }

    /**
     * W58：旧版本留下的 QUARANTINED 任务 next_attempt_at 为 NULL，永远等不到半开重试。
     * 迁移时补一个“迁移时间 + 默认熔断窗口（15m）”的值，让无人值守的升级也能自动恢复；
     * 并写一条事件留痕（只处理一次：补过以后 next_attempt_at 不再为 NULL）。
     */
    private function ensureQuarantineRetryWindow(PDO $pdo): void
    {
        $window = 900; // 默认 RestartPolicy::circuitOpenMs=900000
        $now = time();
        $rows = $pdo->query(
            "SELECT id, channel FROM tasks WHERE state = 'QUARANTINED' AND (next_attempt_at IS NULL OR next_attempt_at = 0)"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return;
        }
        $update = $pdo->prepare('UPDATE tasks SET next_attempt_at = :at, updated_at = :now WHERE id = :id');
        $event = $pdo->prepare(
            "INSERT INTO task_events (task_id, channel, kind, from_state, to_state, reason, detail, at)
             VALUES (:task, :channel, 'task.quarantine.backfill', 'QUARANTINED', 'QUARANTINED', 'migration', :detail, :at)"
        );
        foreach ($rows as $row) {
            $at = $now + $window;
            $update->execute([':at' => $at, ':now' => $now, ':id' => (string)$row['id']]);
            $event->execute([
                ':task' => (string)$row['id'],
                ':channel' => (string)$row['channel'],
                ':detail' => 'next_attempt_at=' . $at . ' window=' . $window . 's（旧版本隔离无窗口，补齐半开重试）',
                ':at' => $now,
            ]);
        }
    }

    /**
     * T6-02 按需转码：频道级活动时间与空闲起点。
     */
    private function ensureChannelLifecycleColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(channels)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        foreach (['last_activity_at' => 'INTEGER', 'idle_since' => 'INTEGER'] as $name => $type) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE channels ADD COLUMN {$name} {$type}");
            }
        }
    }

    /**
     * 故障快照字节语义（T4-58）：原日志大小与实际抓取字节数分开记录。
     */
    private function ensureIncidentColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(incident_logs)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        foreach (['log_bytes' => 'INTEGER NOT NULL DEFAULT 0', 'snapshot_bytes' => 'INTEGER NOT NULL DEFAULT 0'] as $name => $type) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE incident_logs ADD COLUMN {$name} {$type}");
            }
        }
    }

    /**
     * 质量字段（T4-26/T4-28）：样本指标与任务质量状态。
     */
    private function ensureHealthColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(stream_health_samples)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        foreach (['metric' => 'TEXT', 'value' => 'REAL', 'threshold' => 'REAL', 'factor' => 'REAL'] as $name => $type) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE stream_health_samples ADD COLUMN {$name} {$type}");
            }
        }
        $taskColumns = [];
        foreach ($pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $taskColumns[(string)$row['name']] = true;
        }
        $quality = [
            'segment_duration' => 'INTEGER',
            'preview_interval' => 'INTEGER',
            'quality_state' => 'TEXT',
            'quality_metric' => 'TEXT',
            'quality_value' => 'REAL',
            'quality_threshold' => 'REAL',
            'quality_factor' => 'REAL',
            'quality_updated_at' => 'INTEGER',
            'quality_high' => 'INTEGER',
            'quality_low' => 'INTEGER',
        ];
        foreach ($quality as $name => $type) {
            if (!isset($taskColumns[$name])) {
                $pdo->exec("ALTER TABLE tasks ADD COLUMN {$name} {$type}");
            }
        }
    }

    /**
     * 频道 ID：新增列 + 历史回填 + 唯一索引（T4-31/32）。
     */
    private function ensureChannelId(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(channels)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        if (!isset($existing['channel_id'])) {
            $pdo->exec('ALTER TABLE channels ADD COLUMN channel_id TEXT');
        }

        $rows = $pdo->query('SELECT name, channel_id FROM channels ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        $taken = [];
        foreach ($rows as $row) {
            $cid = (string)($row['channel_id'] ?? '');
            if ($cid !== '') {
                $taken[$cid] = true;
            }
        }
        $update = $pdo->prepare('UPDATE channels SET channel_id = :cid WHERE name = :name');
        foreach ($rows as $row) {
            if ((string)($row['channel_id'] ?? '') !== '') {
                continue;
            }
            $cid = \Streaming\Kernel\ChannelId::derive(
                (string)$row['name'],
                static fn (string $candidate): bool => isset($taken[$candidate])
            );
            $taken[$cid] = true;
            $update->execute([':cid' => $cid, ':name' => $row['name']]);
        }
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_channels_channel_id ON channels(channel_id)');
    }

    /**
     * 源池扩展列（T3-07）：抑制截止、每源退避、最近失败原因、探测状态。
     */
    private function ensureSourcePoolColumns(PDO $pdo): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(source_pool)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        $columns = [
            'suppress_until' => 'INTEGER',
            'next_retry_at' => 'INTEGER',
            'last_state' => 'TEXT',
            'last_reason' => 'TEXT',
            'last_protocol' => 'TEXT',
            'skipped' => 'INTEGER NOT NULL DEFAULT 0',
        ];
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE source_pool ADD COLUMN {$name} {$definition}");
            }
        }
    }

    private function ensureTaskColumns(PDO $pdo): void    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(tasks)')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[(string)$row['name']] = true;
        }
        $columns = [
            'run_id' => 'TEXT',
            'output_kind' => 'TEXT',
            'output_target' => 'TEXT',
            'stall_timeout' => 'INTEGER',
            'preview_retention' => 'INTEGER',
            'storage_type' => 'TEXT',
            'storage_max_bytes' => 'INTEGER',
            // T3-07：源池切源状态。
            'active_source_id' => 'INTEGER',
            'failover_count' => 'INTEGER NOT NULL DEFAULT 0',
            'source_down_since' => 'INTEGER',
            // T6-03：multi-pass 的 passlog 前缀（第二遍结束清理）。
            'passlog' => 'TEXT',
            // T6-04：批处理任务（缩略图/雪碧图/multi-pass 第一遍），成功即 EXITED_OK，不参与频道状态聚合。
            'batch' => 'INTEGER NOT NULL DEFAULT 0',
            // W66：过期切片兜底清理的保留窗口参数（list + deleteThreshold）× segment。
            'list_size' => 'INTEGER',
            'delete_threshold' => 'INTEGER',
            // W70/T4-46：tmpfs 存储保留期（秒）与频道优先级（低优先级频道在 95% 保护时先暂停）。
            'storage_max_age' => 'INTEGER',
            'priority' => 'INTEGER',
            // T4-82：预览/雪碧图目录（内存输出默认落磁盘，清理任务据此定位）。
            'preview_dir' => 'TEXT',
        ];
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) {
                $pdo->exec("ALTER TABLE tasks ADD COLUMN {$name} {$definition}");
            }
        }
    }
}
