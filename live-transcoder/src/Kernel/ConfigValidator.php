<?php

declare(strict_types=1);

namespace Streaming\Kernel;

use Streaming\Contract\ConfigError;
use Streaming\Contract\ConfigSchema;

final class ConfigValidator
{
    /**
     * @return list<ConfigError>
     */
    public function validate(ConfigSchema $schema, array $data): array
    {
        return $schema->validate($data);
    }
}
