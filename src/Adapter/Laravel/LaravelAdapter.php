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
use QaImpact\Adapter\Laravel\Derivation\FilamentDerivation;
use QaImpact\Adapter\Laravel\Derivation\FilamentPanels;
use QaImpact\Adapter\Laravel\Derivation\FrameworkCallDerivation;
use QaImpact\Adapter\Laravel\Derivation\HintDerivation;
use QaImpact\Adapter\Laravel\Derivation\InertiaDerivation;
use QaImpact\Adapter\Laravel\Derivation\JobDerivation;
use QaImpact\Adapter\Laravel\Derivation\LivewireComponents;
use QaImpact\Adapter\Laravel\Derivation\LivewireDerivation;
use QaImpact\Adapter\Laravel\Derivation\MailDerivation;
use QaImpact\Adapter\Laravel\Derivation\ModelEventDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\RouteIssues;
use QaImpact\Adapter\Laravel\Derivation\ScheduleEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\ScopeDerivation;
use QaImpact\Adapter\Laravel\Derivation\ScriptDerivation;
use QaImpact\Adapter\Laravel\Derivation\ViewDerivation;
use QaImpact\Adapter\Laravel\Derivation\ViewFiles;
use QaImpact\Adapter\Laravel\Extractor\BladeExtractor;
use QaImpact\Adapter\Laravel\Extractor\ComposerExtractor;
use QaImpact\Adapter\Laravel\Extractor\LaravelPhpExtractor;
use QaImpact\Adapter\Laravel\Extractor\ScriptExtractor;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;

/**
 * Laravel 12 and 13; 11 works; 10 and older best effort (D22). Read statically: the app is never
 * booted, and `php artisan route:list` is not an input (D19).
 *
 * Stage L3: routes and their middleware become `route` and `route_group` entry points; L4 commands
 * and scheduled tasks; L5 the container's bindings, facades, jobs, events, model events, mail and scopes,
 * and hints for what Laravel runs in ways the trace cannot follow (policies, accessors, providers …);
 * L6 views; L7 Filament.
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
        return [new ComposerExtractor(), new LaravelPhpExtractor(), new BladeExtractor(), new ScriptExtractor()];
    }

    public function environmentFiles(): array
    {
        return [];
    }

    public function derive(SnapshotView $view): DerivedFacts
    {
        $routes = RouteDerivation::derive($view);
        $chain = ClassChain::read($view);
        $commands = CommandEntryPoints::derive($view, $chain);
        $views = ViewFiles::read($view);
        $livewire = LivewireComponents::read($view, $chain);
        $pages = InertiaDerivation::pages($view);
        $parts = [
            RouteEntryPoints::derive($view, $routes, $views, $livewire, $pages),
            new DerivedFacts([], [], [], RouteIssues::derive($view, $routes)),
            $commands,
            JobDerivation::derive($view, $chain),
            ScheduleEntryPoints::derive($view, $chain, $commands),
            BindingDerivation::derive($view),
            FacadeDerivation::derive($view, $chain),
            EventDerivation::derive($view, $chain),
            ModelEventDerivation::derive($view, $chain),
            MailDerivation::derive($view, $chain),
            FrameworkCallDerivation::derive($view, $chain),
            ScopeDerivation::derive($view, $chain),
            HintDerivation::derive($view, $chain, $routes),
            ViewDerivation::derive($view, $views),
            LivewireDerivation::derive($view, $chain, $livewire, $views),
            InertiaDerivation::derive($view, $pages, $routes),
            ScriptDerivation::derive($view),
            FilamentDerivation::derive($view, FilamentPanels::read($view, $chain)),
        ];

        return new DerivedFacts(
            array_merge(...array_map(static fn(DerivedFacts $p): array => $p->edges, $parts)),
            array_merge(...array_map(static fn(DerivedFacts $p): array => $p->entryPoints, $parts)),
            array_merge(...array_map(static fn(DerivedFacts $p): array => $p->components, $parts)),
            array_merge(...array_map(static fn(DerivedFacts $p): array => $p->issues, $parts)),
        );
    }

    public function frameworkDispatchedMethods(): array
    {
        return [];
    }
}
