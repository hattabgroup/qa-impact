<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Config\Config;
use QaImpact\Php\PhpFileAnalyzer;

/**
 * Everything that decides what a snapshot contains. Its hash is part of a snapshot's identity,
 * so changing a setting or an extractor version never reuses a snapshot built under other rules.
 */
final readonly class IndexSettings
{
    /** Files the index records; only some have an extractor today (PHP), the others are listed for Stage 5. */
    public const array INDEXED_EXTENSIONS = ['php', 'phtml', 'xml', 'graphqls', 'json'];

    /**
     * @param list<string>          $exclude    fnmatch patterns; a trailing "/" matches the directory and below
     * @param 'all'|'xml-only'|'none' $vendorMode
     */
    public function __construct(
        public array $exclude,
        public string $vendorMode,
        public int $maxFileBytes = 1024 * 1024,
    ) {}

    public static function fromConfig(Config $config): self
    {
        $exclude = $config->get('index.exclude');
        $vendor = $config->get('index.vendor');
        $maxKb = $config->get('index.max_file_kb');
        \assert(\is_array($exclude) && \in_array($vendor, ['all', 'xml-only', 'none'], true) && \is_int($maxKb));

        return new self(array_values(array_map('strval', $exclude)), $vendor, $maxKb * 1024);
    }

    public function isIndexed(string $path): bool
    {
        if (!\in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), self::INDEXED_EXTENSIONS, true)) {
            return false;
        }
        foreach ($this->exclude as $pattern) {
            $glob = str_ends_with($pattern, '/') ? $pattern . '*' : $pattern;
            if (fnmatch($glob, $path)) {
                return false;
            }
        }

        return true;
    }

    /** Extractor identities; bumping a version produces new fact keys. */
    public static function extractorFor(string $path): ?string
    {
        return 'php' === strtolower(pathinfo($path, \PATHINFO_EXTENSION)) ? 'php@' . PhpFileAnalyzer::VERSION : null;
    }

    public function inputHash(): string
    {
        return sha1(json_encode([
            'schema' => Migrator::SCHEMA_VERSION,
            'extractors' => ['php@' . PhpFileAnalyzer::VERSION],
            'extensions' => self::INDEXED_EXTENSIONS,
            'exclude' => $this->exclude,
            'vendor' => $this->vendorMode,
            'max_file_bytes' => $this->maxFileBytes,
        ], \JSON_THROW_ON_ERROR));
    }
}
