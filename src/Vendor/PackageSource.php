<?php

declare(strict_types=1);

namespace QaImpact\Vendor;

use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Git\TreeLister;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\VendorPackages;

/**
 * Where the files of a Composer package at a given version are, for the packages
 * vendor.diff_packages names. Nothing is downloaded; in this order:
 *
 *  1. vendor/<name>/ itself, when the installed composer.lock has that version;
 *  2. the package archive in the cache (a copy saved by an earlier run);
 *  3. the package's own Git clone (vendor/<name>/.git, Composer's source install), read at the
 *     locked commit with `git ls-tree` and `git cat-file` and saved to the archive;
 *  4. when the caller allows it and vendor.use_installed names the package: vendor/<name>/ at
 *     whatever version is installed (SUBSTITUTE), such as a develop branch ahead of the locked tag.
 *
 * Only the files the index reads are used.
 */
final class PackageSource
{
    public const string INSTALLED = 'installed';
    public const string ARCHIVE = 'archive';
    /** vendor/<name>/ at another version than the one asked for (vendor.use_installed) */
    public const string SUBSTITUTE = 'substitute';

    /** @var array<string, array<string, string>> directory → relative path → absolute path */
    private array $listed = [];

    public function __construct(
        private readonly string $repositoryRoot,
        public readonly string $vendorDir,
        private readonly ?VendorPackages $installed,
        private readonly IndexSettings $settings,
    ) {}

    /** The packages installed in vendor/ (composer.lock on disk) and vendor-dir from the composer.json on disk. */
    public static function forRepository(string $repositoryRoot, IndexSettings $settings, ?string $vendorDir = null): self
    {
        $lock = @file_get_contents($repositoryRoot . '/composer.lock');
        if (null === $vendorDir) {
            $json = json_decode((string) @file_get_contents($repositoryRoot . '/composer.json'), true);
            $dir = \is_array($json) && \is_array($json['config'] ?? null) ? ($json['config']['vendor-dir'] ?? null) : null;
            $vendorDir = \is_string($dir) && '' !== $dir ? trim($dir, '/') : 'vendor';
        }

        return new self($repositoryRoot, $vendorDir, false === $lock ? null : VendorPackages::fromLock($lock), $settings);
    }

    /**
     * The directory holding the package at this version and where it came from, or null when it is
     * nowhere on this machine.
     *
     * @param array{version: string, fingerprint: ?string, reference: ?string} $package
     * @param bool                                                             $orInstalled whether the installed copy may
     *                                                                                      stand in (vendor.use_installed)
     *
     * @return ?array{string, string} directory, INSTALLED, ARCHIVE or SUBSTITUTE
     */
    public function locate(string $name, array $package, bool $orInstalled = false): ?array
    {
        $installedDir = $this->repositoryRoot . '/' . $this->vendorDir . '/' . $name;
        $exact = $this->exactly($name, $package, $installedDir);
        if (null !== $exact) {
            return $exact;
        }
        // The installed copy, at another version: only for a package installed by the composer.lock on disk.
        if ($orInstalled && $this->settings->usesInstalled($name) && isset($this->installed->packages[$name]) && is_dir($installedDir)) {
            return [$installedDir, self::SUBSTITUTE];
        }

        return null;
    }

    /**
     * @param array{version: string, fingerprint: ?string, reference: ?string} $package
     *
     * @return ?array{string, string}
     */
    private function exactly(string $name, array $package, string $installedDir): ?array
    {
        $fingerprint = $package['fingerprint'];
        if (null === $fingerprint) {
            return null; // a dev version without a reference: nothing tells which content it had
        }
        if (($this->installed->packages[$name]['fingerprint'] ?? null) === $fingerprint && is_dir($installedDir)) {
            return [$installedDir, self::INSTALLED];
        }
        $archive = $this->archive();
        if (null === $archive) {
            return null;
        }
        if ($archive->has($name, $fingerprint)) {
            return [$archive->directory($name, $fingerprint), self::ARCHIVE];
        }
        $saved = $this->fromClone($installedDir, $name, $package['reference'], $fingerprint, $archive);

        return null === $saved ? null : [$saved, self::ARCHIVE];
    }

