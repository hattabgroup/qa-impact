<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Git\BlobReader;
use QaImpact\Git\TreeLister;
use QaImpact\Vendor\PackageSource;

/**
 * Decides which files make up a revision's snapshot:
 *
 *  - every indexed file of the commit's Git tree (read from Git objects, never the working tree);
 *  - environment files adapters need when the revision does not track them (read from disk);
 *  - plus, when `vendor/` is not tracked, the installed vendor files on disk:
 *     - all of them when the revision's composer.lock equals the composer.lock on disk (the one
 *       that vendor/ was installed from): vendor "indexed";
 *     - otherwise only the packages whose version and reference are the same in both lock files
 *       (`vendor/<name>/`), plus the packages vendor.diff_packages names at this revision's version
 *       when PackageSource finds them (package archive or Git clone), plus the packages
 *       vendor.use_installed names at the version vendor/ holds (the snapshot records them as
 *       substituted), and the snapshot records the others: vendor "partial";
 *     - none when no package matches or a lock file cannot be read: vendor "unavailable".
 */
final class SourceLister
{
    public function __construct(
        private readonly string $repositoryRoot,
        private readonly TreeLister $tree,
        private readonly BlobReader $blobs,
        private readonly IndexDatabase $database,
    ) {}

    public function list(string $commit, IndexSettings $settings): SourceListing
    {
        $all = $this->tree->files($commit);
        $vendorDir = $this->vendorDir($commit, $all);
        $tracked = [];
        $vendorTracked = false;

        foreach ($all as $file) {
            if (str_starts_with($file['path'], $vendorDir . '/')) {
                // A committed vendor tree always contains Composer's autoloader; a stray tracked
                // file such as vendor/.htaccess (common in Magento projects) does not count.
                $vendorTracked = $vendorTracked || $vendorDir . '/autoload.php' === $file['path'];
                if ('none' === $settings->vendorMode || ('xml-only' === $settings->vendorMode && !$settings->isVendorConfiguration($file['path']))) {
                    continue;
                }
            }
            if ('100644' === $file['mode'] || '100755' === $file['mode']) {
                if ($settings->isIndexed($file['path'])) {
                    $tracked[] = new SourceEntry($file['path'], $file['blob'], SourceEntry::GIT);
                }
            }
        }

        $tracked = [...$tracked, ...$this->environmentFiles($all, $settings)];

        if ('none' === $settings->vendorMode) {
            return new SourceListing($tracked, SourceListing::VENDOR_DISABLED, $vendorDir);
        }
        if ($vendorTracked) {
            return new SourceListing($tracked, SourceListing::VENDOR_TRACKED, $vendorDir);
        }
        $vendorPath = $this->repositoryRoot . '/' . $vendorDir;
        if (!is_dir($vendorPath)) {
            return new SourceListing($tracked, SourceListing::VENDOR_NONE, $vendorDir);
        }
        $trackedPaths = array_flip(array_map(static fn(SourceEntry $e): string => $e->path, $tracked));
        if ($this->lockMatches($all)) {
            $installed = array_filter($this->vendorFiles($vendorDir, $settings), static fn(SourceEntry $e): bool => !isset($trackedPaths[$e->path]));

            return new SourceListing([...$tracked, ...$installed], SourceListing::VENDOR_INDEXED, $vendorDir);
        }

        $comparison = $this->comparePackages($all, $vendorPath);
        if (null === $comparison) {
            return new SourceListing($tracked, SourceListing::VENDOR_UNAVAILABLE, $vendorDir);
        }
        [$other, $comparison['different'], $substituted] = $this->otherVersions($comparison, $vendorDir, $settings);
        $complete = [] === $comparison['different'];
        if (!$complete && [] === $comparison['same'] && [] === $other) {
            return new SourceListing($tracked, SourceListing::VENDOR_UNAVAILABLE, $vendorDir);
        }
        $same = array_flip($comparison['same']);
        $installed = array_filter(
            $this->vendorFiles($vendorDir, $settings),
            static function (SourceEntry $e) use ($trackedPaths, $same, $vendorDir): bool {
                $parts = explode('/', substr($e->path, \strlen($vendorDir) + 1), 3);

                return !isset($trackedPaths[$e->path]) && 3 === \count($parts) && isset($same[strtolower($parts[0] . '/' . $parts[1])]);
            },
        );

        // Another composer.lock, but every package of this revision is installed at its version (e.g. only
        // the lock's content-hash changed after a composer.json edit, or packages were added since): the
        // installed vendor/ holds all of this revision's vendor code.
        if ($complete) {
            return new SourceListing([...$tracked, ...$installed, ...$other], SourceListing::VENDOR_INDEXED, $vendorDir, [], $substituted);
        }

        return new SourceListing([...$tracked, ...$installed, ...$other], SourceListing::VENDOR_PARTIAL, $vendorDir, $comparison['different'], $substituted);
    }

