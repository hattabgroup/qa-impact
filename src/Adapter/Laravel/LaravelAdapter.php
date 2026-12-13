<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Laravel\Extractor\ComposerExtractor;
use QaImpact\Adapter\Laravel\Extractor\LaravelPhpExtractor;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;

/**
 * Laravel 12 and 13; 11 works; 10 and older best effort (D22). Read statically: the app is never
 * booted, and `php artisan route:list` is not an input (D19).
 *
 * Stages L3.1–L3.2: the adapter, its detection, file rules and version, and the facts of its
 * Composer files and of routes and middleware. It joins AdapterRegistry (and so
 * `adapters: auto`) once it derives routes (L3.3).
 */
final class LaravelAdapter implements FrameworkAdapter
{
    public function id(): string
    {
        return 'laravel';
    }

    public function version(): string
    {
        return '1';
    }

    /** A Laravel application requires laravel/framework in its composer.json (a package requires illuminate/*). */
    public function detect(RepositoryTree $tree): bool
    {
        $manifest = $tree->read('composer.json');
        if (null === $manifest) {
            return false;
        }
        $data = json_decode($manifest, true);

        return \is_array($data) && \is_array($data['require'] ?? null) && isset($data['require'][ComposerFacts::FRAMEWORK]);
    }

    public function descriptor(): AdapterDescriptor
    {
        return LaravelDescriptor::create();
    }

    public function files(): AdapterFiles
    {
        return new LaravelFiles();
    }

    public function fileExtractors(): array
    {
        return [new ComposerExtractor(), new LaravelPhpExtractor()];
    }

    public function environmentFiles(): array
    {
        return [];
    }

    public function derive(SnapshotView $view): DerivedFacts
    {
        return new DerivedFacts();
    }

    public function frameworkDispatchedMethods(): array
    {
        return [];
    }
}
