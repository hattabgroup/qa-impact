<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * The Filament panels of a snapshot and what each serves (v0.2 stage L7.1), read from the
 * `panel()` method of each PanelProvider (FilamentCollector):
 *
 * - classes it lists: `->resources([…])`, `->pages([…])`, `->widgets([…])`, Filament's own
 *   (`Filament\Pages\Dashboard`) included, and the app's pages given to `->login()`,
 *   `->registration()`, `->profile()`, `->tenantRegistration()` and the like;
 * - classes it discovers: `->discoverResources(in: app_path('Filament/Resources'), for:
 *   'App\Filament\Resources')` and the same for pages, widgets and clusters. A class counts when it
 *   is declared under that directory, in that namespace, is not abstract, and extends Filament's
 *   base class of the kind. Filament's classes are in vendor/, so the base is recognised by name:
 *   `Filament\Resources\Resource`, `Filament\Clusters\Cluster`, a class under `Filament\Pages\`
 *   (not a simple page such as `Tenancy\RegisterTenant`, which discovery skips) or `Filament\Widgets\`.
 *
 * A resource's parts (stage L7.2) are what its `getPages()`, `getRelations()` and `getWidgets()` return
 * (its own, or the nearest ancestor's), each a class the snapshot declares: `location` is where the
 * class is declared, `declared` where the resource names it.
 *
 * Issues: `filament_discovery_dynamic` for a discovery whose directory or namespace is computed.
 *
 * @internal
 */
final class FilamentPanels
{
    public const string PROVIDER = 'filament\panelprovider';

    /** Pages outside Filament\Pages\Page: `->login()`, `->tenantRegistration()` and the like register them */
    private const array SIMPLE_PAGES = ['filament\pages\simplepage', 'filament\pages\basepage', 'filament\pages\tenancy\registertenant'];

    /**
     * @param list<array{id: string, path: string, provider: string, default: bool, location: array{string, int}, members: list<array{kind: string, class: string, via: string, location: ?array{string, int}, parts: list<array{kind: string, name: string, class: string, path: string, location: array{string, int}, declared: array{string, int}}>}>, middleware: list<string>, auth_middleware: list<string>}> $panels
     * @param list<Issue> $issues
     */
    private function __construct(public readonly array $panels, public readonly array $issues) {}

    public static function read(SnapshotView $view, ClassChain $chain): self
    {
        $panels = [];
        $issues = [];
        $resources = self::resourceFacts($view);
        foreach ($view->configFacts([LaravelFacts::FILAMENT_PANEL]) as ['path' => $path, 'fact' => $fact]) {
            $provider = substr($fact->subject, 0, (int) strpos($fact->subject, '::'));
            if (str_starts_with($path, 'tests/') || '' === $provider || !$chain->extends(SymbolId::classLike($provider)->key, self::PROVIDER)) {
                continue;
            }
            $members = [];
            foreach (['resources', 'pages', 'widgets'] as $kind) {
                foreach (self::strings($fact->data[$kind] ?? []) as $class) {
                    $members[SymbolId::classLike($class)->key] ??= ['kind' => $kind, 'class' => $class, 'via' => '->' . $kind . '()', 'location' => self::declaration($view, $class)];
                }
            }
            foreach (\is_array($fact->data['page_methods'] ?? null) ? $fact->data['page_methods'] : [] as $page) {
                if (\is_array($page) && \is_string($page['class'] ?? null) && '' !== $page['class'] && \is_string($page['method'] ?? null)) {
                    $members[SymbolId::classLike($page['class'])->key] ??= ['kind' => 'pages', 'class' => $page['class'], 'via' => '->' . $page['method'] . '()', 'location' => self::declaration($view, $page['class'])];
                }
            }
            foreach (\is_array($fact->data['discover'] ?? null) ? $fact->data['discover'] : [] as $discover) {
                $kind = \is_array($discover) && \is_string($discover['kind'] ?? null) ? $discover['kind'] : '';
                $in = \is_array($discover) && \is_string($discover['in'] ?? null) ? trim($discover['in'], '/') : '';
                $for = \is_array($discover) && \is_string($discover['for'] ?? null) ? trim($discover['for'], '\\') : '';
                if ('' === $in || '' === $for) {
                    $issues[] = new Issue('filament_discovery_dynamic', $fact->subject, \sprintf('The %s panel discovers %s in a computed directory or namespace at %s:%d; those it finds there are not read.', $fact->name, $kind, $path, $fact->line), $path, $fact->line);
                    continue;
                }
                foreach ($view->symbolsWithPrefix(strtolower($for) . '\\', ['class']) as $symbol) {
                    if (!str_starts_with($symbol['path'], $in . '/') || \in_array('abstract', explode(' ', $symbol['flags']), true) || $kind !== self::kindOf($chain, $symbol['display'])) {
                        continue;
                    }
                    $members[$symbol['key']] ??= ['kind' => $kind, 'class' => $symbol['display'], 'via' => \sprintf('discovered in %s', $in), 'location' => [$symbol['path'], $symbol['line']]];
                }
            }
            uasort($members, static fn(array $a, array $b): int => [$a['kind'], $a['class']] <=> [$b['kind'], $b['class']]);
            $members = array_map(static fn(array $m): array => $m + ['parts' => 'resources' === $m['kind'] ? self::parts($view, $chain, $resources, $m['class']) : []], $members);
            $panels[] = [
                'id' => $fact->name,
                'path' => $fact->value,
                'provider' => $provider,
                'default' => true === ($fact->data['default'] ?? false),
                'location' => [$path, $fact->line],
                'members' => array_values($members),
                'middleware' => self::strings($fact->data['middleware'] ?? []),
                'auth_middleware' => self::strings($fact->data['auth_middleware'] ?? []),
            ];
        }
        usort($panels, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

        return new self($panels, $issues);
    }

    /** What Filament class a class is, by the Filament base it extends: resources, pages, widgets, clusters or ''. */
    public static function kindOf(ClassChain $chain, string $class): string
    {
        foreach (\array_slice($chain->ancestry($class), 1) as $ancestor) {
            $ancestor = strtolower(ltrim($ancestor, '\\'));
            $kind = match (true) {
                'filament\resources\resource' === $ancestor => 'resources',
                'filament\clusters\cluster' === $ancestor => 'clusters',
                // Discovery takes Page's subclasses, not simple pages (login, tenant registration), which a method registers.
                \in_array($ancestor, self::SIMPLE_PAGES, true) || str_starts_with($ancestor, 'filament\pages\auth\\') => null,
                str_starts_with($ancestor, 'filament\pages\\') => 'pages',
                str_starts_with($ancestor, 'filament\widgets\\') => 'widgets',
                default => null,
            };
            if (null !== $kind) {
                return $kind;
            }
        }

        return '';
    }

    /**
     * @return array<string, array<string, array{items: list<mixed>, path: string, line: int}>> class key → pages|relations|widgets → the method's array
     */
    private static function resourceFacts(SnapshotView $view): array
    {
        $facts = [];
        foreach ($view->configFacts([LaravelFacts::FILAMENT_RESOURCE]) as ['path' => $path, 'fact' => $fact]) {
            $class = substr($fact->subject, 0, (int) strpos($fact->subject, '::'));
            if ('' !== $class && !str_starts_with($path, 'tests/')) {
                $facts[SymbolId::classLike($class)->key][$fact->name] = ['items' => array_values(\is_array($fact->data['items'] ?? null) ? $fact->data['items'] : []), 'path' => $path, 'line' => $fact->line];
            }
        }

        return $facts;
    }

    /**
     * A resource's pages, relation managers and widgets that the snapshot declares, each read from the
     * resource or its nearest ancestor that has the method.
     *
     * @param array<string, array<string, array{items: list<mixed>, path: string, line: int}>> $facts
     *
     * @return list<array{kind: string, name: string, class: string, path: string, location: array{string, int}, declared: array{string, int}}>
     */
    private static function parts(SnapshotView $view, ClassChain $chain, array $facts, string $resource): array
    {
        $parts = [];
        foreach (['pages', 'relations', 'widgets'] as $kind) {
            foreach ($chain->ancestry($resource) as $class) {
                $fact = $facts[SymbolId::classLike($class)->key][$kind] ?? null;
                if (null === $fact) {
                    continue;
                }
                foreach ($fact['items'] as $item) {
                    $page = \is_array($item) ? $item : [];
                    $partClass = \is_string($page['class'] ?? null) ? $page['class'] : '';
                    $location = '' === $partClass ? null : self::declaration($view, $partClass);
                    if (null !== $location) {
                        $parts[] = ['kind' => $kind, 'name' => \is_string($page['name'] ?? null) ? $page['name'] : '', 'class' => $partClass, 'path' => \is_string($page['path'] ?? null) ? $page['path'] : '', 'location' => $location, 'declared' => [$fact['path'], \is_int($page['line'] ?? null) ? $page['line'] : $fact['line']]];
                    }
                }
                break;
            }
        }

        return $parts;
    }

    /**
     * Where the snapshot declares a class; null for one it doesn't hold (Filament's own).
     *
     * @return array{string, int}|null
     */
    private static function declaration(SnapshotView $view, string $class): ?array
    {
        $key = SymbolId::classLike($class)->key;
        foreach ($view->symbolsWithPrefix($key, ['class']) as $symbol) {
            if ($key === $symbol['key']) {
                return [$symbol['path'], $symbol['line']];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $list): array
    {
        return array_values(array_filter(\is_array($list) ? $list : [], 'is_string'));
    }
}
