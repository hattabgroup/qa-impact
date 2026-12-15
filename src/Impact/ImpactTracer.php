<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Adapter\EdgeRole;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Breadth-first search backwards from a seed to the entry points that can run it.
 *
 * A state is (symbol, area). The trace starts in the seed's area ("*" = any); following an
 * area-specific hop narrows "*" to that area, and a hop of another area is never followed. An
 * entry point counts only when its area is compatible with the state that reaches it. This is how
 * a frontend-only preference stays out of REST results, and the other way round.
 *
 * A state also records why the symbol is in the trace:
 *
 *   runs      its code runs the changed code (the seed, a caller, a subclass inheriting a method
 *             that runs it, or an observer, plugin …);
 *   dispatch  a call to it may be dispatched to the changed code (reached by lifting a method to a
 *             supertype or a bound interface, or seeded by a changed binding or alias).
 *
 * Edge kinds are told apart by their role in the adapters' descriptors, never by name.
 *
 * Only a method that runs the changed code is inherited by subclasses: when C::m overrides T::m,
 * another subclass D inheriting T::m runs T's code, not C's. Without this rule a trace zigzags up
 * and down the type hierarchy and can cover most of a large code base.
 *
 * A non-virtual call (`parent::m()`, `self::m()`, `T::m()`; not `static::m()`) runs exactly the
 * method it names, so it never reaches C's override through a lifted T::m. Without this rule, a
 * change in one block's `_construct()` reaches every block whose `_construct()` calls
 * `parent::_construct()`. A static call of a method T doesn't declare is forwarded by T's
 * `__callStatic` to an object (a Laravel facade), so it is followed like any call.
 *
 * A trace lifted from C into a generic supertype declared in another component is scoped to C
 * (ImpactGraph::dispatchScope(), ADR 0006): it follows only callers in C's component, which end the
 * scope, and callers in the components of C's supertypes, which stay scoped; other callers are
 * counted in a `dispatch_scoped` note. Without this rule, a new override of a method of a class
 * like Magento's AbstractModel or Template reaches nearly every page of the store.
 *
 * A lifted state remembers the class C it was lifted from. A `$this->m()` call inside T (a call
 * edge within one class) reaches C's code only when the object is a C, so it is followed as C::x
 * (C inherits x), and dropped when C declares its own x. Other subclasses of T are not reached.
 *
 * Depth counts calls, not moves within the type hierarchy (member, inherited, implements, extends).
 * A trace stops after max_states states (a guard; it makes the result partial like the other limits).
 * Breadth-first order gives shortest paths; ties keep the lexically smallest hop sequence because
 * hops are expanded in sorted order. Cycles end at already-visited states.
 */
final class ImpactTracer
{
    public function __construct(
        private readonly int $maxDepth = 8,
        private readonly int $maxFanout = 200,
        private readonly int $maxStates = self::MAX_STATES,
    ) {}

    public const int MAX_STATES = 50000;

    /** PHP hops that lift a method to a type its callers may be typed against; bindings do too. */
    private const array LIFTS = ['implements', 'extends'];

