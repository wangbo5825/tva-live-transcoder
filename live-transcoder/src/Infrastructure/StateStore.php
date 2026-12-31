<?php

declare(strict_types=1);

namespace Streaming\Infrastructure;

use PDO;
use Streaming\Kernel\RunOutput;

final class StateStore
{
    private function __construct(
        private readonly PDO $pdo,
        private readonly string $path,
    ) {}

    public static function open(string $path): self
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=5000');
        $pdo->exec('PRAGMA foreign_keys=ON');
        (new Migrator())->up($pdo);
        return new self($pdo, $path);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function now(): int
    {
        return time();
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this->pdo);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{owner:string,token:int,expires_at:int}|null
     */
    public function leaseAcquire(string $owner, int $ttlSeconds): ?array
    {
        $now = $this->now();
        return $this->transaction(function (PDO $pdo) use ($owner, $ttlSeconds, $now): ?array {
            $stmt = $pdo->prepare('SELECT * FROM supervisor_lease WHERE id = 1');
            $stmt->execute();
            $row = $stmt->fetch();

            if ($row === false) {
                $token = 1;
                $insert = $pdo->prepare(
                    'INSERT INTO supervisor_lease (id, owner, pid, acquired_at, updated_at, expires_at, fencing_token)
                     VALUES (1, :owner, :pid, :now, :now, :expires, :token)'
                );
                $insert->execute([
                    ':owner' => $owner,
                    ':pid' => getmypid(),
                    ':now' => $now,
                    ':expires' => $now + $ttlSeconds,
                    ':token' => $token,
                ]);
                return ['owner' => $owner, 'token' => $token, 'expires_at' => $now + $ttlSeconds];
            }

            $expired = (int)$row['expires_at'] <= $now;
            // 同主机且原进程已不存在：视为崩溃/强杀残留，允许立即接管（不必等 TTL 到期）。
            // 仅 Linux 用 /proc 判断，避免 Windows 无 /proc 时误判活锁。
            $stale = false;
            if (!$expired && $row['owner'] !== $owner && DIRECTORY_SEPARATOR === '/') {
                $ownerHost = explode(':', (string)$row['owner'], 2)[0] ?? '';
                $ownerPid = (int)($row['pid'] ?? 0);
                if ($ownerHost === gethostname() && $ownerPid > 0 && !is_dir('/proc/' . $ownerPid)) {
                    $stale = true;
                }
            }
            if (!$expired && !$stale && $row['owner'] !== $owner) {
                return null;
            }

            $token = ($expired || $stale) ? ((int)$row['fencing_token'] + 1) : (int)$row['fencing_token'];
            $update = $pdo->prepare(
                'UPDATE supervisor_lease
                 SET owner = :owner, pid = :pid, acquired_at = :now, updated_at = :now,
                     expires_at = :expires, fencing_token = :token
                 WHERE id = 1'
            );
            $update->execute([
                ':owner' => $owner,
                ':pid' => getmypid(),
                ':now' => $now,
                ':expires' => $now + $ttlSeconds,
                ':token' => $token,
            ]);
            return ['owner' => $owner, 'token' => $token, 'expires_at' => $now + $ttlSeconds];
        });
    }

