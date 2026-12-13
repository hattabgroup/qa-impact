<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterFiles;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;

/**
 * Laravel's file rules. Blade templates end in `.php` but are not PHP code. Views, configuration,
 * migrations and translations get their own file kinds and partial reasons in stage L6.
 */
final class LaravelFiles implements AdapterFiles
{
    /** Build output, caches, uploads and installed front-end packages; never code the app runs. */
    private const array EXCLUDES = ['storage/', 'bootstrap/cache/', 'node_modules/', 'public/build/', 'public/hot', 'vendor/*/*/tests/', 'vendor/*/*/Tests/'];

    public function indexedExtensions(): array
    {
        // composer.json and composer.lock (ComposerExtractor); other JSON files are listed with their SHA only.
        return ['json', 'lock'];
    }

    public function defaultExcludes(): array
    {
        return self::EXCLUDES;
    }

    /** `index.vendor: xml-only` keeps each package's composer.json, which names its service providers. */
    public function isVendorConfiguration(string $path): bool
    {
        return 1 === preg_match('#^vendor/[^/]+/[^/]+/composer\.json$#', $path);
    }

    public function notPhpSuffixes(): array
    {
        return ['.blade.php'];
    }

    public function codeDirectories(): array
    {
        return [];
    }

    public function isComponentLevel(string $path, Component $owner): bool
    {
        return false;
    }

    public function isView(string $path): bool
    {
        return false;
    }

    public function untracedFile(string $path): ?string
    {
        return null;
    }

    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, Component $owner): ?string
    {
        return null;
    }
}
