<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Facades as `facade` edges, facade → the class it stands for (v0.2 stage L5.2). A call
 * `Payment::charge()` is stored as a call of `App\Facades\Payment::charge()`, which the facade
 * forwards to the object the container resolves; with the edge, the tracer lifts a changed
 * `charge()` of that class to the facade's, where the callers are.
 *
 * - A facade class extends Illuminate\Support\Facades\Facade (perhaps through the project's own
 *   base facade). Its accessor is a class, or a container alias resolved through the application's
 *   bindings of that alias (BindingCollector); every class bound to it is an edge.
 * - A real-time facade (`use Facades\App\Services\Gateway;`) stands for the class named after the
 *   `Facades\` prefix. It has no class of its own: it is found among the calls.
 *
 * Laravel's own facades stand for framework classes, which hold no application code, so their
 * calls are not linked. Facades declared under tests/ are left out.
 */
final class FacadeDerivation
{
    public const string KIND = 'facade';
    private const string FACADE_CLASS = 'illuminate\support\facades\facade';
    private const string REAL_TIME = 'Facades\\';
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        /** @var array<string, list<string>> lowercase alias → bound classes */
        $aliases = [];
        foreach ($view->configFacts([LaravelFacts::BINDING]) as ['path' => $path, 'fact' => $fact]) {
            if ($fact->bool('alias') && '' !== $fact->value && !str_starts_with($path, self::TESTS)) {
                $aliases[strtolower($fact->subject)][] = $fact->value;
            }
        }

        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::FACADE]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS) || !$chain->extends(strtolower($fact->subject), self::FACADE_CLASS)) {
                continue;
            }
            $targets = match (true) {
                $fact->bool('dynamic') => [],
                $fact->bool('alias') => array_values(array_unique($aliases[strtolower($fact->value)] ?? [])),
                default => [$fact->value],
            };
            if ([] === $targets) {
                $why = $fact->bool('dynamic') ? 'its accessor is computed' : \sprintf("nothing in the application binds its accessor '%s'", $fact->value);
                $issues[] = new Issue('facade_accessor_unresolved', $fact->subject, \sprintf('The facade %s at %s:%d is not linked to a class: %s.', $fact->subject, $path, $fact->line, $why), $path, $fact->line);
                continue;
            }
            $via = $fact->bool('alias') ? \sprintf("accessor '%s'", $fact->value) : 'accessor';
            foreach ($targets as $target) {
                self::add($edges, new DerivedEdge(SymbolId::classLike($fact->subject), SymbolId::classLike($target), self::KIND, Strength::Proven, $via, '*', $path, $fact->line));
            }
        }

        foreach ($view->firstEdgePerTargetLike([strtolower(self::REAL_TIME) . '%']) as $site) {
            $separator = strpos($site['dst_display'], '::');
            $facade = false === $separator ? $site['dst_display'] : substr($site['dst_display'], 0, $separator);
            $target = substr($facade, \strlen(self::REAL_TIME));
            if (str_starts_with($facade, self::REAL_TIME) && '' !== $target) {
                self::add($edges, new DerivedEdge(SymbolId::classLike($facade), SymbolId::classLike($target), self::KIND, Strength::Proven, 'real-time facade', '*', $site['path'], $site['line']));
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], $issues);
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private static function add(array &$edges, DerivedEdge $edge): void
    {
        $edges[$edge->source->key . "\0" . $edge->target->key] ??= $edge;
    }
}
