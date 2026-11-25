<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Php\SymbolId;

/**
 * Breadth-first search backwards from a seed to the entry points that can run it.
 *
 * A state is (symbol, area). The trace starts in the seed's area ("*" = any); following an
 * area-specific hop narrows "*" to that area, and a hop of another area is never followed. An
 * entry point counts only when its area is compatible with the state that reaches it. This is how
 * a frontend-only preference stays out of REST results, and the other way round.
 *
 * Depth counts calls, not moves within the type hierarchy (member, inherited, implements, extends).
 * Breadth-first order gives shortest paths; ties keep the lexically smallest hop sequence because
 * hops are expanded in sorted order. Cycles end at already-visited states.
 */
final class ImpactTracer
{
    public function __construct(
        private readonly int $maxDepth = 8,
        private readonly int $maxFanout = 200,
    ) {}

    public function trace(Seed $seed, ImpactGraph $graph): TraceOutcome
    {
        $start = self::state($seed->node->key, $seed->area);
        /** @var array<string, array{node: SymbolId, area: string, depth: int, parent: ?string, hop: ?Hop}> $states */
        $states = [$start => ['node' => $seed->node, 'area' => $seed->area, 'depth' => 0, 'parent' => null, 'hop' => null]];
        $alternatives = [];
        $queue = [$start];
        /** @var array<string, array{EntryPoint, string}> $reached ep id → [entry point, state] */
        $reached = [];
        $notes = [];
        $truncations = [];
        $followed = [];
        /** @var array<string, array{member: string, calls: array{total: int, sites: list<\QaImpact\Index\IndexedUnresolved>}, methods: array<string, true>}> $possible */
        $possible = [];

        for ($i = 0; $i < \count($queue); ++$i) {
            $key = $queue[$i];
            $state = $states[$key];

            foreach ($graph->entryPointsAt($state['node']->key) as $ep) {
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

            $hops = array_values(array_filter($graph->predecessors($state['node']), static fn(Hop $h): bool => self::compatible($state['area'], $h->area)));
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

            foreach ($hops as $hop) {
                $area = '*' === $state['area'] ? $hop->area : $state['area'];
                $next = self::state($hop->from->key, $area);
                if (isset($states[$next])) {
                    if ($states[$next]['parent'] !== $key || $states[$next]['hop'] !== $hop) {
                        $alternatives[$next] = ($alternatives[$next] ?? 0) + 1;
                    }
                    continue;
                }
                // Moving within the type hierarchy is not a call: it does not use up the depth budget.
                $depth = $state['depth'] + (\in_array($hop->kind, ImpactGraph::HIERARCHY_HOPS, true) ? 0 : 1);
                $states[$next] = ['node' => $hop->from, 'area' => $area, 'depth' => $depth, 'parent' => $key, 'hop' => $hop];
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

        return new TraceOutcome(array_values($entryPoints), $followed, array_values($notes), $truncations, \count($states), $possibleCallers);
    }

    /** "*" is compatible with every area; two specific areas only with themselves. */
    public static function compatible(string $a, string $b): bool
    {
        return '*' === $a || '*' === $b || $a === $b;
    }

    private static function state(string $key, string $area): string
    {
        return $key . '@' . $area;
    }
}
