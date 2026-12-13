<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Livewire (v0.2 stage L6.2). Each component is an entry point, `ep:livewire:<name>`, targeting what
 * Livewire runs for it: a class component's `__invoke()`, or the file of a single- or multi-file
 * component (whose PHP block is analysed with the file as its source, so a changed service reaches it).
 *
 * - `livewire_method`: a class component's `__invoke()` → `render()` and each public method the class
 *   declares (`mount()`, actions, hooks): a request to the component may run any of them;
 * - `livewire_component`: a template → the component it embeds (`<livewire:counter />`,
 *   `@livewire('counter')`), so a changed component reaches the pages around it;
 * - `view`: the default view of a class component without `render()` (`livewire.<name>`), and a
 *   multi-file component's PHP → its template.
 *
 * `Route::livewire()` and `Route::get('/x', Counter::class)` routes target the same symbol
 * (RouteEntryPoints). Issues: `dynamic_view_name` for `<livewire:dynamic-component>` and computed
 * names, `livewire_component_unresolved` once per name the index has no component for.
 */
final class LivewireDerivation
{
    public const string KIND = 'livewire';
    public const string METHOD = 'livewire_method';
    public const string COMPONENT = 'livewire_component';

    public static function derive(SnapshotView $view, ClassChain $chain, LivewireComponents $components, ViewFiles $files): DerivedFacts
    {
        $entryPoints = [];
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        foreach ($components->all() as $component) {
            $target = LivewireComponents::target($component);
            $location = new SourceLocation($view->commit, $component['path'], $component['line']);
            $entryPoints[] = new EntryPoint('ep:livewire:' . $component['name'], self::KIND, '*', $target, Strength::Proven, 'Livewire component ' . $component['name'], '', $location);
            if (null !== $component['class']) {
                self::classEdges($edges, $view, $chain, $files, $component['class'], $component['name'], $component['path'], $component['line']);
            } elseif (null !== $component['template'] && $component['template'] !== $component['file']) {
                self::add($edges, new DerivedEdge($target, SymbolId::file($component['template']), ViewDerivation::VIEW, Strength::Proven, 'multi-file component', '*', $component['path'], 1));
            }
        }
        $issues = [];
        /** @var array<string, true> $unresolved */
        $unresolved = [];
        foreach ($view->configFacts([LaravelFacts::BLADE]) as ['path' => $path, 'fact' => $fact]) {
            if ('livewire' !== $fact->subject || str_starts_with($path, 'tests/')) {
                continue;
            }
            $source = SymbolId::file($path);
            if ($fact->bool('dynamic')) {
                $issues[] = new Issue(ViewDerivation::DYNAMIC, $source->key, $fact->string('expression'), $path, $fact->line);
                continue;
            }
            $component = $components->resolve($fact->value);
            if (null !== $component) {
                self::add($edges, new DerivedEdge($source, LivewireComponents::target($component), self::COMPONENT, Strength::Proven, str_starts_with($fact->name, '@') ? \sprintf("%s('%s')", $fact->name, $fact->value) : $fact->name, '*', $path, $fact->line));
            } elseif (!isset($unresolved[strtolower($fact->value)])) {
                $unresolved[strtolower($fact->value)] = true;
                $issues[] = new Issue('livewire_component_unresolved', $source->key, \sprintf('No Livewire component in the index is named %s, first used at %s:%d; a package may register it.', $fact->value, $path, $fact->line), $path, $fact->line);
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), $entryPoints, [], $issues);
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function classEdges(array &$edges, SnapshotView $view, ClassChain $chain, ViewFiles $files, string $class, string $name, string $path, int $line): void
    {
        $invoke = SymbolId::method($class, '__invoke');
        $render = SymbolId::method($class, 'render');
        self::add($edges, new DerivedEdge($invoke, $render, self::METHOD, Strength::Proven, 'render()', '*', $path, $line));
        foreach ($view->symbolsWithPrefix(SymbolId::classLike($class)->key . '::', ['method']) as $method) {
            $flags = explode(' ', $method['flags']);
            if (\in_array('public', $flags, true) && !\in_array('static', $flags, true) && $method['key'] !== $invoke->key && $method['key'] !== $render->key) {
                self::add($edges, new DerivedEdge($invoke, SymbolId::fromStored($method['key'], $method['display']), self::METHOD, Strength::Proven, 'public method', '*', $method['path'], $method['line']));
            }
        }
        // Without render() in the class or its ancestors, Livewire renders livewire.<name>.
        $renders = array_map(static fn(string $c): string => SymbolId::method($c, 'render')->key, $chain->ancestry($class, LivewireComponents::BASE));
        if ([] === $view->declared($renders) && null !== ($file = $files->resolve('livewire.' . $name))) {
            self::add($edges, new DerivedEdge($render, SymbolId::file($file), ViewDerivation::VIEW, Strength::Proven, \sprintf("default view 'livewire.%s'", $name), '*', $path, $line));
        }
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        $edges[$edge->kind . "\0" . $edge->source->key . "\0" . $edge->target->key] ??= $edge;
    }
}
