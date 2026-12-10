<?php

declare(strict_types=1);

namespace QaImpact\Vendor;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ChangeStatus;
use QaImpact\Change\FileChange;
use QaImpact\Change\Hunk;
use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\SourceEntry;
use QaImpact\Index\VendorPackages;

/**
 * The code changes inside Composer packages. When composer.lock installs, upgrades or removes a
 * package vendor.diff_packages names, its files at the base and head versions (PackageSource) are
 * compared and every file that differs becomes an ordinary FileChange on `vendor/<name>/<path>`.
 * Their contents are not Git objects: ChangeSet::$outsideGit says where they are.
 *
 * A package whose version on either side is not on this machine is left out; the snapshot of that
 * side then names it in a `vendor_packages_skipped` partial reason.
 */
final class VendorChanges
{
    private const string HUNK_HEADER = '/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/';

    public function __construct(
        private readonly string $repositoryRoot,
        private readonly IndexSettings $settings,
    ) {}

    public function extend(ChangeSet $changes): ChangeSet
    {
        if ([] === $this->settings->diffPackages || [] === array_filter($changes->files, static fn(FileChange $f): bool => 'composer.lock' === $f->path())) {
            return $changes;
        }
        $blobs = new BlobReader($this->repositoryRoot);
        try {
            $vendorDir = self::vendorDir($blobs->read($changes->head->commit . ':composer.json'));
            if (null !== $blobs->read($changes->head->commit . ':' . $vendorDir . '/autoload.php')) {
                return $changes; // vendor/ is committed: Git already compares it
            }
            $base = VendorPackages::fromLock($blobs->read($changes->base->commit . ':composer.lock') ?? '');
            $head = VendorPackages::fromLock($blobs->read($changes->head->commit . ':composer.lock') ?? '');
        } finally {
            $blobs->close();
        }

        $source = PackageSource::forRepository($this->repositoryRoot, $this->settings, $vendorDir);
        $git = new GitRunner($this->repositoryRoot);
        $files = [];
        $outsideGit = $changes->outsideGit;
        $names = array_keys([...($base->packages ?? []), ...($head->packages ?? [])]);
        sort($names, \SORT_STRING);
        foreach ($names as $name) {
            $old = $base?->packages[$name] ?? null;
            $new = $head?->packages[$name] ?? null;
            if (!$this->settings->diffsPackage($name) || (null !== $old && null !== $new && null !== $old['fingerprint'] && $old['fingerprint'] === $new['fingerprint'])) {
                continue;
            }
            $oldFiles = $this->filesOf($source, $name, $old);
            $newFiles = $this->filesOf($source, $name, $new);
            if (null === $oldFiles || null === $newFiles) {
                continue;
            }
            $paths = array_keys($oldFiles + $newFiles);
            sort($paths, \SORT_STRING);
            foreach ($paths as $relative) {
                $path = $vendorDir . '/' . $name . '/' . $relative;
                $change = $this->fileChange($git, $path, $oldFiles[$relative] ?? null, $newFiles[$relative] ?? null, $outsideGit);
                if (null !== $change) {
                    $files[] = $change;
                }
            }
        }
        if ([] === $files) {
            return $changes;
        }

        return new ChangeSet($changes->mode, $changes->base, $changes->head, $changes->target, [...$changes->files, ...$files], $changes->shallow, $changes->warnings, $outsideGit);
    }

    /**
     * The package's files at one side's version: none when the side does not lock it, null when that
     * version is nowhere on this machine.
     *
     * @param ?array{version: string, fingerprint: ?string, reference: ?string} $package
     *
     * @return ?array<string, string> relative path → absolute path
     */
    private function filesOf(PackageSource $source, string $name, ?array $package): ?array
    {
        if (null === $package) {
            return [];
        }
        $located = $source->locate($name, $package);

        return null === $located ? null : $source->files($located[0], $name);
    }

    /**
     * @param array<string, string> $outsideGit
     */
    private function fileChange(GitRunner $git, string $path, ?string $oldFile, ?string $newFile, array &$outsideGit): ?FileChange
    {
        $oldContent = null === $oldFile ? null : @file_get_contents($oldFile);
        $newContent = null === $newFile ? null : @file_get_contents($newFile);
        if (false === $oldContent || false === $newContent) {
            return null;
        }
        $oldBlob = null === $oldContent ? null : SourceEntry::blobSha($oldContent);
        $newBlob = null === $newContent ? null : SourceEntry::blobSha($newContent);
        if ($oldBlob === $newBlob) {
            return null;
        }
        if (null !== $oldBlob) {
            $outsideGit[$oldBlob] = $oldFile;
        }
        if (null !== $newBlob) {
            $outsideGit[$newBlob] = $newFile;
        }

        // Zero-context hunks, as for the project's own files; exit code 1 means "they differ".
        $result = $git->run(['diff', '--no-index', '--no-color', '--no-ext-diff', '--no-textconv', '-U0', '--', $oldFile ?? '/dev/null', $newFile ?? '/dev/null']);
        $binary = false;
        $hunks = [];
        foreach (explode("\n", $result->stdout) as $line) {
            if (str_starts_with($line, 'Binary files ')) {
                $binary = true;
            } elseif (1 === preg_match(self::HUNK_HEADER, $line, $m)) {
                $hunks[] = new Hunk((int) $m[1], '' === $m[2] ? 1 : (int) $m[2], (int) $m[3], '' === ($m[4] ?? '') ? 1 : (int) $m[4]);
            }
        }

        return new FileChange(
            status: null === $oldBlob ? ChangeStatus::Added : (null === $newBlob ? ChangeStatus::Deleted : ChangeStatus::Modified),
            oldPath: null === $oldBlob ? null : $path,
            newPath: null === $newBlob ? null : $path,
            oldBlob: $oldBlob,
            newBlob: $newBlob,
            oldMode: null === $oldBlob ? null : '100644',
            newMode: null === $newBlob ? null : '100644',
            similarity: null,
            binary: $binary,
            addedLines: $binary ? null : array_sum(array_map(static fn(Hunk $h): int => $h->newLines, $hunks)),
            deletedLines: $binary ? null : array_sum(array_map(static fn(Hunk $h): int => $h->oldLines, $hunks)),
            hunks: $hunks,
        );
    }

    private static function vendorDir(?string $composerJson): string
    {
        $json = null === $composerJson ? null : json_decode($composerJson, true);
        $dir = \is_array($json) && \is_array($json['config'] ?? null) ? ($json['config']['vendor-dir'] ?? null) : null;

        return \is_string($dir) && '' !== $dir ? trim($dir, '/') : 'vendor';
    }
}