    public function leaseRenew(string $owner, int $token, int $ttlSeconds): bool
    {
        $now = $this->now();
        $stmt = $this->pdo->prepare(
            'UPDATE supervisor_lease
             SET updated_at = :now, expires_at = :expires
             WHERE id = 1 AND owner = :owner AND fencing_token = :token'
        );
        $stmt->execute([
            ':now' => $now,
            ':expires' => $now + $ttlSeconds,
            ':owner' => $owner,
            ':token' => $token,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function leaseRelease(string $owner, int $token): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE supervisor_lease SET expires_at = 0, updated_at = :now
             WHERE id = 1 AND owner = :owner AND fencing_token = :token'
        );
        $stmt->execute([':now' => $this->now(), ':owner' => $owner, ':token' => $token]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function leaseInfo(): ?array
    {
        $stmt = $this->pdo->query('SELECT * FROM supervisor_lease WHERE id = 1');
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function upsertChannel(string $name, string $type, string $digest, bool $enabled, ?string $channelId = null): void
    {
        if ($channelId === null || $channelId === '') {
            $taken = [];
            foreach ($this->listChannels() as $channel) {
                $cid = (string)($channel['channel_id'] ?? '');
                if ($cid !== '') {
                    $taken[$cid] = true;
                }
            }
            $channelId = \Streaming\Kernel\ChannelId::derive($name, static fn (string $candidate): bool => isset($taken[$candidate]));
        }
        $now = $this->now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO channels (name, type, digest, enabled, desired_state, observed_state, channel_id, updated_at)
             VALUES (:name, :type, :digest, :enabled, :desired, :observed, :channel_id, :now)
             ON CONFLICT(name) DO UPDATE SET
                type = excluded.type,
                digest = excluded.digest,
                enabled = excluded.enabled,
                channel_id = COALESCE(NULLIF(channels.channel_id, \'\'), excluded.channel_id),
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            ':name' => $name,
            ':type' => $type,
            ':digest' => $digest,
            ':enabled' => $enabled ? 1 : 0,
            ':desired' => $enabled ? 'on' : 'off',
            ':observed' => 'STOPPED',
            ':channel_id' => $channelId,
            ':now' => $now,
        ]);
    }

    public function setDesiredState(string $name, string $desired): void
    {
        $stmt = $this->pdo->prepare('UPDATE channels SET desired_state = :desired, updated_at = :now WHERE name = :name');
        $stmt->execute([':desired' => $desired, ':now' => $this->now(), ':name' => $name]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getChannel(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM channels WHERE name = :name');
        $stmt->execute([':name' => $name]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listChannels(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM channels ORDER BY name');
        return $stmt->fetchAll();
    }

    public function setObservedState(string $name, string $state): void
    {
        $stmt = $this->pdo->prepare('UPDATE channels SET observed_state = :state, updated_at = :now WHERE name = :name');
        $stmt->execute([':state' => $state, ':now' => $this->now(), ':name' => $name]);
    }

    /**
     * T6-02：记录一次播放/控制请求活动。只前进不后退（并发请求不会把时间写小），并清除空闲标记。
     */
    public function touchActivity(string $name, ?int $at = null): void
    {
        $at = $at ?? $this->now();
        $stmt = $this->pdo->prepare(
            'UPDATE channels
                SET last_activity_at = CASE
                        WHEN last_activity_at IS NULL OR last_activity_at < :at THEN :at
                        ELSE last_activity_at
                    END,
                    idle_since = NULL
              WHERE name = :name'
        );
        $stmt->execute([':at' => $at, ':name' => $name]);
    }

    /**
     * T6-02：按需频道进入空闲（IDLE）：记下空闲起点，供界面显示与再次唤醒。
     */
    public function setIdle(string $name, ?int $since = null): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE channels SET observed_state = 'IDLE', idle_since = :since, updated_at = :now WHERE name = :name"
        );
        $stmt->execute([':since' => $since ?? $this->now(), ':now' => $this->now(), ':name' => $name]);
    }

    public function clearIdle(string $name): void
    {
        $stmt = $this->pdo->prepare('UPDATE channels SET idle_since = NULL WHERE name = :name');
        $stmt->execute([':name' => $name]);
    }

    /**
     * W70/T4-46：内存盘保护暂停/恢复（95% 紧急阈值时暂停低优先级频道，回落后自动恢复）。
     */
    public function setStoragePaused(string $name, bool $paused, ?int $at = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE channels SET storage_paused = :paused, storage_paused_at = :at, updated_at = :now WHERE name = :name'
        );
        $stmt->execute([
            ':paused' => $paused ? 1 : 0,
            ':at' => $paused ? ($at ?? $this->now()) : null,
            ':now' => $this->now(),
            ':name' => $name,
        ]);
    }

    /**
     * @return list<array<string,mixed>> 当前处于存储保护暂停状态的频道
     */
    public function listStoragePausedChannels(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM channels WHERE storage_paused = 1 ORDER BY name');
        return $stmt->fetchAll();
    }

    public function latestPlanDigest(string $channel): ?string
    {
        $stmt = $this->pdo->prepare('SELECT digest FROM plan_snapshots WHERE channel = :channel ORDER BY id DESC LIMIT 1');
        $stmt->execute([':channel' => $channel]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string)$value;
    }

    public function upsertTask(string $id, string $channel, string $role, string $desiredState, string $specHash): void
    {
        $now = $this->now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO tasks (id, channel, role, state, desired_state, spec_hash, attempts, updated_at)
             VALUES (:id, :channel, :role, \'PENDING\', :desired, :spec, 0, :now)
             ON CONFLICT(id) DO UPDATE SET
                channel = excluded.channel,
                role = excluded.role,
                desired_state = excluded.desired_state,
                spec_hash = excluded.spec_hash,
                updated_at = excluded.updated_at'
        );
        $stmt->execute([
            ':id' => $id,
            ':channel' => $channel,
            ':role' => $role,
            ':desired' => $desiredState,
            ':spec' => $specHash,
            ':now' => $now,
        ]);
    }

    /**
     * @param array<string,mixed> $fields
     */
    public function updateTask(string $id, array $fields): void
    {
        $allowed = [
            'state', 'desired_state', 'pid', 'pgid', 'start_ticks', 'boot_id',
            'attempts', 'next_attempt_at', 'queued_at', 'last_progress_at',
            'stall_since', 'next_restart_at', 'run_id',
            'output_kind', 'output_target', 'stall_timeout', 'preview_retention',
            'storage_type', 'storage_max_bytes', 'segment_duration', 'preview_interval',
            'quality_state', 'quality_metric', 'quality_value', 'quality_threshold',
            'quality_factor', 'quality_updated_at', 'quality_high', 'quality_low',
            'active_source_id', 'failover_count', 'source_down_since', 'passlog', 'batch',
            'list_size', 'delete_threshold',
            'storage_max_age', 'priority', 'preview_dir',
        ];
        $sets = [];
        $params = [':id' => $id, ':now' => $this->now()];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = "{$key} = :{$key}";
            $params[':' . $key] = $value;
        }
        $sets[] = 'updated_at = :now';
        $stmt = $this->pdo->prepare('UPDATE tasks SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getTask(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tasks WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listTasks(?string $channel = null): array
    {
        if ($channel === null) {
            $stmt = $this->pdo->query('SELECT * FROM tasks ORDER BY channel, role');
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM tasks WHERE channel = :channel ORDER BY role');
            $stmt->execute([':channel' => $channel]);
        }
        return $stmt->fetchAll();
    }

    public function deleteTask(string $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM tasks WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * 运行实例（task_runs），按频道查询，最新在前。供频道详情「运行实例」tab 使用。
     *
     * @return list<array<string,mixed>>
     */
    public function listRuns(?string $channel, int $limit = 50): array
    {
        $sql = 'SELECT r.* FROM task_runs r';
        $params = [];
        if ($channel !== null) {
            // 频道下的任务 id 形如 <channel>:<role>。
            $sql .= ' JOIN tasks t ON t.id = r.task_id';
            $sql .= ' WHERE t.channel = :channel';
            $params[':channel'] = $channel;
        }
        $sql .= ' ORDER BY r.started_at DESC LIMIT :limit';
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function startRun(
        string $taskId,
        int $attempt,
        ?int $pid,
        ?int $pgid,
        ?int $startTicks,
        ?string $bootId,
        string $argvDigest,
        string $logPath,
        ?array $argv = null,
        string $logLevel = '',
        ?bool $logFull = null,
    ): string {
        $id = 'run_' . bin2hex(random_bytes(8));
        $stmt = $this->pdo->prepare(
            'INSERT INTO task_runs (id, task_id, attempt, state, pid, pgid, start_ticks, boot_id, started_at, argv_digest, log_path, argv, log_level, log_full)
             VALUES (:id, :task, :attempt, \'RUNNING\', :pid, :pgid, :ticks, :boot, :now, :digest, :log, :argv, :level, :full)'
        );
        $stmt->execute([
            ':id' => $id,
            ':task' => $taskId,
            ':attempt' => $attempt,
            ':pid' => $pid,
            ':pgid' => $pgid,
            ':ticks' => $startTicks,
            ':boot' => $bootId,
            ':now' => $this->now(),
            ':digest' => $argvDigest,
            ':log' => $logPath,
            ':argv' => $argv === null ? null : (json_encode(array_values($argv), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]'),
            ':level' => $logLevel !== '' ? $logLevel : null,
            ':full' => $logFull === null ? null : ($logFull ? 1 : 0),
        ]);
        return $id;
    }

    public function finishRun(string $runId, string $state, ?int $exitCode, ?int $exitSignal): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE task_runs SET state = :state, ended_at = :now, exit_code = :code, exit_signal = :signal, exit_reason = :reason WHERE id = :id'
        );
        $stmt->execute([
            ':state' => $state,
            ':now' => $this->now(),
            ':code' => $exitCode,
            ':signal' => $exitSignal,
            ':reason' => RunOutput::exitReason($exitCode, $exitSignal, $state),
            ':id' => $runId,
        ]);
    }

    /**
     * T4-77：单次运行详情（含任务所属频道/角色/任务状态）。带频道校验，避免跨频道读取。
     *
     * @return array<string,mixed>|null
     */
    public function getRunForChannel(string $channel, string $runId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, t.channel AS channel, t.role AS role, t.state AS task_state,
                    t.attempts AS task_attempts, t.next_attempt_at AS task_next_attempt_at, t.batch AS task_batch
             FROM task_runs r JOIN tasks t ON t.id = r.task_id
             WHERE r.id = :id AND t.channel = :channel LIMIT 1'
        );
        $stmt->execute([':id' => $runId, ':channel' => $channel]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * T4-77：频道最近一次已结束的运行（排除预览/缩略图/雪碧图等辅助批处理）。
     *
     * @return array<string,mixed>|null
     */
    public function latestFinishedRunForChannel(string $channel): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, t.channel AS channel, t.role AS role, t.state AS task_state,
                    t.attempts AS task_attempts, t.next_attempt_at AS task_next_attempt_at, t.batch AS task_batch
             FROM task_runs r JOIN tasks t ON t.id = r.task_id
             WHERE t.channel = :channel AND r.state IN ('EXITED', 'STOPPED')
               AND COALESCE(t.batch, 0) = 0 AND t.role NOT IN ('preview', 'thumbnail', 'sprite')
             ORDER BY COALESCE(r.ended_at, r.started_at) DESC, r.rowid DESC LIMIT 1"
        );
        $stmt->execute([':channel' => $channel]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * T4-77：频道最近一次异常退出运行（非计划停止、非 0 退出或被信号终止）。
     *
     * @return array<string,mixed>|null
     */
    public function latestAbnormalRunForChannel(string $channel): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, t.channel AS channel, t.role AS role, t.state AS task_state,
                    t.attempts AS task_attempts, t.next_attempt_at AS task_next_attempt_at, t.batch AS task_batch
             FROM task_runs r JOIN tasks t ON t.id = r.task_id
             WHERE t.channel = :channel AND r.state = 'EXITED'
               AND ((r.exit_signal IS NOT NULL AND r.exit_signal > 0)
                    OR (r.exit_code IS NOT NULL AND r.exit_code <> 0)
                    OR (r.exit_code IS NULL AND r.exit_signal IS NULL))
               AND COALESCE(t.batch, 0) = 0 AND t.role NOT IN ('preview', 'thumbnail', 'sprite')
             ORDER BY COALESCE(r.ended_at, r.started_at) DESC, r.rowid DESC LIMIT 1"
        );
        $stmt->execute([':channel' => $channel]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * T4-77：日志清理保护——最近一次完成运行与最近一次异常运行的日志路径（按频道）。
     *
     * @return list<string>
     */
    public function protectedRunLogPaths(string $channel): array
    {
        $paths = [];
        foreach ([$this->latestFinishedRunForChannel($channel), $this->latestAbnormalRunForChannel($channel)] as $run) {
            if ($run === null) {
                continue;
            }
            $path = trim((string)($run['log_path'] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        return array_values(array_unique($paths));
    }

    /**
     * T4-77：所有运行中（state=RUNNING）实例日志路径，清理时绝不删除。
     *
     * @return list<string>
     */
    public function runningLogPaths(): array
    {
        $rows = $this->pdo->query(
            "SELECT log_path FROM task_runs WHERE state = 'RUNNING' AND log_path IS NOT NULL AND log_path <> ''"
        )->fetchAll();
        $paths = [];
        foreach ($rows as $row) {
            $path = trim((string)($row['log_path'] ?? ''));
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    public function addEvent(
        ?string $taskId,
        string $channel,
        string $kind,
        ?string $fromState = null,
        ?string $toState = null,
        ?string $reason = null,
        string $detail = '',
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO task_events (task_id, channel, kind, from_state, to_state, reason, detail, at)
             VALUES (:task, :channel, :kind, :from, :to, :reason, :detail, :now)'
        );
        $stmt->execute([
            ':task' => $taskId,
            ':channel' => $channel,
            ':kind' => $kind,
            ':from' => $fromState,
            ':to' => $toState,
            ':reason' => $reason,
            ':detail' => $detail,
            ':now' => $this->now(),
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listEvents(?string $channel = null, int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        if ($channel === null || $channel === '') {
            $stmt = $this->pdo->query('SELECT * FROM task_events ORDER BY id DESC LIMIT ' . $limit);
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM task_events WHERE channel = :channel ORDER BY id DESC LIMIT ' . $limit);
            $stmt->execute([':channel' => $channel]);
        }
        return $stmt->fetchAll();
    }

    /**
     * T4-90：频道更新历史（轻量）。
     *
     * @param array{latest_seq?:?int,playlist_entries?:?int,actual_segment_duration?:?float,update_age_ms?:?int,cache_bytes?:?int,status?:string,note?:string} $data
     */
    public function addUpdateHistory(string $channel, int $at, string $kind, array $data = []): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO stream_update_history
                (channel, at, kind, latest_seq, playlist_entries, actual_segment_duration, update_age_ms, cache_bytes, status, note)
             VALUES (:channel, :at, :kind, :seq, :entries, :duration, :age, :cache, :status, :note)'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':at' => $at,
            ':kind' => $kind,
            ':seq' => $data['latest_seq'] ?? null,
            ':entries' => $data['playlist_entries'] ?? null,
            ':duration' => $data['actual_segment_duration'] ?? null,
            ':age' => $data['update_age_ms'] ?? null,
            ':cache' => $data['cache_bytes'] ?? null,
            ':status' => (string)($data['status'] ?? 'unknown'),
            ':note' => (string)($data['note'] ?? ''),
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listUpdateHistory(string $channel, int $limit = 50, ?int $since = null, ?string $kind = null, int $offset = 0): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $where = ['channel = :channel'];
        $params = [':channel' => $channel];
        if ($since !== null && $since > 0) {
            $where[] = 'at >= :since';
            $params[':since'] = $since;
        }
        if ($kind !== null && $kind !== '') {
            $where[] = 'kind = :kind';
            $params[':kind'] = $kind;
        }
        $sql = 'SELECT * FROM stream_update_history WHERE ' . implode(' AND ', $where)
            . ' ORDER BY at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** T4-90：每频道保留最近 24 小时且最多 500 条（先到先删）。 */
    public function pruneUpdateHistory(string $channel, int $retentionSeconds = 86400, int $keep = 500, ?int $now = null): int
    {
        $now ??= $this->now();
        $deleted = 0;
        if ($retentionSeconds > 0) {
            $stmt = $this->pdo->prepare('DELETE FROM stream_update_history WHERE channel = :channel AND at < :cutoff');
            $stmt->execute([':channel' => $channel, ':cutoff' => $now - $retentionSeconds]);
            $deleted += $stmt->rowCount();
        }
        $keep = max(1, $keep);
        $stmt = $this->pdo->prepare(
            'DELETE FROM stream_update_history WHERE channel = :channel AND id NOT IN (
                SELECT id FROM stream_update_history WHERE channel = :channel2 ORDER BY at DESC, id DESC LIMIT ' . $keep . '
            )'
        );
        $stmt->execute([':channel' => $channel, ':channel2' => $channel]);
        $deleted += $stmt->rowCount();
        return $deleted;
    }

    /**
     * @return array{retained_since:?int,count:int}
     */
    public function updateHistoryStats(string $channel): array
    {
        $stmt = $this->pdo->prepare('SELECT MIN(at) AS oldest, COUNT(*) AS total FROM stream_update_history WHERE channel = :channel');
        $stmt->execute([':channel' => $channel]);
        $row = $stmt->fetch();
        return [
            'retained_since' => ($row !== false && $row['oldest'] !== null) ? (int)$row['oldest'] : null,
            'count' => (int)($row['total'] ?? 0),
        ];
    }

    public function maxEventId(): int
    {
        $value = $this->pdo->query('SELECT MAX(id) FROM task_events')->fetchColumn();
        return ($value === false || $value === null) ? 0 : (int)$value;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listEventsAfterId(int $afterId, int $limit = 200): array
    {
        $limit = max(1, min(1000, $limit));
        $stmt = $this->pdo->prepare('SELECT * FROM task_events WHERE id > :after ORDER BY id ASC LIMIT ' . $limit);
        $stmt->execute([':after' => $afterId]);
        return $stmt->fetchAll();
    }

    public function savePlanSnapshot(string $channel, string $digest, array $plan): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO plan_snapshots (channel, digest, plan_json, created_at) VALUES (:channel, :digest, :plan, :now)'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':digest' => $digest,
            ':plan' => json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':now' => $this->now(),
        ]);
    }

    public function addHealthSample(
        string $channel,
        ?string $output,
        int $stallMs,
        ?string $state,
        ?int $bitrateKbps,
        ?int $progressBytes,
        ?string $metric = null,
        ?float $value = null,
        ?float $threshold = null,
        ?float $factor = null,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO stream_health_samples (channel, output, at, stall_ms, state, bitrate_kbps, progress_bytes, metric, value, threshold, factor)
             VALUES (:channel, :output, :at, :stall, :state, :bitrate, :progress, :metric, :value, :threshold, :factor)'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':output' => $output,
            ':at' => $this->now(),
            ':stall' => $stallMs,
            ':state' => $state,
            ':bitrate' => $bitrateKbps,
            ':progress' => $progressBytes,
            ':metric' => $metric,
            ':value' => $value,
            ':threshold' => $threshold,
            ':factor' => $factor,
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function healthSeries(string $channel, int $since): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM stream_health_samples WHERE channel = :channel AND at >= :since ORDER BY at'
        );
        $stmt->execute([':channel' => $channel, ':since' => $since]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function latestHealth(string $channel): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM stream_health_samples WHERE channel = :channel ORDER BY at DESC LIMIT 1'
        );
        $stmt->execute([':channel' => $channel]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function latestRun(string $taskId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM task_runs WHERE task_id = :task ORDER BY started_at DESC, rowid DESC LIMIT 1');
        $stmt->execute([':task' => $taskId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function pruneHealthSamples(int $retentionSeconds = 604800): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM stream_health_samples WHERE at < :cutoff');
        $stmt->execute([':cutoff' => time() - max(3600, $retentionSeconds)]);
        return $stmt->rowCount();
    }

    /**
     * 质量检查样本保留期（设计：7 天）。
     */
    public function pruneQualitySamples(int $retentionSeconds = 604800): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM quality_samples WHERE at < :cutoff');
        $stmt->execute([':cutoff' => time() - max(3600, $retentionSeconds)]);
        return $stmt->rowCount();
    }

    /**
     * 任务事件保留期（默认 30 天；每频道保底保留最近 N 条，避免审计表无限增长）。
     */
    public function pruneEvents(int $retentionSeconds = 2592000, int $keepPerChannel = 5000): int
    {
        $deleted = 0;
        $stmt = $this->pdo->prepare('DELETE FROM task_events WHERE at < :cutoff');
        $stmt->execute([':cutoff' => time() - max(3600, $retentionSeconds)]);
        $deleted += $stmt->rowCount();

        $keep = max(1, $keepPerChannel);
        $channels = $this->pdo->query("SELECT DISTINCT channel FROM task_events WHERE channel IS NOT NULL AND channel != ''")->fetchAll();
        foreach ($channels as $row) {
            $channel = (string)$row['channel'];
            $trim = $this->pdo->prepare(
                'DELETE FROM task_events WHERE channel = :channel AND id NOT IN (
                    SELECT id FROM task_events WHERE channel = :channel2 ORDER BY id DESC LIMIT ' . $keep . ')'
            );
            $trim->execute([':channel' => $channel, ':channel2' => $channel]);
            $deleted += $trim->rowCount();
        }
        return $deleted;
    }

    /**
     * 写入 1m/1h 质量聚合桶（T4-28），同桶内增量更新 min/max/avg 与状态计数。
     */
    public function addHealthAggregate(
        string $channel,
        ?string $output,
        int $windowSeconds,
        int $bucketStart,
        ?float $factor,
        ?float $value,
        string $state,
    ): void {
        $output = $output ?? '';
        $stmt = $this->pdo->prepare(
            'INSERT INTO health_aggregates
                (channel, output, window_seconds, bucket_start, samples, min_factor, max_factor, avg_factor, avg_value, warn_count, bad_count, critical_count)
             VALUES (:channel, :output, :window, :bucket, 1, :factor, :factor, :factor, :value, :warn, :bad, :critical)
             ON CONFLICT(channel, output, window_seconds, bucket_start) DO UPDATE SET
                samples = samples + 1,
                min_factor = CASE WHEN min_factor IS NULL THEN excluded.min_factor WHEN excluded.min_factor IS NULL THEN min_factor ELSE MIN(min_factor, excluded.min_factor) END,
                max_factor = CASE WHEN max_factor IS NULL THEN excluded.max_factor WHEN excluded.max_factor IS NULL THEN max_factor ELSE MAX(max_factor, excluded.max_factor) END,
                avg_factor = CASE WHEN excluded.avg_factor IS NULL THEN avg_factor WHEN avg_factor IS NULL THEN excluded.avg_factor ELSE (avg_factor * samples + excluded.avg_factor) / (samples + 1) END,
                avg_value = CASE WHEN excluded.avg_value IS NULL THEN avg_value WHEN avg_value IS NULL THEN excluded.avg_value ELSE (avg_value * samples + excluded.avg_value) / (samples + 1) END,
                warn_count = warn_count + excluded.warn_count,
                bad_count = bad_count + excluded.bad_count,
                critical_count = critical_count + excluded.critical_count'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':output' => $output,
            ':window' => $windowSeconds,
            ':bucket' => $bucketStart,
            ':factor' => $factor,
            ':value' => $value,
            ':warn' => $state === 'warn' ? 1 : 0,
            ':bad' => $state === 'bad' ? 1 : 0,
            ':critical' => $state === 'critical' ? 1 : 0,
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function healthAggregates(string $channel, int $windowSeconds, int $since): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM health_aggregates
             WHERE channel = :channel AND window_seconds = :window AND bucket_start >= :since
             ORDER BY bucket_start'
        );
        $stmt->execute([':channel' => $channel, ':window' => $windowSeconds, ':since' => $since]);
        return $stmt->fetchAll();
    }

    public function pruneHealthAggregates(int $retentionSeconds = 7776000): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM health_aggregates WHERE bucket_start < :cutoff');
        $stmt->execute([':cutoff' => time() - max(3600, $retentionSeconds)]);
        return $stmt->rowCount();
    }

    /**
     * 每个频道最新一条质量状态（来自 tasks 的 quality_* 字段）。
     *
     * @return array<string,array<string,mixed>>
     */
    public function latestQualityByChannel(): array
    {
        $rows = $this->pdo->query(
            "SELECT * FROM tasks WHERE quality_state IS NOT NULL AND quality_state != '' ORDER BY channel, quality_updated_at DESC"
        )->fetchAll();
        $result = [];
        foreach ($rows as $row) {
            $channel = (string)$row['channel'];
            if (!isset($result[$channel])) {
                $result[$channel] = $row;
            }
        }
        return $result;
    }

    /**
     * 故障日志快照（T4-29）。
     *
     * 除首尾内容外，同时记录原日志大小 $logBytes 与实际抓到的字节数 $snapshotBytes；
     * `bytes` 保留为快照字节数，兼容旧读取方。
     */
    public function addIncident(
        string $channel,
        string $reason,
        ?string $taskId = null,
        ?string $runId = null,
        ?int $exitCode = null,
        ?int $exitSignal = null,
        string $logPath = '',
        string $head = '',
        string $tail = '',
        int $logBytes = 0,
        int $snapshotBytes = -1,
    ): int {
        if ($snapshotBytes < 0) {
            $snapshotBytes = strlen($head) + strlen($tail);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO incident_logs (channel, task_id, run_id, reason, exit_code, exit_signal, log_path, head, tail, bytes, log_bytes, snapshot_bytes, created_at)
             VALUES (:channel, :task, :run, :reason, :exit, :signal, :path, :head, :tail, :bytes, :log_bytes, :snapshot_bytes, :now)'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':task' => $taskId,
            ':run' => $runId,
            ':reason' => $reason,
            ':exit' => $exitCode,
            ':signal' => $exitSignal,
            ':path' => $logPath,
            ':head' => $head,
            ':tail' => $tail,
            ':bytes' => $snapshotBytes,
            ':log_bytes' => $logBytes,
            ':snapshot_bytes' => $snapshotBytes,
            ':now' => $this->now(),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listIncidents(?string $channel = null, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        if ($channel === null || $channel === '') {
            $stmt = $this->pdo->query('SELECT * FROM incident_logs ORDER BY id DESC LIMIT ' . $limit);
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM incident_logs WHERE channel = :channel ORDER BY id DESC LIMIT ' . $limit);
            $stmt->execute([':channel' => $channel]);
        }
        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getIncident(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM incident_logs WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * 保留每个频道最近 50 条、且不超过 30 天。
     */
    public function pruneIncidents(int $retentionSeconds = 2592000, int $keepPerChannel = 50): int
    {
        $cutoff = time() - max(3600, $retentionSeconds);
        $deleted = $this->pdo->prepare('DELETE FROM incident_logs WHERE created_at < :cutoff');
        $deleted->execute([':cutoff' => $cutoff]);
        $count = $deleted->rowCount();
        $channels = $this->pdo->query('SELECT DISTINCT channel FROM incident_logs')->fetchAll();
        $prune = $this->pdo->prepare(
            'DELETE FROM incident_logs WHERE channel = :channel AND id NOT IN (
                SELECT id FROM incident_logs WHERE channel = :channel2 ORDER BY id DESC LIMIT ' . max(1, $keepPerChannel) . ')'
        );
        foreach ($channels as $row) {
            $prune->execute([':channel' => (string)$row['channel'], ':channel2' => (string)$row['channel']]);
            $count += $prune->rowCount();
        }
        return $count;
    }

    public function addQualitySample(string $channel, ?string $output, bool $ok, array $checks, string $detail = ''): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO quality_samples (channel, output, at, ok, checks_json, detail)
             VALUES (:channel, :output, :at, :ok, :checks, :detail)'
        );
        $stmt->execute([
            ':channel' => $channel,
            ':output' => $output,
            ':at' => $this->now(),
            ':ok' => $ok ? 1 : 0,
            ':checks' => json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':detail' => $detail,
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function qualitySeries(string $channel, int $since): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM quality_samples WHERE channel = :channel AND at >= :since ORDER BY at'
        );
        $stmt->execute([':channel' => $channel, ':since' => $since]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function latestQuality(string $channel): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM quality_samples WHERE channel = :channel ORDER BY at DESC LIMIT 1'
        );
        $stmt->execute([':channel' => $channel]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function audit(string $requestId, string $actor, string $action, ?string $channel, string $result, string $code = '', string $detail = ''): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR IGNORE INTO control_audit (request_id, actor, action, channel, result, code, detail, at)
             VALUES (:request, :actor, :action, :channel, :result, :code, :detail, :now)'
        );
        $stmt->execute([
            ':request' => $requestId,
            ':actor' => $actor,
            ':action' => $action,
            ':channel' => $channel,
            ':result' => $result,
            ':code' => $code,
            ':detail' => $detail,
            ':now' => $this->now(),
        ]);
    }

    /**
     * 源池同步（T3-02）：按 (channel,url) 幂等写入配置里的源；配置中已移除的源一并删除。
     *
     * @param list<array{url:string,priority?:int,ordinal?:int,disabled?:bool}> $sources
     */
    public function syncSources(string $channel, array $sources): void
    {
        $keep = [];
        $upsert = $this->pdo->prepare(
            'INSERT INTO source_pool (channel, url, priority, ordinal, disabled, last_state, last_reason)
             VALUES (:channel, :url, :priority, :ordinal, :disabled, :state, :reason)
             ON CONFLICT(channel, url) DO UPDATE SET
                priority = excluded.priority,
                ordinal = excluded.ordinal,
                disabled = excluded.disabled'
        );
        foreach ($sources as $source) {
            $url = trim((string)($source['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $keep[$url] = true;
            $upsert->execute([
                ':channel' => $channel,
                ':url' => $url,
                ':priority' => (int)($source['priority'] ?? 0),
                ':ordinal' => (int)($source['ordinal'] ?? 0),
                ':disabled' => !empty($source['disabled']) ? 1 : 0,
                ':state' => 'UNKNOWN',
                ':reason' => null,
            ]);
        }
        $rows = $this->pdo->prepare('SELECT id, url FROM source_pool WHERE channel = :channel');
        $rows->execute([':channel' => $channel]);
        $delete = $this->pdo->prepare('DELETE FROM source_pool WHERE id = :id');
        foreach ($rows->fetchAll() as $row) {
            if (!isset($keep[(string)$row['url']])) {
                $delete->execute([':id' => (int)$row['id']]);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public function listSources(string $channel): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM source_pool WHERE channel = :channel ORDER BY priority DESC, ordinal ASC, id ASC'
        );
        $stmt->execute([':channel' => $channel]);
        return $stmt->fetchAll();
    }

    public function getSource(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM source_pool WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * 更新源状态（探测结果/抑制/退避）。
     *
     * @param array<string,mixed> $fields
     */
    public function updateSource(int $id, array $fields): void
    {
        $allowed = [
            'url', 'priority', 'ordinal', 'disabled', 'last_probe_at', 'probe_ms',
            'switched_away_at', 'fail_count', 'suppress_until', 'next_retry_at',
            'last_state', 'last_reason', 'last_protocol', 'skipped',
        ];
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = $key . ' = :' . $key;
            $params[':' . $key] = $value;
        }
        if ($sets === []) {
            return;
        }
        $stmt = $this->pdo->prepare('UPDATE source_pool SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
    }

    /**
     * 当前可用源：priority 高者优先，同级按 ordinal；跳过禁用、抑制期与退避期内的源。
     *
     * @return array<string,mixed>|null
     */
    public function activeSource(string $channel, ?int $now = null): ?array
    {
        $now ??= $this->now();
        $stmt = $this->pdo->prepare(
            'SELECT * FROM source_pool
             WHERE channel = :channel AND disabled = 0
               AND (suppress_until IS NULL OR suppress_until <= :now)
               AND (next_retry_at IS NULL OR next_retry_at <= :now)
             ORDER BY priority DESC, ordinal ASC, id ASC
             LIMIT 1'
        );
        $stmt->execute([':channel' => $channel, ':now' => $now]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** 记录切源：任务级 active_source_id/failover_count/source_down_since。 */
    public function setTaskSource(string $taskId, ?int $sourceId, bool $incrementFailover = false, ?int $downSince = null): void
    {
        $task = $this->getTask($taskId);
        $fields = [
            'active_source_id' => $sourceId,
            'source_down_since' => $downSince,
        ];
        if ($incrementFailover) {
            $fields['failover_count'] = (int)($task['failover_count'] ?? 0) + 1;
        }
        $this->updateTask($taskId, $fields);
    }

    /**
     * 2026-12-28：写入一条主机资源采样（CPU/内存/磁盘/网络/GPU）。
     * $row 使用 host_metrics_samples 列名（HostSeries::rowFromSample 负责由 HostSampler 结果转换）。
     *
     * @param array<string,mixed> $row
     */
    public function addHostSample(array $row): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO host_metrics_samples
                (at, cpu_pct, mem_pct, mem_used_bytes, mem_total_bytes, disk_pct,
                 net_rx_bps, net_tx_bps, net_link_pct, net_link_available,
                 gpu_pct, gpu_mem_used_mb, gpu_mem_total_mb, gpu_available, extra)
             VALUES
                (:at, :cpu_pct, :mem_pct, :mem_used_bytes, :mem_total_bytes, :disk_pct,
                 :net_rx_bps, :net_tx_bps, :net_link_pct, :net_link_available,
                 :gpu_pct, :gpu_mem_used_mb, :gpu_mem_total_mb, :gpu_available, :extra)'
        );
        $stmt->execute([
            ':at' => (int)($row['at'] ?? time()),
            ':cpu_pct' => $row['cpu_pct'] ?? null,
            ':mem_pct' => $row['mem_pct'] ?? null,
            ':mem_used_bytes' => $row['mem_used_bytes'] ?? null,
            ':mem_total_bytes' => $row['mem_total_bytes'] ?? null,
            ':disk_pct' => $row['disk_pct'] ?? null,
            ':net_rx_bps' => $row['net_rx_bps'] ?? null,
            ':net_tx_bps' => $row['net_tx_bps'] ?? null,
            ':net_link_pct' => $row['net_link_pct'] ?? null,
            ':net_link_available' => $row['net_link_available'] ?? null,
            ':gpu_pct' => $row['gpu_pct'] ?? null,
            ':gpu_mem_used_mb' => $row['gpu_mem_used_mb'] ?? null,
            ':gpu_mem_total_mb' => $row['gpu_mem_total_mb'] ?? null,
            ':gpu_available' => $row['gpu_available'] ?? null,
            ':extra' => is_string($row['extra'] ?? null) ? $row['extra'] : (is_array($row['extra'] ?? null) ? json_encode($row['extra'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null),
        ]);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listHostSamples(int $since, int $until = 0, int $limit = 0): array
    {
        $until = $until > 0 ? $until : time();
        $limit = max(0, $limit);
        if ($limit > 0) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM (
                    SELECT * FROM host_metrics_samples WHERE at >= :since AND at <= :until ORDER BY at DESC, id DESC LIMIT ' . $limit . '
                 ) ORDER BY at ASC, id ASC'
            );
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM host_metrics_samples WHERE at >= :since AND at <= :until ORDER BY at ASC, id ASC'
            );
        }
        $stmt->execute([':since' => $since, ':until' => $until]);
        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>|null
     */
    public function latestHostSample(): ?array
    {
        $row = $this->pdo->query('SELECT * FROM host_metrics_samples ORDER BY at DESC, id DESC LIMIT 1')->fetch();
        return $row === false ? null : $row;
    }

    public function countHostSamples(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM host_metrics_samples')->fetchColumn();
    }

    /**
     * 清理超过保留期的主机采样；超过最大行数时裁剪最旧记录。
     */
    public function pruneHostSamples(int $retentionSeconds = 86400, int $maxRows = 50000): int
    {
        $deleted = 0;
        $stmt = $this->pdo->prepare('DELETE FROM host_metrics_samples WHERE at < :cutoff');
        $stmt->execute([':cutoff' => time() - max(300, $retentionSeconds)]);
        $deleted += $stmt->rowCount();
        if ($maxRows > 0) {
            $count = (int)$this->pdo->query('SELECT COUNT(*) FROM host_metrics_samples')->fetchColumn();
            if ($count > $maxRows) {
                $trim = $this->pdo->prepare(
                    'DELETE FROM host_metrics_samples WHERE id NOT IN (
                        SELECT id FROM host_metrics_samples ORDER BY at DESC, id DESC LIMIT ' . $maxRows . ')'
                );
                $trim->execute();
                $deleted += $trim->rowCount();
            }
        }
        return $deleted;
    }

    /**
     * 创建 API Key（BL-10，2026-12-30）：只保存哈希与前缀，明文不落库。
     *
     * @param list<string> $scopes
     * @return array<string,mixed>
     */
    public function createApiKey(
        string $id,
        string $name,
        string $prefix,
        string $secretHash,
        array $scopes,
        ?int $expiresAt,
        string $createdBy,
        ?int $now = null,
    ): array {
        $now = $now ?? $this->now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO api_keys (id, name, prefix, secret_hash, scopes, created_at, expires_at, last_used_at, revoked_at, created_by)
             VALUES (:id, :name, :prefix, :hash, :scopes, :created, :expires, NULL, NULL, :by)'
        );
        $stmt->execute([
            ':id' => $id,
            ':name' => $name,
            ':prefix' => $prefix,
            ':hash' => $secretHash,
            ':scopes' => implode(',', $scopes),
            ':created' => $now,
            ':expires' => $expiresAt,
            ':by' => $createdBy,
        ]);
        return $this->getApiKey($id) ?? [];
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getApiKey(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM api_keys WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listApiKeys(): array
    {
        return $this->pdo->query('SELECT * FROM api_keys ORDER BY created_at DESC, id ASC')->fetchAll();
    }

    /** 未吊销且未过期的 Key 数量（用于创建上限校验）。 */
    public function countActiveApiKeys(?int $now = null): int
    {
        $now = $now ?? $this->now();
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM api_keys WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at = 0 OR expires_at > :now)'
        );
        $stmt->execute([':now' => $now]);
        return (int)$stmt->fetchColumn();
    }

    /** 认证成功后记录最近使用时间（只更新时间戳，不含任何密钥材料）。 */
    public function touchApiKeyLastUsed(string $id, ?int $at = null): void
    {
        $stmt = $this->pdo->prepare('UPDATE api_keys SET last_used_at = :at WHERE id = :id');
        $stmt->execute([':at' => $at ?? $this->now(), ':id' => $id]);
    }

    /**
     * 轮换密钥：立即替换哈希/前缀，旧明文失效；默认保留原有效期，显式传入时替换。
     */
    public function rotateApiKey(
        string $id,
        string $prefix,
        string $secretHash,
        ?int $expiresAt,
        bool $replaceExpiry = false,
    ): bool {
        $sets = ['prefix = :prefix', 'secret_hash = :hash', 'last_used_at = NULL'];
        $params = [':prefix' => $prefix, ':hash' => $secretHash, ':id' => $id];
        if ($replaceExpiry) {
            $sets[] = 'expires_at = :expires';
            $params[':expires'] = $expiresAt;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE api_keys SET ' . implode(', ', $sets) . ' WHERE id = :id AND revoked_at IS NULL'
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /** 吊销 Key；已吊销保持不变（返回是否处于吊销状态）。 */
    public function revokeApiKey(string $id, ?int $at = null): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE api_keys SET revoked_at = COALESCE(revoked_at, :at) WHERE id = :id'
        );
        $stmt->execute([':at' => $at ?? $this->now(), ':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function deleteApiKey(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM api_keys WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function healthCheck(): array
    {
        $integrity = $this->pdo->query('PRAGMA quick_check')->fetchColumn();
        $lease = $this->leaseInfo();
        return [
            'path' => $this->path,
            'integrity' => $integrity,
            'lease' => $lease,
            'channels' => (int)$this->pdo->query('SELECT COUNT(*) FROM channels')->fetchColumn(),
            'tasks' => (int)$this->pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn(),
        ];
    }
}