    public function trace(Seed $seed, ImpactGraph $graph): TraceOutcome
    {
        $lifts = [...self::LIFTS, ...$graph->kinds->edgeKindsWith(EdgeRole::Binding)];
        $creates = $graph->kinds->edgeKindsWith(EdgeRole::Creates);
        // A changed binding or alias changes what calls to the bound type dispatch to.
        $mode = 'runs';
        foreach (Seed::CONFIGURATION === $seed->origin ? $graph->kinds->edgeKindsWith(EdgeRole::Binding, EdgeRole::Alias) : [] as $kind) {
            if (str_starts_with($seed->change, $kind . '_')) {
                $mode = 'dispatch';
            }
        }
        $start = self::state($seed->node->key, $seed->area, $mode, null, null);
        /** @var array<string, array{node: SymbolId, area: string, mode: string, context: ?string, scope: ?string, depth: int, length: int, strength: Strength, parent: ?string, hop: ?Hop}> $states */
        $states = [$start => ['node' => $seed->node, 'area' => $seed->area, 'mode' => $mode, 'context' => null, 'scope' => null, 'depth' => 0, 'length' => 0, 'strength' => Strength::Proven, 'parent' => null, 'hop' => null]];
        $alternatives = [];
        $queue = [$start];
        /** @var array<string, array{EntryPoint, string}> $reached ep id → [entry point, state] */
        $reached = [];
        $notes = [];
        // A property is traced from its class, but what is noted about it (Laravel's $with) is noted.
        foreach (null === $seed->changed ? [] : $graph->notesFor($seed->changed) as $note) {
            $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
        }
        $truncations = [];
        $followed = [];
        /** @var array<string, array{member: string, calls: array{total: int, sites: list<\QaImpact\Index\IndexedUnresolved>}, methods: array<string, true>}> $possible */
        $possible = [];

        for ($i = 0; $i < \count($queue); ++$i) {
            $key = $queue[$i];
            $state = $states[$key];
            $scope = $state['scope'];
            $outside = 0;

            foreach ($graph->entryPointsAt($state['node']) as $ep) {
                // An entry point that targets a class (a page creating it) runs that class's code, not a subclass's.
                if ('runs' !== $state['mode'] && true === $graph->kinds->entryPointKind($ep->kind)?->targetsClass) {
                    continue;
                }
                if (null !== $scope && ImpactGraph::SCOPE_OUTSIDE === $graph->scopeWhere($scope, $ep->location->path)) {
                    ++$outside;
                    continue;
                }
                if (self::compatible($state['area'], $ep->area) && !isset($reached[$ep->id . "\0" . $ep->target->key])) {
                    $reached[$ep->id . "\0" . $ep->target->key] = [$ep, $key];
                }
            }
            foreach ($graph->notesFor($state['node']) as $note) {
                $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
            }
            $unresolvedCalls = $graph->possibleCallers($state['node']);
            if (null !== $unresolvedCalls && $unresolvedCalls['total'] > 0) {
                $member = substr($state['node']->display, (int) strrpos($state['node']->display, '::') + 2, -2);
                $possible[strtolower($member)]['member'] = $member;
                $possible[strtolower($member)]['calls'] = $unresolvedCalls;
                $possible[strtolower($member)]['methods'][$state['node']->display] = true;
            }

            $hops = array_values(array_filter(
                $graph->predecessors($state['node']),
                // A view creates exactly its object's class, as a page does: never through a lifted method.
                static fn(Hop $h): bool => self::compatible($state['area'], $h->area) && ('runs' === $state['mode'] || ('inherited' !== $h->kind && !\in_array($h->kind, $creates, true) && !self::isNonVirtualCall($h, $graph))),
            ));
            if (null !== $scope) {
                $inScope = array_values(array_filter($hops, static fn(Hop $h): bool => ImpactGraph::SCOPE_OUTSIDE !== $graph->scopeWhere($scope, $h->location->path)));
                $outside += \count($hops) - \count($inScope);
                $hops = $inScope;
            }
            if ($outside > 0) {
                $note = self::scopedNote($state, $graph, $seed);
                $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
            }
            if ([] === $hops) {
                continue;
            }
            if ($state['depth'] >= $this->maxDepth) {
                $truncations[] = new Truncation($state['node']->display, 'max_depth', \count($hops), 0, $seed->id, $seed->side);
                continue;
            }
            if (\count($hops) > $this->maxFanout) {
                $truncations[] = new Truncation($state['node']->display, 'max_fanout', \count($hops), $this->maxFanout, $seed->id, $seed->side);
                $hops = \array_slice($hops, 0, $this->maxFanout);
            }

            if (\count($states) >= $this->maxStates) {
                $truncations[] = new Truncation($state['node']->display, 'max_states', \count($hops), 0, $seed->id, $seed->side);
                continue;
            }

            foreach ($hops as $hop) {
                $nextScope = $scope;
                if (null !== $state['context'] && self::isSelfCall($hop)) {
                    $original = $hop;
                    $hop = self::onSubclass($hop, $state['context'], $graph);
                    if (null === $hop) {
                        continue;
                    }
                    if ($hop !== $original) {
                        $nextScope = null; // the subclass's own code: back in its component
                    }
                }
                if (null !== $nextScope && ImpactGraph::SCOPE_HOME === $graph->scopeWhere($nextScope, $hop->location->path)) {
                    $nextScope = null;
                }
                $area = '*' === $state['area'] ? $hop->area : $state['area'];
                [$mode, $context] = match (true) {
                    \in_array($hop->kind, $lifts, true) => ['dispatch', $state['context'] ?? self::classOf($state['node']->display)],
                    'member' === $hop->kind => [$state['mode'], $state['context']],
                    default => ['runs', null],
                };
                if (null === $nextScope && null !== $context && \in_array($hop->kind, self::LIFTS, true)) {
                    $nextScope = $graph->dispatchScope($context, self::classOf($hop->from->display));
                }
                $next = self::state($hop->from->key, $area, $mode, $context, $nextScope);
                if (isset($states[$next])) {
                    if ($states[$next]['parent'] !== $key || $states[$next]['hop'] !== $hop) {
                        $alternatives[$next] = ($alternatives[$next] ?? 0) + 1;
                    }
                    continue;
                }
                // Moving within the type hierarchy is not a call: it does not use up the depth budget.
                $depth = $state['depth'] + (\in_array($hop->kind, ImpactGraph::HIERARCHY_HOPS, true) ? 0 : 1);
                $strength = Strength::Inferred === $hop->strength ? Strength::Inferred : $state['strength'];
                $states[$next] = ['node' => $hop->from, 'area' => $area, 'mode' => $mode, 'context' => $context, 'scope' => $nextScope, 'depth' => $depth, 'length' => $state['length'] + 1, 'strength' => $strength, 'parent' => $key, 'hop' => $hop];
                $queue[] = $next;
                $followed[] = $hop;
            }
        }

        $entryPoints = [];
        foreach ($reached as [$ep, $stateKey]) {
            $path = [ImpactGraph::entryHop($ep)];
            for ($cursor = $stateKey; null !== $states[$cursor]['parent']; $cursor = $states[$cursor]['parent']) {
                $hop = $states[$cursor]['hop'];
                \assert(null !== $hop);
                $path[] = $hop;
            }
            $candidate = new ReachedEntryPoint($ep, $seed, $path, $alternatives[$stateKey] ?? 0);
            $best = $entryPoints[$ep->id] ?? null;
            if (null === $best || [$candidate->length(), $candidate->pathKey()] < [$best->length(), $best->pathKey()]) {
                $entryPoints[$ep->id] = $candidate;
            }
        }
        ksort($entryPoints, \SORT_STRING);
        ksort($notes, \SORT_STRING);

        ksort($possible, \SORT_STRING);
        $possibleCallers = [];
        foreach ($possible as $entry) {
            $methods = array_keys($entry['methods']);
            sort($methods, \SORT_STRING);
            $possibleCallers[] = new PossibleCallers($entry['member'], $methods, $entry['calls']['total'], $entry['calls']['sites'], $seed->side);
        }

        // Every symbol whose code can run the change, with its shortest path (scenario `symbol:` selectors).
        $symbols = [];
        foreach ($states as $state) {
            $best = $symbols[$state['node']->key] ?? null;
            if (null === $best || [$state['length'], $state['strength']->rank()] < [$best->hops, $best->strength->rank()]) {
                $symbols[$state['node']->key] = new ReachedSymbol($state['node'], $state['strength'], $state['length'], $seed->id);
            }
        }

        return new TraceOutcome(array_values($entryPoints), $followed, array_values($notes), $truncations, \count($states), $possibleCallers, $symbols);
    }

