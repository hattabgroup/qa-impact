<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Adapter\AdapterRegistry;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Config\Config;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\PhpExtractor;

/**
 * Everything that decides what a snapshot contains. Its hash is part of a snapshot's identity,
 * so changing a setting, an extractor or an adapter version never reuses a snapshot built under other rules.
 */
final readonly class IndexSettings
{
    /** Files the index records; files without an extractor are listed with their content SHA only. */
    public const array INDEXED_EXTENSIONS = ['php', 'phtml', 'xml', 'graphqls', 'json', 'js', 'html', 'less', 'css'];

    /** @var list<FileExtractor> the PHP extractor first, then each adapter's */
    public array $extractors;

    /**
     * @param list<string>            $exclude    fnmatch patterns; a trailing "/" matches the directory and below
     * @param 'all'|'xml-only'|'none' $vendorMode
     * @param list<FrameworkAdapter>  $adapters
     * @param list<string>            $diffPackages   vendor.diff_packages: packages whose other versions are read from
     *                                                their Git clone or the package archive (not part of the input hash:
     *                                                the snapshot's content hash records the files they add)
     * @param ?string                 $packageArchive directory of the package archive; null disables it
     */
    public function __construct(
        public array $exclude,
        public string $vendorMode,
        public int $maxFileBytes = 1024 * 1024,
        public array $adapters = [],
        public array $diffPackages = [],
        public ?string $packageArchive = null,
    ) {
        $extractors = [new PhpExtractor()];
        foreach ($adapters as $adapter) {
            $extractors = [...$extractors, ...$adapter->fileExtractors()];
        }
        $this->extractors = $extractors;
    }

    /**
     * The same settings with another index.vendor mode.
     *
     * @param 'all'|'xml-only'|'none' $vendorMode
     */
    public function withVendorMode(string $vendorMode): self
    {
        return new self($this->exclude, $vendorMode, $this->maxFileBytes, $this->adapters, $this->diffPackages, $this->packageArchive);
    }

    public static function fromConfig(Config $config): self
    {
        $exclude = $config->get('index.exclude');
        $vendor = $config->get('index.vendor');
        $maxKb = $config->get('index.max_file_kb');
        $adapters = $config->get('adapters');
        $diff = $config->get('vendor.diff_packages');
        \assert(\is_array($exclude) && \in_array($vendor, ['all', 'xml-only', 'none'], true) && \is_int($maxKb) && \is_array($adapters) && \is_array($diff));

        return new self(
            array_values(array_map('strval', $exclude)),
            $vendor,
            $maxKb * 1024,
            AdapterRegistry::create(array_values(array_map('strval', $adapters))),
            array_values(array_map('strval', $diff)),
            $config->cacheDir() . '/packages',
        );
    }

    /** Whether vendor.diff_packages names this package (fnmatch, case-insensitive). */
    public function diffsPackage(string $name): bool
    {
        foreach ($this->diffPackages as $pattern) {
            if (fnmatch(strtolower($pattern), strtolower($name))) {
                return true;
            }
        }

        return false;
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

    /**
     * What `index.vendor: xml-only` keeps of vendor/: configuration (XML, GraphQL schemas,
     * requirejs-config.js) and the registration.php files that tell which module owns which directory.
     */
    public static function isConfigurationFile(string $path): bool
    {
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        return 'xml' === $extension || 'graphqls' === $extension || \in_array(basename($path), ['registration.php', 'requirejs-config.js'], true);
    }

    /**
     * @return list<FileExtractor>
     */
    public function extractorsFor(string $path): array
    {
        return array_values(array_filter($this->extractors, static fn(FileExtractor $e): bool => $e->supports($path)));
    }

    /** Combined extractor identity of a file ("php@3+magento-registration@1"), null when none applies. */
    public function extractorIdFor(string $path): ?string
    {
        $ids = array_map(static fn(FileExtractor $e): string => $e->id(), $this->extractorsFor($path));

        return [] === $ids ? null : implode('+', $ids);
    }

    /**
     * @return list<string>
     */
    public function environmentFiles(): array
    {
        $files = [];
        foreach ($this->adapters as $adapter) {
            $files = [...$files, ...$adapter->environmentFiles()];
        }

        return array_values(array_unique($files));
    }

    public function inputHash(): string
    {
        return sha1(json_encode([
            'schema' => Migrator::SCHEMA_VERSION,
            'extractors' => array_map(static fn(FileExtractor $e): string => $e->id(), $this->extractors),
            'adapters' => array_map(static fn(FrameworkAdapter $a): string => $a->id() . '@' . $a->version(), $this->adapters),
            'extensions' => self::INDEXED_EXTENSIONS,
            'exclude' => $this->exclude,
            'vendor' => $this->vendorMode,
            'max_file_bytes' => $this->maxFileBytes,
        ], \JSON_THROW_ON_ERROR));
    }
}
