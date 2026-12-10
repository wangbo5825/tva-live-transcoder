<?php

declare(strict_types=1);

namespace Streaming\Contract;

final class ConfigError
{
    public function __construct(
        public readonly string $field,
        public readonly string $message,
        public readonly ?int $line = null,
    ) {}
}

final class ConfigField
{
    /**
     * @param list<string>|null $enum
     */
    public function __construct(
        public readonly string $path,
        public readonly string $type,
        public readonly mixed $default = null,
        public readonly bool $required = false,
        public readonly ?array $enum = null,
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly ?string $pattern = null,
        public readonly string $label = '',
        public readonly string $group = 'general',
        public readonly bool $advanced = false,
        public readonly string $description = '',
    ) {}
}

final class ConfigSchema
{
    /** @var array<string,ConfigField> */
    private array $index = [];

    /**
     * @param list<ConfigField> $fields
     */
    public function __construct(public readonly array $fields = [])
    {
        foreach ($fields as $field) {
            $this->index[$field->path] = $field;
        }
    }

    public function field(string $path): ?ConfigField
    {
        return $this->index[$path] ?? null;
    }

    public function defaults(): array
    {
        $out = [];
        foreach ($this->fields as $field) {
            if ($field->default !== null) {
                self::setPath($out, $field->path, $field->default);
            }
        }
        return $out;
    }

    /**
     * @return list<ConfigError>
     */
    public function validate(array $data): array
    {
        $errors = [];
        foreach ($this->fields as $field) {
            $value = self::getPath($data, $field->path);
            if ($value === null) {
                if ($field->required && $field->default === null) {
                    $errors[] = new ConfigError($field->path, '必填字段缺失');
                }
                continue;
            }

            if (!$this->typeMatches($field, $value)) {
                $errors[] = new ConfigError($field->path, sprintf('类型应为 %s', $field->type));
                continue;
            }

            if ($field->enum !== null) {
                $stringValue = is_scalar($value) ? (string)$value : '';
                if (!in_array($stringValue, $field->enum, true)) {
                    $errors[] = new ConfigError(
                        $field->path,
                        sprintf('取值必须是 %s 之一', implode('/', $field->enum)),
                    );
                }
            }

            if ($field->min !== null && is_numeric($value) && $value < $field->min) {
                $errors[] = new ConfigError($field->path, sprintf('不能小于 %s', $field->min));
            }
            if ($field->max !== null && is_numeric($value) && $value > $field->max) {
                $errors[] = new ConfigError($field->path, sprintf('不能大于 %s', $field->max));
            }
            if ($field->pattern !== null && is_string($value) && preg_match($field->pattern, $value) !== 1) {
                $errors[] = new ConfigError($field->path, '格式不匹配');
            }
        }
        return $errors;
    }

    private function typeMatches(ConfigField $field, mixed $value): bool
    {
        return match ($field->type) {
            'string' => is_string($value),
            'int' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'float' => is_float($value) || is_int($value) || (is_string($value) && is_numeric($value)),
            'bool' => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false', 'on', 'off'], true),
            'enum' => is_scalar($value),
            'array' => is_array($value),
            default => true,
        };
    }

    private static function setPath(array &$target, string $path, mixed $value): void
    {
        $parts = explode('.', $path);
        $ref = &$target;
        foreach ($parts as $part) {
            if (!isset($ref[$part]) || !is_array($ref[$part])) {
                $ref[$part] = [];
            }
            $ref = &$ref[$part];
        }
        $ref = $value;
    }

    private static function getPath(array $data, string $path): mixed
    {
        $value = $data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