    /** "*" is compatible with every area; two specific areas only with themselves. */
    public static function compatible(string $a, string $b): bool
    {
        return '*' === $a || '*' === $b || $a === $b;
    }

    private static function state(string $key, string $area, string $mode, ?string $context, ?string $scope): string
    {
        return $key . '@' . $area . '#' . $mode . (null === $context ? '' : '#' . strtolower($context)) . (null === $scope ? '' : '%' . strtolower($scope));
    }

    /**
     * What a scoped state left out: the callers and entry points of other components. The note is
     * about the generic method alone, so the traces of every seed that reach it share it.
     *
     * @param array{node: SymbolId, hop: ?Hop} $state
     */
    private static function scopedNote(array $state, ImpactGraph $graph, Seed $seed): Note
    {
        \assert(null !== $state['hop']);

        return new Note($state['node']->display, 'dispatch_scoped', \sprintf(
            'Code of other modules calls %s on objects of its own: a change in a subclass reaches it only where the subclass\'s module, or a module its supertypes come from, passes it one. Those callers are not followed.',
            $state['node']->display,
        ), $graph->declarationOf($state['node']) ?? $state['hop']->location, $seed->side);
    }

    /** `$this->m()`: a call from a method of a class to a method of the same class. */
    private static function isSelfCall(Hop $hop): bool
    {
        return 'call' === $hop->kind
            && str_contains($hop->from->key, '::')
            && strtolower(self::classOf($hop->from->display)) === strtolower(self::classOf($hop->to->display));
    }

    private static function isNonVirtualCall(Hop $hop, ImpactGraph $graph): bool
    {
        return 'static_call' === $hop->kind && 'late static binding' !== $hop->via && $graph->declares($hop->to->key);
    }

    /**
     * The self-call T::x → T::m as it runs on an object of the subclass the trace was lifted from:
     * C::x → T::m when C inherits x, nothing when C overrides x (or the call is already C's own).
     */
    private static function onSubclass(Hop $hop, string $subclass, ImpactGraph $graph): ?Hop
    {
        $class = self::classOf($hop->from->display);
        if (strtolower($class) === strtolower($subclass)) {
            return $hop;
        }
        $name = substr($hop->from->display, \strlen($class) + 2, -2);
        $own = SymbolId::method($subclass, $name);
        if ($graph->declares($own->key)) {
            return null;
        }

        return new Hop($own, $hop->to, $hop->kind, Strength::Inferred, $hop->area, \sprintf('$this is a %s, which inherits %s() from %s', $subclass, $name, $class), $hop->location);
    }

    private static function classOf(string $display): string
    {
        $separator = strrpos($display, '::');

        return false === $separator ? $display : substr($display, 0, $separator);
    }
}
