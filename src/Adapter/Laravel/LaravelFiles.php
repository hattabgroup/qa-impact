<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\Laravel\Extractor\ScriptExtractor;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;

/**
 * Laravel's file rules. Blade templates end in `.php` but are not PHP code: they are views (L6.1),
 * as are the scripts, single-file components and styles under resources/ (L6.3). Configuration,
 * migrations and translations are `untraced_file`s (L6.4).
 */
final class LaravelFiles implements AdapterFiles
{
    /** Build output, caches, uploads and installed front-end packages; never code the app runs. */
    private const array EXCLUDES = ['storage/', 'bootstrap/cache/', 'node_modules/', 'public/build/', 'public/hot', 'vendor/*/*/tests/', 'vendor/*/*/Tests/'];

    public function indexedExtensions(): array
    {
        // composer.json and composer.lock (ComposerExtractor); other JSON files are listed with their SHA only.
        // Front-end files: ScriptExtractor reads those under resources/.
        return ['json', 'lock', ...ScriptExtractor::SCRIPTS, ...ScriptExtractor::STYLES];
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

    /** Blade templates (L6.1), and scripts and styles under resources/ (L6.3). */
    public function isView(string $path): bool
    {
        return str_ends_with(strtolower($path), '.blade.php') || (new ScriptExtractor())->supports($path);
    }

    /**
     * Configuration, migrations and translations (L6.4): code reads them by key (`config('mail.from')`,
     * `__('auth.failed')`) or Artisan runs them, which the trace does not follow.
     */
    public function untracedFile(string $path): ?string
    {
        return match (true) {
            1 === preg_match('#^config/(.+)\.php$#', $path, $m) => \sprintf("Changed configuration: the trace does not follow config() reads. Test the features that use config('%s.…'), and the services it sets up, in each environment whose .env changes its values.", str_replace('/', '.', $m[1])),
            1 === preg_match('#^database/migrations/.+\.php$#', $path) => 'Changed migration: it changes the database when it runs (php artisan migrate), which the trace does not follow. Run it on a copy of production data, test its rollback, and test the features that read or write the tables it changes.',
            1 === preg_match('#^(?:resources/)?lang/(?:vendor/[^/]+/)?([^/]+)\.json$#', $path, $m) => \sprintf("Changed translation: the trace does not follow __() and @lang. Check the pages that show the texts it changes in the '%s' locale.", $m[1]),
            1 === preg_match('#^(?:resources/)?lang/(?:vendor/([^/]+)/)?([^/]+)/(.+)\.php$#', $path, $m) => \sprintf("Changed translation: the trace does not follow __(), trans() and @lang. Check the pages that show texts from '%s%s.…' in the '%s' locale.", '' === $m[1] ? '' : $m[1] . '::', str_replace('/', '.', $m[3]), $m[2]),
            default => null,
        };
    }

    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, ?Component $owner): ?string
    {
        if (!$this->isView($path)) {
            return null;
        }

        return match (true) {
            1 === preg_match('#^resources/views/errors/(\d{3}|[45]xx)\.blade\.php$#', $path, $m) => \sprintf('Changed view reaches no entry point: Laravel renders it for HTTP %s errors. Cause such an error to test it.', $m[1]),
            1 === preg_match('#^resources/views/vendor/(mail|notifications)/#', $path) => 'Changed view reaches no entry point: it overrides a view the framework renders for e-mails. Send the e-mails and notifications that use it.',
            str_starts_with($path, 'resources/views/vendor/pagination/') => 'Changed view reaches no entry point: it overrides the pagination links the framework renders. Test the paginated lists.',
            1 === preg_match('#^resources/(js|ts)/(Pages|pages)/#', $path) => 'Changed Inertia page reaches no entry point: no controller or route the index knows renders it (Inertia::render(), inertia(), Route::inertia()). Find the pages that show it and test them by hand.',
            !str_ends_with(strtolower($path), '.blade.php') => 'Changed front-end file reaches no entry point: no Inertia page or template the index knows imports it or loads it with @vite, directly or through other files (computed imports and import.meta.glob() are not followed). Find the pages that use it and test them by hand.',
            default => 'Changed view reaches no entry point: no route, controller, mailable, component or other view the index knows renders it. Find the pages that show it and test them by hand.',
        };
    }
}
