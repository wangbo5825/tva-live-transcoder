<?php

declare(strict_types=1);

namespace Streaming\Kernel;

/**
 * 发行形态（community / enterprise）：共用同一套核心代码，差异仅保留在事件保留期等发行参数。
 */
final class Edition
{
    public const COMMUNITY = 'community';
    public const ENTERPRISE = 'enterprise';

    public static function value(): string
    {
        $env = strtolower(trim((string)getenv('TVA_EDITION')));
        if ($env === self::ENTERPRISE || $env === self::COMMUNITY) {
            return $env;
        }
        // 发布包在构建时固化发行形态（config/edition.php）；未固化的开发工作区默认社区版。
        $file = dirname(__DIR__, 2) . '/config/edition.php';
        if (is_file($file)) {
            $data = require $file;
            $edition = is_array($data) ? (string)($data['edition'] ?? '') : (string)$data;
            if ($edition === self::ENTERPRISE) {
                return self::ENTERPRISE;
            }
            if ($edition === self::COMMUNITY) {
                return self::COMMUNITY;
            }
        }
        return self::COMMUNITY;
    }

    public static function isEnterprise(): bool
    {
        return self::value() === self::ENTERPRISE;
    }

    /** 事件保留期（秒）：community 7 天，enterprise 30 天。 */
    public static function eventRetentionSeconds(): int
    {
        return self::isEnterprise() ? 2592000 : 604800;
    }

    /** 质量样本保留期（秒）：两版一致，7 天。 */
    public static function qualityRetentionSeconds(): int
    {
        return 604800;
    }
}