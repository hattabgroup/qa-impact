<?php

declare(strict_types=1);

namespace QaImpact\Config;

/**
 * Immutable, fully resolved configuration for one target repository.
 * Every value remembers where it came from so `config:dump` can explain it.
 */
final readonly class Config
{
    /**
     * @param array<string, mixed>  $values  dotted key => value, for every key in ConfigSchema
     * @param array<string, string> $sources dotted key => human-readable origin
     */
    public function __construct(
        public TargetRepository $repository,
        public string $toolRoot,
        public ?string $configFile,
        private array $values,
        private array $sources,
    ) {}

    public function get(string $key): mixed
    {
        if (!\array_key_exists($key, $this->values)) {
            throw new \OutOfBoundsException(\sprintf('Unknown configuration key "%s".', $key));
        }

        return $this->values[$key];
    }

    public function source(string $key): string
    {
        return $this->sources[$key] ?? 'default';
    }

    public function cacheDir(): string
    {
        $dir = $this->get('cache_dir');
        \assert(\is_string($dir));

        return $dir;
    }

    /**
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->values;
    }
}
