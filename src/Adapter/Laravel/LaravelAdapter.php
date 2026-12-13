<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Laravel\Derivation\BindingDerivation;
use QaImpact\Adapter\Laravel\Derivation\ClassChain;
use QaImpact\Adapter\Laravel\Derivation\CommandEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\EventDerivation;
use QaImpact\Adapter\Laravel\Derivation\FacadeDerivation;
use QaImpact\Adapter\Laravel\Derivation\JobDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\RouteIssues;
use QaImpact\Adapter\Laravel\Derivation\ScheduleEntryPoints;
use QaImpact\Adapter\Laravel\Extractor\ComposerExtractor;
use QaImpact\Adapter\Laravel\Extractor\LaravelPhpExtractor;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;

/**
 * Laravel 12 and 13; 11 works; 10 and older best effort (D22). Read statically: the app is never
 * booted, and `php artisan route:list` is not an input (D19).
 *
 * Stage L3: routes and their middleware become `route` and `route_group` entry points; L4 commands
 * and scheduled tasks; L5 the container's bindings, facades, jobs and events.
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
        $routes = RouteDerivation::derive($view);
        $facts = RouteEntryPoints::derive($view, $routes);
        $chain = ClassChain::read($view);
        $commands = CommandEntryPoints::derive($view, $chain);
        $schedule = ScheduleEntryPoints::derive($view, $chain, $commands);
        $bindings = BindingDerivation::derive($view);
        $facades = FacadeDerivation::derive($view, $chain);
        $jobs = JobDerivation::derive($view, $chain);
        $events = EventDerivation::derive($view, $chain);

        return new DerivedFacts(
            [...$facts->edges, ...$bindings->edges, ...$facades->edges, ...$jobs->edges, ...$events->edges],
            [...$facts->entryPoints, ...$commands->entryPoints, ...$jobs->entryPoints, ...$schedule->entryPoints],
            $facts->components,
            [...$facts->issues, ...RouteIssues::derive($view, $routes), ...$commands->issues, ...$schedule->issues, ...$bindings->issues, ...$facades->issues, ...$jobs->issues, ...$events->issues],
        );
    }

    public function frameworkDispatchedMethods(): array
    {
        return [];
    }
}