    /**
     * The indexed files of a package directory: path relative to the package → absolute path.
     *
     * @return array<string, string> sorted by relative path
     */
    public function files(string $directory, string $name): array
    {
        if (isset($this->listed[$directory])) {
            return $this->listed[$directory];
        }
        $files = [];
        if (is_dir($directory)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                static fn(\SplFileInfo $f): bool => !($f->isDir() && '.git' === $f->getFilename()),
            ));
            foreach ($iterator as $file) {
                \assert($file instanceof \SplFileInfo);
                $relative = substr($file->getPathname(), \strlen($directory) + 1);
                if ($file->isFile() && $this->keeps($name, $relative)) {
                    $files[$relative] = $file->getPathname();
                }
            }
        }
        ksort($files, \SORT_STRING);

        return $this->listed[$directory] = $files;
    }

    /**
     * Archives the installed version of every package vendor.diff_packages names that is not
     * archived yet, so that the next upgrade can be compared with it. Returns how many were saved.
     */
    public function archiveInstalled(): int
    {
        $archive = $this->archive();
        if (null === $archive || null === $this->installed) {
            return 0;
        }
        $saved = 0;
        foreach ($this->installed->packages as $name => $package) {
            $directory = $this->repositoryRoot . '/' . $this->vendorDir . '/' . $name;
            if (null === $package['fingerprint'] || !$this->settings->diffsPackage($name) || !is_dir($directory) || is_link($directory) || $archive->has($name, $package['fingerprint'])) {
                continue;
            }
            $files = $this->files($directory, $name);
            $contents = (static function () use ($files): \Generator {
                foreach ($files as $relative => $absolute) {
                    $content = @file_get_contents($absolute);
                    if (false !== $content) {
                        yield $relative => $content;
                    }
                }
            })();
            if (null !== $archive->save($name, $package['fingerprint'], $contents)) {
                ++$saved;
            }
        }

        return $saved;
    }

    private function keeps(string $name, string $relative): bool
    {
        $path = $this->vendorDir . '/' . $name . '/' . $relative;

        return $this->settings->isIndexed($path) && ('xml-only' !== $this->settings->vendorMode || $this->settings->isVendorConfiguration($path));
    }

    private function archive(): ?PackageArchive
    {
        return null === $this->settings->packageArchive ? null : new PackageArchive($this->settings->packageArchive);
    }

    /** Reads the package at its locked commit from its Git clone in vendor/ and archives it. */
    private function fromClone(string $installedDir, string $name, ?string $reference, string $fingerprint, PackageArchive $archive): ?string
    {
        if (null === $reference || 1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $reference) || !file_exists($installedDir . '/.git')) {
            return null;
        }
        $git = new GitRunner($installedDir);
        if (!$git->run(['cat-file', '-e', $reference . '^{commit}'])->isSuccessful()) {
            return null; // the clone was not fetched far enough
        }
        $blobs = new BlobReader($installedDir);
        try {
            $files = [];
            foreach ((new TreeLister($git))->files($reference) as $file) {
                if (('100644' === $file['mode'] || '100755' === $file['mode']) && $this->keeps($name, $file['path'])) {
                    $files[$file['path']] = $file['blob'];
                }
            }
            $contents = (static function () use ($files, $blobs): \Generator {
                foreach ($files as $relative => $blob) {
                    $content = $blobs->read($blob);
                    if (null !== $content) {
                        yield $relative => $content;
                    }
                }
            })();

            return $archive->save($name, $fingerprint, $contents);
        } catch (\Throwable) {
            return null;
        } finally {
            $blobs->close();
        }
    }
}
