<?php

declare(strict_types=1);

namespace QaImpact\Impact;

/**
 * Code a production request never runs: the files of the packages composer.lock installs only
 * for development (packages-dev: test frameworks, code style fixers, REPLs) and test directories
 * (a Test/, Tests/ or tests/ path segment, as in Magento's Test/Unit and dev/tests, or Laravel's
 * tests/). ImpactTracer does not look past its max_depth cuts through it: what such code calls
 * from is no entry point a store or an application serves.
 */
final readonly class DevCode
{
    private const string TEST_DIRECTORY = '#(^|/)(Test|Tests|tests)/#';

    /**
     * @param list<string> $packagePaths path prefixes of the dev-only packages, each ending in "/"
     */
    public function __construct(private array $packagePaths = []) {}

    /**
     * From a revision's composer.json (for config.vendor-dir) and composer.lock; either may be null.
     */
    public static function fromComposer(?string $composerJson, ?string $composerLock): self
    {
        $json = null === $composerJson ? null : json_decode($composerJson, true);
        $dir = \is_array($json) && \is_array($json['config'] ?? null) ? ($json['config']['vendor-dir'] ?? null) : null;
        $vendorDir = \is_string($dir) && '' !== trim($dir, '/') ? trim($dir, '/') : 'vendor';

        $lock = null === $composerLock ? null : json_decode($composerLock, true);
        $paths = [];
        foreach (\is_array($lock) && \is_array($lock['packages-dev'] ?? null) ? $lock['packages-dev'] : [] as $package) {
            if (\is_array($package) && \is_string($package['name'] ?? null) && 1 === preg_match('#^[^/]+/[^/]+$#', $package['name'])) {
                $paths[] = $vendorDir . '/' . strtolower($package['name']) . '/';
            }
        }
        sort($paths, \SORT_STRING);

        return new self($paths);
    }

    public function contains(string $path): bool
    {
        if (1 === preg_match(self::TEST_DIRECTORY, $path)) {
            return true;
        }
        foreach ($this->packagePaths as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
