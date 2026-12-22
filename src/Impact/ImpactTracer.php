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
 * A state at max_depth is not expanded, but a probe then checks whether its callers, up to
 * PROBE_DEPTH_FACTOR times max_depth, reach an entry point the trace has not: most cuts are above
 * a controller already reached (front controller, application bootstrap), where nothing is lost.
 * The probe does not enter development code (ImpactGraph::$devCode: dev-only Composer packages and
 * test directories), which no production request runs.
 * Breadth-first order gives shortest paths; ties keep the lexically smallest hop sequence because
 * hops are expanded in sorted order. Cycles end at already-visited states.
 */
final class ImpactTracer
{
    public function __construct(
        private readonly int $maxDepth = 8,
        private readonly int $maxFanout = 200,
        private readonly int $maxStates = self::MAX_STATES,
        private readonly int $maxProbeStates = self::MAX_PROBE_STATES,
    ) {}

    public const int MAX_STATES = 50000;

    /** States one trace may spend checking what lies beyond its max_depth cuts (see probe()). */
    public const int MAX_PROBE_STATES = 20000;

    /** How far the probe looks: callers up to this many times max_depth away from the seed. */
    public const int PROBE_DEPTH_FACTOR = 2;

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

        /** @var list<array{string, int}> $deep state key, callers: states at max_depth with callers left */
        $deep = [];

