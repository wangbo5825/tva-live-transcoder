<?php

declare(strict_types=1);

namespace Streaming\Http;

/**
 * 管理台本地凭据库（单用户）。
 *
 * 约定：
 * - 凭据文件在 var/state/admin-user.json，含 username / password_hash / auth_version。
 * - 密码只以 password_hash 的哈希形式落盘；任何明文口令都不写日志、不写配置。
 * - auth_version 在每次改密后递增，会话携带的版本不一致即失效（旧会话被踢）。
 * - 写入采用 .staging + 原子替换，与 tvlist 保存保持一致。
 */
final class AdminUserStore
{
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(private readonly string $path) {}

    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * 首次初始化或强制重设用户名/密码。返回是否真的写入。
     */
    public function init(string $username, string $password, bool $force = false): bool
    {
        $username = trim($username);
        $this->validateUsername($username);
        $this->validatePassword($password);
        if ($this->exists() && !$force) {
            return false;
        }
        $data = $this->exists() ? $this->read() : [];
        $version = is_array($data) ? (int)($data['auth_version'] ?? 0) : 0;
        $this->write([
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_BCRYPT),
            'auth_version' => $version + 1,
            'updated_at' => time(),
        ]);
        return true;
    }

    /**
     * 校验用户名与密码。失败一律返回 false，调用方不得区分「用户不存在」与「密码错误」。
     */
    public function verify(string $username, string $password): bool
    {
        $data = $this->read();
        if ($data === null) {
            return false;
        }
        $storedUser = (string)($data['username'] ?? '');
        $hash = (string)($data['password_hash'] ?? '');
        if ($storedUser === '' || $hash === '') {
            return false;
        }
        return hash_equals($storedUser, trim($username)) && password_verify($password, $hash);
    }

    /**
     * 重置密码（用户名不变）。返回新的 auth_version；未初始化时抛错。
     */
    public function changePassword(string $password): int
    {
        $this->validatePassword($password);
        $data = $this->read();
        if ($data === null) {
            throw new \RuntimeException('尚未初始化管理员账号，请先执行 user:init');
        }
        $version = (int)($data['auth_version'] ?? 0) + 1;
        $data['password_hash'] = password_hash($password, PASSWORD_BCRYPT);
        $data['auth_version'] = $version;
        $data['updated_at'] = time();
        $this->write($data);
        return $version;
    }

    public function username(): string
    {
        $data = $this->read();
        return $data === null ? '' : (string)($data['username'] ?? '');
    }

    public function authVersion(): int
    {
        $data = $this->read();
        return $data === null ? 0 : (int)($data['auth_version'] ?? 0);
    }

    public function path(): string
    {
        return $this->path;
    }

    private function validateUsername(string $username): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $username) !== 1) {
            throw new \InvalidArgumentException('用户名只能包含字母、数字、点、下划线和短横线，且以字母或数字开头');
        }
    }

    private function validatePassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException('密码长度至少 ' . self::MIN_PASSWORD_LENGTH . ' 位');
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private function read(): ?array
    {
        if (!$this->exists()) {
            return null;
        }
        $raw = (string)@file_get_contents($this->path);
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function write(array $data): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $tmp = $this->path . '.staging-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('写入凭据暂存文件失败');
        }
        @chmod($tmp, 0600);
        $renamed = @rename($tmp, $this->path);
        if (!$renamed) {
            // Windows 下目标存在时 rename 可能失败，退化为先删后改名。
            @unlink($this->path);
            $renamed = @rename($tmp, $this->path);
        }
        if (!$renamed) {
            @unlink($tmp);
            throw new \RuntimeException('替换凭据文件失败');
        }
        @chmod($this->path, 0600);
    }
}
