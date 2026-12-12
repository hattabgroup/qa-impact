<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Change\Revision;
use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Git\RevisionResolver;
use QaImpact\Git\TreeLister;

/**
 * Entry point to the index for one target repository and cache directory.
 */
final class IndexService
{
    public const float DEFAULT_LOCK_TIMEOUT = 60.0;

    private ?IndexDatabase $database = null;

    public function __construct(
        private readonly string $repositoryRoot,
        private readonly string $cacheDir,
        private readonly IndexSettings $settings,
    ) {}

    /**
     * @param ?string $commit the head commit `adapters: [auto]` detects on; null: HEAD
     */
    public static function forConfig(Config $config, ?string $commit = null): self
    {
        return new self($config->repository->root, $config->cacheDir(), IndexSettings::fromConfig($config, $commit));
    }

    public function resolve(string $ref): Revision
    {
        return (new RevisionResolver(new GitRunner($this->repositoryRoot)))->resolve($ref);
    }

    /**
     * Builds (or reuses) the snapshot of $revision under the writer lock.
     *
     * @param bool $rebuild discard the whole cache first and build from scratch
     */
    public function build(Revision $revision, float $lockTimeout = self::DEFAULT_LOCK_TIMEOUT, bool $rebuild = false): BuildResult
    {
        self::ensureDirectory($this->cacheDir);
        $lock = BuildLock::acquire($this->cacheDir, $lockTimeout);
        try {
            if ($rebuild) {
                $this->database = null;
                foreach (['', '-wal', '-shm'] as $suffix) {
                    @unlink($this->cacheDir . '/' . IndexDatabase::FILE_NAME . $suffix);
                }
            }

            return $this->buildInto($this->database(), $revision);
        } finally {
            $lock->release();
        }
    }

    /**
     * The snapshot of $revision under the current settings, building it first when missing.
     */
    public function snapshotFor(Revision $revision, float $lockTimeout = self::DEFAULT_LOCK_TIMEOUT): Snapshot
    {
        return $this->build($revision, $lockTimeout)->snapshot;
    }

    public function reader(): IndexReader
    {
        return new IndexReader($this->database());
    }

    /**
     * @return array{snapshots: int, fact_sets: int, kept: int}
     */
    public function collectGarbage(int $keep, bool $vacuum, float $lockTimeout = self::DEFAULT_LOCK_TIMEOUT): array
    {
        self::ensureDirectory($this->cacheDir);
        $lock = BuildLock::acquire($this->cacheDir, $lockTimeout);
        try {
            return (new GarbageCollector($this->database()))->collect($keep, $vacuum);
        } finally {
            $lock->release();
        }
    }

    /**
     * Rebuilds $revision from scratch in a temporary index and compares its canonical dump with the
     * cached snapshot. Returns the differing lines (empty when the two are equivalent).
     *
     * @return array{cached: Snapshot, equal: bool, lines_cached: int, lines_fresh: int, cached_hash: string, fresh_hash: string, differences: list<array{line: int, cached: ?string, fresh: ?string}>}
     */
    public function verify(Revision $revision): array
    {
        $cached = $this->reader()->latestComplete($revision->commit, $this->settings->inputHash());
        if (null === $cached) {
            throw new InvalidInputException(\sprintf('The index has no snapshot of %s (%s) yet; run `qa-impact index:build --rev=%s` first.', $revision->ref, $revision->short(), $revision->ref));
        }

        $temporary = rtrim(sys_get_temp_dir(), '/') . '/qa-impact-verify-' . bin2hex(random_bytes(6));
        try {
            $fresh = IndexDatabase::open($temporary);
            $freshSnapshot = $this->buildInto($fresh, $revision)->snapshot;
            $comparison = CanonicalDump::compare(
                (new CanonicalDump($this->database()))->stream($cached),
                (new CanonicalDump($fresh))->stream($freshSnapshot),
            );
            unset($fresh);
        } finally {
            foreach (glob($temporary . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($temporary);
        }

        return [
            'cached' => $cached,
            'equal' => $comparison['equal'],
            'lines_cached' => $comparison['lines_a'],
            'lines_fresh' => $comparison['lines_b'],
            'cached_hash' => $comparison['hash_a'],
            'fresh_hash' => $comparison['hash_b'],
            'differences' => array_map(static fn(array $d): array => ['line' => $d['line'], 'cached' => $d['a'], 'fresh' => $d['b']], $comparison['differences']),
        ];
    }

    /** The same index (repository, cache and database) built with other settings. */
    public function withSettings(IndexSettings $settings): self
    {
        return new self($this->repositoryRoot, $this->cacheDir, $settings);
    }

    public function settings(): IndexSettings
    {
        return $this->settings;
    }

    public function repositoryRoot(): string
    {
        return $this->repositoryRoot;
    }

    public function database(): IndexDatabase
    {
        return $this->database ??= IndexDatabase::open($this->cacheDir);
    }

    private function buildInto(IndexDatabase $database, Revision $revision): BuildResult
    {
        $git = new GitRunner($this->repositoryRoot);
        $blobs = new BlobReader($this->repositoryRoot);
        try {
            $sources = new SourceLister($this->repositoryRoot, new TreeLister($git), $blobs, $database);

            return (new IndexBuilder($database, $sources, $blobs))->build($revision, $this->settings);
        } finally {
            $blobs->close();
        }
    }

    private static function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create the cache directory %s.', $directory));
        }
    }
}
