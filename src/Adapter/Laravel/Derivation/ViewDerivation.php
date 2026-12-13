<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Views (v0.2 stage L6.1): edges to the `file:` node of each Blade template, so a changed template
 * reaches what renders it. All have role `call`, followed from the template to what uses it.
 *
 * - `view`: PHP code → the view it renders (`view()`, `View::make()`, `response()->view()`,
 *   `new Content(view: …)`); `->view()`, `->markdown()` and `->text()` on other receivers are
 *   inferred and count only when the view exists;
 * - `view_layout`: a template → the layout it `@extends`;
 * - `view_include`: a template → what it includes (`@include*`, `@each`); `@includeFirst` the
 *   first candidate that exists;
 * - `view_component`: a template → an anonymous component's template (`<x-alert>`) or the view
 *   of `@component('alert')`;
 * - `view_class`: a template → a class component's `render()`, and its constructor when it
 *   declares one (`<x-alert>` → `App\View\Components\Alert`).
 *
 * A computed name that starts with literal text (`@include('auth.form-' . $method)`,
 * `view("errors.{$code}")`) links, inferred, every view whose name starts with it.
 *
 * `Route::view()` routes target their template (RouteEntryPoints). Livewire is LivewireDerivation's.
 * Issues: `dynamic_view_name` (a hint: a computed name in a traced method or template that matches
 * no view),
 * `view_not_found` (a literal name with no file; a package's namespace only when its directory is
 * indexed) and `view_component_unresolved` (once per component name). Templates and code under
 * tests/ are left out.
 */
final class ViewDerivation
{
    public const string VIEW = 'view';
    public const string LAYOUT = 'view_layout';
    public const string INCLUDE = 'view_include';
    public const string COMPONENT = 'view_component';
    public const string COMPONENT_CLASS = 'view_class';
    public const string DYNAMIC = 'dynamic_view_name';

    private const array BLADE_KINDS = ['layout' => self::LAYOUT, 'include' => self::INCLUDE, 'component_view' => self::COMPONENT];

    public static function derive(SnapshotView $view, ViewFiles $files): DerivedFacts
    {
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        $issues = [];
        /** @var array<string, true> $unresolved component names already reported */
        $unresolved = [];
        foreach ($view->configFacts([LaravelFacts::VIEW, LaravelFacts::BLADE]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, 'tests/')) {
                continue;
            }
            $blade = LaravelFacts::BLADE === $fact->type;
            // Livewire is LivewireDerivation's, @vite ScriptDerivation's.
            if ($blade && 'component' !== $fact->subject && !isset(self::BLADE_KINDS[$fact->subject])) {
                continue;
            }
            $source = $blade ? SymbolId::file($path) : SymbolId::fromDisplay($fact->subject);
            $kind = $blade ? self::BLADE_KINDS[$fact->subject] ?? self::COMPONENT : self::VIEW;
            if ($fact->bool('dynamic')) {
                // A name with a literal start may be any view under it: each is inferred.
                $candidates = '' === $fact->string('prefix') ? [] : $files->withPrefix($fact->string('prefix'));
                foreach ($candidates as $file) {
                    self::add($edges, new DerivedEdge($source, SymbolId::file($file), $kind, Strength::Inferred, $fact->string('expression'), '*', $path, $fact->line));
                }
                if ([] === $candidates) {
                    $issues[] = new Issue(self::DYNAMIC, $source->key, $fact->string('expression'), $path, $fact->line);
                }
                continue;
            }
            if ($blade && 'component' === $fact->subject) {
                if (!self::component($edges, $view, $files, $source, $fact, $path) && !isset($unresolved[strtolower($fact->value)]) && $files->knowsNamespace($fact->value)) {
                    // Once per name: icon packages (`<x-heroicon-o-x-mark>`) register components the index can't see.
                    $unresolved[strtolower($fact->value)] = true;
                    $issues[] = new Issue('view_component_unresolved', $source->key, \sprintf('No class or template in the index renders the component %s, first used at %s:%d; a package may register it.', $fact->name, $path, $fact->line), $path, $fact->line);
                }
                continue;
            }
            $file = self::first($files, $fact);
            $loose = $fact->bool('loose');
            if (null === $file) {
                if (!$loose && $files->knowsNamespace($fact->value)) {
                    $issues[] = new Issue('view_not_found', $source->key, \sprintf("No file renders the view '%s' used at %s:%d.", $fact->value, $path, $fact->line), $path, $fact->line);
                }
                continue;
            }
            $via = $blade ? \sprintf("%s('%s')", $fact->name, $fact->value) : \sprintf("%s('%s')", rtrim($fact->name, '()'), $fact->value);
            self::add($edges, new DerivedEdge($source, SymbolId::file($file), $kind, $loose ? Strength::Inferred : Strength::Proven, $via, '*', $path, $fact->line));
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], $issues);
    }

    /** The file of the view, or of the first candidate that exists (`@includeFirst`, `View::first()`). */
    private static function first(ViewFiles $files, ConfigFact $fact): ?string
    {
        $candidates = $fact->data['candidates'] ?? [$fact->value];
        foreach (\is_array($candidates) ? $candidates : [] as $candidate) {
            if (\is_string($candidate) && null !== ($file = $files->resolve($candidate))) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Links a component tag to what renders it; false when nothing in the index does.
     *
     * @param array<string, DerivedEdge> $edges
     */
    private static function component(array &$edges, SnapshotView $view, ViewFiles $files, SymbolId $source, ConfigFact $fact, string $path): bool
    {
        $target = $files->component($fact->value);
        if (null === $target) {
            return false;
        }
        if (isset($target['file'])) {
            self::add($edges, new DerivedEdge($source, SymbolId::file($target['file']), self::COMPONENT, Strength::Proven, $fact->name, '*', $path, $fact->line));

            return true;
        }
        $constructor = SymbolId::method($target['class'], '__construct');
        foreach ([SymbolId::method($target['class'], 'render'), ...([] === $view->declared([$constructor->key]) ? [] : [$constructor])] as $method) {
            self::add($edges, new DerivedEdge($source, $method, self::COMPONENT_CLASS, Strength::Proven, $fact->name, '*', $path, $fact->line));
        }

        return true;
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        $edges[$edge->kind . "\0" . $edge->source->key . "\0" . $edge->target->key] ??= $edge;
    }
}