        for ($i = 0; $i < \count($queue); ++$i) {
            $key = $queue[$i];
            $state = $states[$key];
            [$entries, $outside] = self::entryPointsOf($state, $graph);
            foreach ($entries as $ep) {
                $reached[$ep->id . "\0" . $ep->target->key] ??= [$ep, $key];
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

            [$hops, $hopsOutside] = self::callersOf($state, $graph, $creates);
            if ($outside + $hopsOutside > 0) {
                $note = self::scopedNote($state, $graph, $seed);
                $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
            }
            if ([] === $hops) {
                continue;
            }
            if ($state['depth'] >= $this->maxDepth) {
                $deep[] = [$key, \count($hops)];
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
                $followedHop = self::follow($state, $key, $hop, $graph, $lifts);
                if (null === $followedHop) {
                    continue;
                }
                [$next, $nextState] = $followedHop;
                if (isset($states[$next])) {
                    if ($states[$next]['parent'] !== $key || $states[$next]['hop'] !== $nextState['hop']) {
                        $alternatives[$next] = ($alternatives[$next] ?? 0) + 1;
                    }
                    continue;
                }
                $states[$next] = $nextState;
                $queue[] = $next;
                $followed[] = $nextState['hop'];
            }
        }

        // A cut at max_depth matters only when the callers beyond it reach an entry point the trace
        // has not: above a controller there is only the front controller and the application.
        $probed = [];
        $budget = $this->maxProbeStates;
        foreach ($deep as [$key, $callers]) {
            $beyond = $this->probe($key, $states, $reached, $probed, $budget, $graph, $creates, $lifts);
            $truncations[] = new Truncation($states[$key]['node']->display, 'max_depth', $callers, 0, $seed->id, $seed->side, $beyond);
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

    /**
     * The entry points of a state's symbol that count for it, and how many a dispatch scope left out.
     *
     * @param array{node: SymbolId, area: string, mode: string, scope: ?string} $state
     *
     * @return array{list<EntryPoint>, int}
     */
    private static function entryPointsOf(array $state, ImpactGraph $graph): array
    {
        $entries = [];
        $outside = 0;
        foreach ($graph->entryPointsAt($state['node']) as $ep) {
            // An entry point that targets a class (a page creating it) runs that class's code, not a subclass's.
            if ('runs' !== $state['mode'] && true === $graph->kinds->entryPointKind($ep->kind)?->targetsClass) {
                continue;
            }
            if (null !== $state['scope'] && ImpactGraph::SCOPE_OUTSIDE === $graph->scopeWhere($state['scope'], $ep->location->path)) {
                ++$outside;
                continue;
            }
            if (self::compatible($state['area'], $ep->area)) {
                $entries[] = $ep;
            }
        }

        return [$entries, $outside];
    }

    /**
     * The hops to a state's callers the trace may follow, and how many a dispatch scope left out.
     *
     * @param array{node: SymbolId, area: string, mode: string, scope: ?string} $state
     * @param list<string>                                                     $creates
     *
     * @return array{list<Hop>, int}
     */
    private static function callersOf(array $state, ImpactGraph $graph, array $creates): array
    {
        $hops = array_values(array_filter(
            $graph->predecessors($state['node']),
            // A view creates exactly its object's class, as a page does: never through a lifted method.
            static fn(Hop $h): bool => self::compatible($state['area'], $h->area) && ('runs' === $state['mode'] || ('inherited' !== $h->kind && !\in_array($h->kind, $creates, true) && !self::isNonVirtualCall($h, $graph))),
        ));
        if (null === $state['scope']) {
            return [$hops, 0];
        }
        $scope = $state['scope'];
        $inScope = array_values(array_filter($hops, static fn(Hop $h): bool => ImpactGraph::SCOPE_OUTSIDE !== $graph->scopeWhere($scope, $h->location->path)));

        return [$inScope, \count($hops) - \count($inScope)];
    }

    /**
     * The state a hop leads to from a state, or null when the hop does not run the traced code.
     *
     * @param array{node: SymbolId, area: string, mode: string, context: ?string, scope: ?string, depth: int, length: int, strength: Strength, parent: ?string, hop: ?Hop} $state
     * @param list<string> $lifts
     *
     * @return array{string, array{node: SymbolId, area: string, mode: string, context: ?string, scope: ?string, depth: int, length: int, strength: Strength, parent: ?string, hop: Hop}}|null
     */
    private static function follow(array $state, string $key, Hop $hop, ImpactGraph $graph, array $lifts): ?array
    {
        $nextScope = $state['scope'];
        if (null !== $state['context'] && self::isSelfCall($hop)) {
            $original = $hop;
            $hop = self::onSubclass($hop, $state['context'], $graph);
            if (null === $hop) {
                return null;
            }
            // The object is a scope class C: x() called on it is C::x(), which C's own component
            // calls. When a later lift set the context to another class (code of a supertype's
            // component handling the scoped object), the scope stays.
            if ($hop !== $original && null !== $nextScope && strtolower($state['context']) === strtolower($nextScope)) {
                $nextScope = null;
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
        // Moving within the type hierarchy is not a call: it does not use up the depth budget.
        $depth = $state['depth'] + (\in_array($hop->kind, ImpactGraph::HIERARCHY_HOPS, true) ? 0 : 1);
        $strength = Strength::Inferred === $hop->strength ? Strength::Inferred : $state['strength'];

        return [
            self::state($hop->from->key, $area, $mode, $context, $nextScope),
            ['node' => $hop->from, 'area' => $area, 'mode' => $mode, 'context' => $context, 'scope' => $nextScope, 'depth' => $depth, 'length' => $state['length'] + 1, 'strength' => $strength, 'parent' => $key, 'hop' => $hop],
        ];
    }

    /**
     * Follows the callers of a state the trace stopped at max_depth, up to PROBE_DEPTH_FACTOR times
     * max_depth, and returns the ids of the entry points they reach that the trace did not; null
     * when the probe ran out of states. Callers in development code are not followed, and a cut in
     * development code hides nothing. States the trace or an earlier probe of the same trace already
     * visited are not visited again: what lies above them is already known (or already reported).
     *
     * @param array<string, array{node: SymbolId, area: string, mode: string, context: ?string, scope: ?string, depth: int, length: int, strength: Strength, parent: ?string, hop: ?Hop}> $states
     * @param array<string, array{EntryPoint, string}> $reached
     * @param array<string, true>                      $probed
     * @param list<string>                             $creates
     * @param list<string>                             $lifts
     *
     * @return list<string>|null
     */
    private function probe(string $start, array $states, array $reached, array &$probed, int &$budget, ImpactGraph $graph, array $creates, array $lifts): ?array
    {
        $beyond = [];
        $arrival = $states[$start]['hop'];
        if (null !== $arrival && $graph->devCode->contains($arrival->location->path)) {
            return [];
        }
        $queue = [$start];
        $seen = [$start => $states[$start]];
        $horizon = $this->maxDepth * self::PROBE_DEPTH_FACTOR;
        for ($i = 0; $i < \count($queue); ++$i) {
            $state = $seen[$queue[$i]];
            if ($i > 0) {
                foreach (self::entryPointsOf($state, $graph)[0] as $ep) {
                    if (!isset($reached[$ep->id . "\0" . $ep->target->key])) {
                        $beyond[$ep->id] = true;
                    }
                }
            }
            if ($state['depth'] >= $horizon) {
                continue;
            }
            foreach (self::callersOf($state, $graph, $creates)[0] as $hop) {
                if ($graph->devCode->contains($hop->location->path)) {
                    continue;
                }
                $followedHop = self::follow($state, $queue[$i], $hop, $graph, $lifts);
                if (null === $followedHop) {
                    continue;
                }
                [$next, $nextState] = $followedHop;
                if (isset($states[$next]) || isset($probed[$next]) || isset($seen[$next])) {
                    continue;
                }
                if (--$budget < 0) {
                    return null;
                }
                $probed[$next] = true;
                $seen[$next] = $nextState;
                $queue[] = $next;
            }
        }
        $ids = array_keys($beyond);
        sort($ids, \SORT_STRING);

        return $ids;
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