    /**
     * The files of the packages vendor.diff_packages or vendor.use_installed names that vendor/
     * holds at another version than this revision's: from the package archive or the package's Git
     * clone, or else (vendor.use_installed) the installed copy. A package found there is no longer
     * "different"; an installed copy is recorded as substituted.
     *
     * @param array{same: list<string>, different: list<array{name: string, version: string, installed: ?string, inert: bool}>, revision: VendorPackages, installed: VendorPackages} $comparison
     *
     * @return array{list<SourceEntry>, list<array{name: string, version: string, installed: ?string, inert: bool}>, list<array{name: string, version: string, installed: string}>} the files, the packages still different, the packages substituted
     */
    private function otherVersions(array $comparison, string $vendorDir, IndexSettings $settings): array
    {
        $different = $comparison['different'];
        if (([] === $settings->diffPackages && [] === $settings->useInstalled) || [] === $different) {
            return [[], $different, []];
        }
        $source = new PackageSource($this->repositoryRoot, $vendorDir, $comparison['installed'], $settings);
        $entries = [];
        $substituted = [];
        foreach ($different as $i => $package) {
            $name = $package['name'];
            $located = $settings->diffsPackage($name) || $settings->usesInstalled($name)
                ? $source->locate($name, $comparison['revision']->packages[$name], $settings->usesInstalled($name))
                : null;
            if (null === $located || !\in_array($located[1], [PackageSource::ARCHIVE, PackageSource::SUBSTITUTE], true)) {
                continue;
            }
            if (PackageSource::SUBSTITUTE === $located[1]) {
                $substituted[] = ['name' => $name, 'version' => $package['version'], 'installed' => $package['installed'] ?? ''];
            }
            foreach ($source->files($located[0], $name) as $relative => $absolute) {
                $content = file_get_contents($absolute);
                if (false !== $content) {
                    $entries[] = new SourceEntry($vendorDir . '/' . $name . '/' . $relative, SourceEntry::blobSha($content), SourceEntry::VENDOR, $absolute);
                }
            }
            unset($different[$i]);
        }

        return [$entries, array_values($different), $substituted];
    }

    /**
     * The revision's packages split by whether vendor/ holds them at the same version. Null when
     * either composer.lock is missing or unreadable.
     *
     * @param list<array{path: string, blob: string, mode: string}> $files
     *
     * @return ?array{same: list<string>, different: list<array{name: string, version: string, installed: ?string, inert: bool}>, revision: VendorPackages, installed: VendorPackages}
     */
    private function comparePackages(array $files, string $vendorPath): ?array
    {
        $lockOnDisk = $this->repositoryRoot . '/composer.lock';
        $content = is_file($lockOnDisk) ? file_get_contents($lockOnDisk) : false;
        $installed = false === $content ? null : VendorPackages::fromLock($content);
        $revision = null;
        foreach ($files as $file) {
            if ('composer.lock' === $file['path']) {
                $revision = VendorPackages::fromLock((string) $this->blobs->read($file['blob']));
            }
        }
        if (null === $installed || null === $revision) {
            return null;
        }
        $comparison = $revision->compareWith($installed);
        // A package Composer did not install here (e.g. a dev package after --no-dev) is not "the same".
        foreach ($comparison['same'] as $i => $name) {
            if (!is_dir($vendorPath . '/' . $name)) {
                unset($comparison['same'][$i]);
                $comparison['different'][] = ['name' => $name, 'version' => $revision->packages[$name]['version'], 'installed' => null, 'inert' => $revision->packages[$name]['inert']];
            }
        }
        usort($comparison['different'], static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));

