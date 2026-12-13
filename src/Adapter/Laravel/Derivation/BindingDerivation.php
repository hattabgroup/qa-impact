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
 * Container bindings as `container_binding` edges, abstract → concrete (v0.2 stage L5.1). The
 * tracer lifts a changed method of the concrete class to the abstract type, where callers typed
 * against it are, and a changed binding reaches every method of the type.
 *
 * Every binding read is an edge: which one wins depends on the order providers register in, and on
 * the environment, which a static reading doesn't know. A binding that applies only sometimes (a
 * contextual one, `#[Bind]` for some environments, `#[BindWhen]`) is inferred. The lifetime and
 * the condition are the edge's `via`, so a change from `bind` to `singleton` is a changed binding.
 * Bindings declared under tests/ are test doubles and are left out.
 */
final class BindingDerivation
{
    public const string KIND = 'container_binding';
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view): DerivedFacts
    {
        /** @var array<string, array{path: string, fact: ConfigFact, vias: array<string, true>, strength: Strength}> $edges */
        $edges = [];
        $issues = [];
        foreach ($view->configFacts([LaravelFacts::BINDING]) as ['path' => $path, 'fact' => $fact]) {
            if (str_starts_with($path, self::TESTS) || $fact->bool('alias')) {
                continue; // a test double; a string alias has no type for callers to be typed against (FacadeDerivation reads it)
            }
            if ('' === $fact->value) {
                $issues[] = new Issue('container_binding_unresolved', $fact->subject, \sprintf('The class bound to %s at %s:%d is built by code, so changes in it are not traced through the binding.', $fact->subject, $path, $fact->line), $path, $fact->line);
                continue;
            }
            if (0 === strcasecmp($fact->subject, $fact->value)) {
                continue;
            }
            [$via, $conditional] = self::via($fact);
            $key = strtolower($fact->subject) . "\0" . strtolower($fact->value);
            $edges[$key] ??= ['path' => $path, 'fact' => $fact, 'vias' => [], 'strength' => Strength::Inferred];
            $edges[$key]['vias'][$via] = true;
            if (!$conditional) {
                $edges[$key]['strength'] = Strength::Proven;
            }
        }
        ksort($edges, \SORT_STRING);

        $derived = [];
        foreach ($edges as $edge) {
            $vias = array_keys($edge['vias']);
            sort($vias, \SORT_STRING);
            $fact = $edge['fact'];
            $derived[] = new DerivedEdge(SymbolId::classLike($fact->subject), SymbolId::classLike($fact->value), self::KIND, $edge['strength'], implode(' | ', $vias), '*', $edge['path'], $fact->line);
        }

        return new DerivedFacts($derived, [], [], $issues);
    }

    /**
     * `singleton`, `bind (property)`, `contextual when App\Http\Controllers\PhotoController`,
     * `bind (attribute) in production, staging`, `singleton (attribute) when a condition holds`.
     *
     * @return array{string, bool} the via, and whether the binding applies only sometimes
     */
    private static function via(ConfigFact $fact): array
    {
        if ('contextual' === $fact->name) {
            $consumers = self::strings($fact->data['when'] ?? []);

            return ['contextual when ' . ([] === $consumers ? '?' : implode(', ', $consumers)), true];
        }
        $source = $fact->string('source');
        $via = $fact->name . ('' === $source ? '' : ' (' . $source . ')');
        if ($fact->bool('condition')) {
            return [$via . ' when a condition holds', true];
        }
        $environments = self::strings($fact->data['environments'] ?? ['*']);
        if (['*'] !== $environments) {
            return [$via . ' in ' . implode(', ', $environments), true];
        }

        return [$via, false];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [];
    }
}
