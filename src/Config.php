<?php

declare(strict_types=1);

namespace MarkSurvey;

/** Read-only configuration with dot access: $config->get('db.driver'). */
final class Config
{
    /** @param array<string,mixed> $values */
    public function __construct(private readonly array $values, public readonly string $root)
    {
    }

    /** Loads config.php and, when present, overrides from the git-ignored config.local.php. */
    public static function load(string $root): self
    {
        $values = require $root . '/config.php';
        if (is_file($root . '/config.local.php')) {
            $values = array_replace_recursive($values, require $root . '/config.local.php');
        }
        return new self($values, $root);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }
        return $value;
    }

    public function dataDir(): string
    {
        return (string) $this->get('data_dir', $this->root . '/data');
    }
}
