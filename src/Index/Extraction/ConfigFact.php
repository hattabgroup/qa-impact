<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

/**
 * One raw declaration read from a configuration file, before any merging: a `<preference>`, a
 * `<plugin>`, a webapi `<route>`, a module registration … Its meaning depends on `type`; see the
 * config_fact table in schema/002_adapters.sql.
 */
final readonly class ConfigFact
{
    /**
     * @param array<string, mixed> $data remaining attributes (JSON object)
     */
    public function __construct(
        public string $type,
        public string $area,
        public string $subject,
        public string $name,
        public string $value,
        public array $data,
        public int $line,
    ) {}

    public function string(string $key, string $default = ''): string
    {
        $value = $this->data[$key] ?? null;

        return \is_scalar($value) ? (string) $value : $default;
    }

    public function bool(string $key): bool
    {
        return true === ($this->data[$key] ?? false);
    }
}