        return ['same' => array_values($comparison['same']), 'different' => $comparison['different'], 'revision' => $revision, 'installed' => $installed];
    }

    /**
     * Files adapters need that this revision does not track (e.g. a git-ignored app/etc/config.php),
     * read from the working tree. They become part of the snapshot's content hash, so a different
     * file on disk gives a different snapshot.
     *
     * @param list<array{path: string, blob: string, mode: string}> $files
     *
     * @return list<SourceEntry>
     */
    private function environmentFiles(array $files, IndexSettings $settings): array
    {
        $trackedPaths = array_flip(array_map(static fn(array $f): string => $f['path'], $files));
        $entries = [];
        foreach ($settings->environmentFiles() as $path) {
            $absolute = $this->repositoryRoot . '/' . $path;
            if (isset($trackedPaths[$path]) || !is_file($absolute)) {
                continue;
            }
            $content = file_get_contents($absolute);
            if (false !== $content) {
                $entries[] = new SourceEntry($path, SourceEntry::blobSha($content), SourceEntry::DISK, $absolute);
            }
        }

        return $entries;
    }

    /**
     * @param list<array{path: string, blob: string, mode: string}> $files
     */
    private function vendorDir(string $commit, array $files): string
    {
        foreach ($files as $file) {
            if ('composer.json' === $file['path']) {
                $json = json_decode((string) $this->blobs->read($file['blob']), true);
                $dir = \is_array($json) && \is_array($json['config'] ?? null) ? ($json['config']['vendor-dir'] ?? null) : null;

                return \is_string($dir) && '' !== $dir ? trim($dir, '/') : 'vendor';
            }
        }

        return 'vendor';
    }

    /**
     * @param list<array{path: string, blob: string, mode: string}> $files
     */
    private function lockMatches(array $files): bool
    {
        $lockOnDisk = $this->repositoryRoot . '/composer.lock';
        foreach ($files as $file) {
            if ('composer.lock' === $file['path']) {
                $content = is_file($lockOnDisk) ? file_get_contents($lockOnDisk) : false;

                return false !== $content && SourceEntry::blobSha($content) === $file['blob'];
            }
        }

        return false; // no composer.lock in the revision: cannot tell which vendor tree it needs
    }

    /**
     * @return list<SourceEntry>
     */
    private function vendorFiles(string $vendorDir, IndexSettings $settings): array
    {
        $root = $this->repositoryRoot . '/' . $vendorDir;
        $cache = [];
        foreach ($this->database->all('SELECT path, size, mtime, inode, content_sha FROM file_stat_cache WHERE path >= ? AND path < ?', [$vendorDir . '/', $vendorDir . '0']) as $row) {
            $cache[(string) $row['path']] = $row;
        }

        $entries = [];
        $updates = [];
        $seenDirs = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS | \FilesystemIterator::CURRENT_AS_FILEINFO),
                static function (\SplFileInfo $file) use (&$seenDirs): bool {
                    if (!$file->isDir()) {
                        return true;
                    }
                    // Composer path repositories symlink packages into vendor/: follow them once, never loop.
                    $real = $file->getRealPath();
                    if (false === $real || isset($seenDirs[$real])) {
                        return false;
                    }
                    $seenDirs[$real] = true;

                    return true;
                },
            ),
        );

        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            if (!$file->isFile()) {
                continue;
            }
            $relative = $vendorDir . '/' . substr($file->getPathname(), \strlen($root) + 1);
            if (!$settings->isIndexed($relative) || ('xml-only' === $settings->vendorMode && !$settings->isVendorConfiguration($relative))) {
                continue;
            }
            $stat = @stat($file->getPathname());
            if (false === $stat) {
                continue;
            }
            $cached = $cache[$relative] ?? null;
            if (null !== $cached && (int) $cached['size'] === $stat['size'] && (int) $cached['mtime'] === $stat['mtime'] && (int) $cached['inode'] === $stat['ino']) {
                $sha = (string) $cached['content_sha'];
            } else {
                $content = file_get_contents($file->getPathname());
                if (false === $content) {
                    continue;
                }
                $sha = SourceEntry::blobSha($content);
                $updates[] = [$relative, $stat['size'], $stat['mtime'], $stat['ino'], $sha];
            }
            $entries[] = new SourceEntry($relative, $sha, SourceEntry::VENDOR, $file->getPathname());
        }

        if ([] !== $updates) {
            $this->database->transaction(function () use ($updates): void {
                $statement = $this->database->pdo->prepare('INSERT INTO file_stat_cache (path, size, mtime, inode, content_sha) VALUES (?, ?, ?, ?, ?)
                    ON CONFLICT (path) DO UPDATE SET size = excluded.size, mtime = excluded.mtime, inode = excluded.inode, content_sha = excluded.content_sha');
                foreach ($updates as $row) {
                    $statement->execute($row);
                }
            });
        }

        usort($entries, static fn(SourceEntry $a, SourceEntry $b): int => strcmp($a->path, $b->path));

        return $entries;
    }
}
