<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Adapter\AdapterDetector;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\AdapterSelection;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Config\Config;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\PhpExtractor;
use QaImpact\Index\Extraction\ProjectCodeExtractor;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\PhpFiles;

/**
 * Everything that decides what a snapshot contains. Its hash is part of a snapshot's identity,
 * so changing a setting, an extractor or an adapter version never reuses a snapshot built under other rules.
 */
final readonly class IndexSettings
{
    /** @var list<FileExtractor> the PHP extractor first, then each adapter's */
    public array $extractors;

    /** @var list<string> fnmatch patterns; a trailing "/" matches the directory and below */
    public array $exclude;

    /** @var list<string> extensions the index records: php, then each adapter's (AdapterFiles::indexedExtensions()) */
    public array $extensions;

    /** Which files are PHP code; adapters name `.php` files that are not */
    public PhpFiles $php;

    /** What the adapters turn on in the PHP layer (named closures …); part of the PHP extractor id */
    public PhpAnalysisFeatures $phpFeatures;

    /** @var list<AdapterFiles> */
    private array $files;

    /**
     * @param ?list<string>           $exclude    fnmatch patterns; a trailing "/" matches the directory and below;
     *                                            null for the adapters' defaults (AdapterFiles::defaultExcludes())
     * @param 'all'|'xml-only'|'none' $vendorMode
     * @param list<FrameworkAdapter>  $adapters
     * @param list<string>            $diffPackages   vendor.diff_packages: packages whose other versions are read from
     *                                                their Git clone or the package archive (not part of the input hash:
     *                                                the snapshot's content hash records the files they add)
     * @param ?string                 $packageArchive directory of the package archive; null disables it
     * @param list<string>            $useInstalled   vendor.use_installed: packages whose installed copy stands in for the
     *                                                locked version when that version is nowhere on this machine (not part
     *                                                of the input hash, like $diffPackages)
     */
    public function __construct(
        ?array $exclude,
        public string $vendorMode,
        public int $maxFileBytes = 1024 * 1024,
        public array $adapters = [],
        public array $diffPackages = [],
        public ?string $packageArchive = null,
        /** How the adapters were chosen, when they came from the configuration (fromConfig()) */
        public ?AdapterSelection $selection = null,
        public array $useInstalled = [],
    ) {
        $this->files = array_map(static fn(FrameworkAdapter $adapter): AdapterFiles => $adapter->files(), $adapters);
        $this->exclude = $exclude ?? self::merged(array_map(static fn(AdapterFiles $f): array => $f->defaultExcludes(), $this->files));
        $this->extensions = self::merged([['php'], ...array_map(static fn(AdapterFiles $f): array => $f->indexedExtensions(), $this->files)]);
        $this->php = new PhpFiles(self::merged(array_map(static fn(AdapterFiles $f): array => $f->notPhpSuffixes(), $this->files)));
        $this->phpFeatures = PhpAnalysisFeatures::merge(...array_map(static fn(FrameworkAdapter $adapter): PhpAnalysisFeatures => $adapter->descriptor()->phpFeatures, $adapters));
        $extractors = [new PhpExtractor($this->php, $this->phpAnalyzer())];
        foreach ($adapters as $adapter) {
            $extractors = [...$extractors, ...$adapter->fileExtractors()];
        }
        $this->extractors = $extractors;
    }

    /** A PHP analyzer with the adapters' features, for the index and for changed-symbol mapping alike. */
    public function phpAnalyzer(): PhpFileAnalyzer
    {
        return new PhpFileAnalyzer($this->phpFeatures);
    }

    /**
     * The same settings with another index.vendor mode.
     *
     * @param 'all'|'xml-only'|'none' $vendorMode
     */
    public function withVendorMode(string $vendorMode): self
    {
        return new self($this->exclude, $vendorMode, $this->maxFileBytes, $this->adapters, $this->diffPackages, $this->packageArchive, $this->selection, $this->useInstalled);
    }

    /**
     * @param ?string $commit the head commit `adapters: [auto]` detects on; null: HEAD
     */
    public static function fromConfig(Config $config, ?string $commit = null): self
    {
        // Unset, the adapters' defaults apply; a configured list replaces them.
        $exclude = 'default' === $config->source('index.exclude') ? null : $config->get('index.exclude');
        $vendor = $config->get('index.vendor');
        $maxKb = $config->get('index.max_file_kb');
        $diff = $config->get('vendor.diff_packages');
        $useInstalled = $config->get('vendor.use_installed');
        \assert((null === $exclude || \is_array($exclude)) && \in_array($vendor, ['all', 'xml-only', 'none'], true) && \is_int($maxKb) && \is_array($diff) && \is_array($useInstalled));
        $selection = AdapterDetector::forConfig($config, $commit);

        return new self(
            null === $exclude ? null : array_values(array_map('strval', $exclude)),
            $vendor,
            $maxKb * 1024,
            $selection->adapters,
            array_values(array_map('strval', $diff)),
            $config->cacheDir() . '/packages',
            $selection,
            array_values(array_map('strval', $useInstalled)),
        );
    }

    /** Whether vendor.diff_packages names this package (fnmatch, case-insensitive). */
    public function diffsPackage(string $name): bool
    {
        return self::names($this->diffPackages, $name);
    }

    /** Whether vendor.use_installed names this package (fnmatch, case-insensitive). */
    public function usesInstalled(string $name): bool
    {
        return self::names($this->useInstalled, $name);
    }

    /** @param list<string> $patterns */
    private static function names(array $patterns, string $name): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch(strtolower($pattern), strtolower($name))) {
                return true;
            }
        }

        return false;
    }

    public function isIndexed(string $path): bool
    {
        if (!\in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), $this->extensions, true)) {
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

    /** What `index.vendor: xml-only` keeps of vendor/: what an adapter calls configuration (AdapterFiles::isVendorConfiguration()). */
    public function isVendorConfiguration(string $path): bool
    {
        foreach ($this->files as $files) {
            if ($files->isVendorConfiguration($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<FileExtractor>
     */
    public function extractorsFor(string $path): array
    {
        $projectCode = !str_starts_with($path, 'vendor/') || $this->ownsPackageOf($path);

        return array_values(array_filter($this->extractors, static fn(FileExtractor $e): bool => ($projectCode || !$e instanceof ProjectCodeExtractor) && $e->supports($path)));
    }

    /**
     * Whether the path is in one of the project's own packages: vendor/<name>/… for a package that
     * vendor.diff_packages or vendor.use_installed names.
     */
    public function ownsPackageOf(string $path): bool
    {
        return 1 === preg_match('#^vendor/([^/]+/[^/]+)/#', $path, $m) && ($this->diffsPackage($m[1]) || $this->usesInstalled($m[1]));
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

    /**
     * @param list<list<string>> $lists
     *
     * @return list<string> in first-seen order, without duplicates
     */
    private static function merged(array $lists): array
    {
        return array_values(array_unique(array_merge([], ...$lists)));
    }

    public function inputHash(): string
    {
        return sha1(json_encode([
            'schema' => Migrator::SCHEMA_VERSION,
            'extractors' => array_map(static fn(FileExtractor $e): string => $e->id(), $this->extractors),
            'adapters' => array_map(static fn(FrameworkAdapter $a): string => $a->id() . '@' . $a->version(), $this->adapters),
            'extensions' => $this->extensions,
            'exclude' => $this->exclude,
            'vendor' => $this->vendorMode,
            'max_file_bytes' => $this->maxFileBytes,
            // Own packages are read like project code (ProjectCodeExtractor); unset, the hash stays as before.
            ...([] === $this->diffPackages && [] === $this->useInstalled ? [] : ['own_packages' => [$this->diffPackages, $this->useInstalled]]),
        ], \JSON_THROW_ON_ERROR));
    }
}
