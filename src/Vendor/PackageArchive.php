<?php

declare(strict_types=1);

namespace QaImpact\Vendor;

/**
 * Copies of Composer packages at a given version, kept in the cache so that a later upgrade can
 * be compared with the version it replaces: `<root>/<vendor>/<package>/<sha1 of version#reference>/`.
 *
 * Only the files the index reads are kept. A copy is written to a temporary directory and renamed
 * into place, so a reader never sees half a package; an existing copy is never rewritten.
 */
final class PackageArchive
{
    public function __construct(public readonly string $root) {}

    public function directory(string $name, string $fingerprint): string
    {
        return $this->root . '/' . strtolower($name) . '/' . sha1($fingerprint);
    }

    public function has(string $name, string $fingerprint): bool
    {
        return is_dir($this->directory($name, $fingerprint));
    }

    /**
     * Saves a package version unless it is already archived. Returns its directory, or null when it
     * cannot be written.
     *
     * @param iterable<string, string> $files path relative to the package → content
     */
    public function save(string $name, string $fingerprint, iterable $files): ?string
    {
        $target = $this->directory($name, $fingerprint);
        if (is_dir($target)) {
            return $target;
        }
        $parent = \dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0o775, true) && !is_dir($parent)) {
            return null;
        }
        $temporary = $parent . '/.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        try {
            foreach ($files as $relative => $content) {
                $relative = (string) $relative;
                if ('' === $relative || str_starts_with($relative, '/') || \in_array('..', explode('/', $relative), true)) {
                    continue;
                }
                $file = $temporary . '/' . $relative;
                if ((!is_dir(\dirname($file)) && !@mkdir(\dirname($file), 0o775, true) && !is_dir(\dirname($file))) || false === @file_put_contents($file, $content)) {
                    return null;
                }
            }
            if (!is_dir($temporary) && !@mkdir($temporary, 0o775)) {
                return null; // a package without indexed files: archived as an empty directory
            }
            // Another run may have archived the same version meanwhile: its copy is equally good.
            if (!@rename($temporary, $target) && !is_dir($target)) {
                return null;
            }

            return $target;
        } finally {
            self::remove($temporary);
        }
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
