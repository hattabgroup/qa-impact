<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Impact\ReachedSymbol;

/**
 * Matches catalog scenarios against what a change reaches.
 *
 *   entry point selectors (rest, soap, http, graphql, cron, consumer, entry_point)
 *       match reached entry points; the evidence is the entry point's strength and hop count.
 *       Only these make an entry point "covered".
 *   symbol, event, view
 *       match a symbol whose code can run the changed code (any symbol a trace passed through; for
 *       a view, a file the trace passed through, the changed file included);
 *       the best match per selector is kept.
 *   module
 *       matches a module with a changed file or a reached entry point (not one a trace merely
 *       passed through); evidence "module".
 *
 * Retired scenarios never match.
 */
final class Matcher
{
    /** Module reasons that make a module selector match. */
    private const array MODULE_REASONS = ['changed', 'module_level_file', 'entry_point'];

    /**
     * @param list<array<string, mixed>>                $entryPoints reached entry points as in the result (id, strength, hops, paths)
     * @param array<string, ReachedSymbol>              $symbols     symbol key → best way a trace reached it
     * @param list<array{name: string, reasons: list<string>}> $modules affected modules as in the result
     *
     * @return list<ScenarioMatch> sorted by priority, strength, then id
     */
    public function match(Catalog $catalog, array $entryPoints, array $symbols, array $modules): array
    {
        $result = [];
        foreach ($catalog->active() as $scenario) {
            $matches = [];
            foreach ($scenario->selectors as $selector) {
                $matches = [...$matches, ...match (true) {
                    $selector->selectsEntryPoints() => $this->entryPoints($selector, $entryPoints),
                    'module' === $selector->kind => $this->modules($selector, $modules),
                    default => $this->symbols($selector, $symbols),
                }];
            }
            if ([] === $matches) {
                continue;
            }
            // Strongest first; at equal strength an entry point (something QA can call) before a symbol or module.
            $order = static fn(array $m): array => [ScenarioMatch::strengthRank($m['strength']), str_starts_with($m['finding'], 'ep:') ? 0 : 1, $m['hops'] ?? \PHP_INT_MAX, $m['selector'], $m['finding']];
            usort($matches, static fn(array $a, array $b): int => $order($a) <=> $order($b));
            $result[] = new ScenarioMatch($scenario, $matches);
        }
        usort($result, static fn(ScenarioMatch $a, ScenarioMatch $b): int => [$a->scenario->priorityRank(), ScenarioMatch::strengthRank($a->strength()), $a->scenario->id]
            <=> [$b->scenario->priorityRank(), ScenarioMatch::strengthRank($b->strength()), $b->scenario->id]);

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $entryPoints
     *
     * @return list<array{selector: string, finding: string, strength: string, hops: ?int, seed: ?string}>
     */
    private function entryPoints(Selector $selector, array $entryPoints): array
    {
        $matches = [];
        foreach ($entryPoints as $ep) {
            $id = \is_string($ep['id'] ?? null) ? $ep['id'] : '';
            if ($selector->matches($id)) {
                $first = \is_array($ep['paths'] ?? null) && \is_array($ep['paths'][0] ?? null) ? $ep['paths'][0] : [];
                $matches[] = [
                    'selector' => $selector->text(),
                    'finding' => $id,
                    'strength' => \is_string($ep['strength'] ?? null) ? $ep['strength'] : 'inferred',
                    'hops' => \is_int($ep['hops'] ?? null) ? $ep['hops'] : null,
                    'seed' => \is_string($first['seed'] ?? null) ? $first['seed'] : null,
                ];
            }
        }

        return $matches;
    }

    /**
     * @param array<string, ReachedSymbol> $symbols
     *
     * @return list<array{selector: string, finding: string, strength: string, hops: ?int, seed: ?string}>
     */
    private function symbols(Selector $selector, array $symbols): array
    {
        $order = static fn(ReachedSymbol $r): array => [$r->hops, $r->strength->rank(), $r->symbol->display, $r->seed];
        $best = null;
        foreach ($symbols as $reached) {
            if ($selector->matches($reached->symbol->display) && (null === $best || $order($reached) < $order($best))) {
                $best = $reached;
            }
        }

        return null === $best ? [] : [[
            'selector' => $selector->text(),
            'finding' => 'sym:' . $best->symbol->display,
            'strength' => $best->strength->value,
            'hops' => $best->hops,
            'seed' => $best->seed,
        ]];
    }

    /**
     * @param list<array{name: string, reasons: list<string>}> $modules
     *
     * @return list<array{selector: string, finding: string, strength: string, hops: ?int, seed: ?string}>
     */
    private function modules(Selector $selector, array $modules): array
    {
        $matches = [];
        foreach ($modules as $module) {
            if ($selector->matches($module['name']) && [] !== array_intersect($module['reasons'], self::MODULE_REASONS)) {
                $matches[] = ['selector' => $selector->text(), 'finding' => 'module:' . $module['name'], 'strength' => 'module', 'hops' => null, 'seed' => null];
            }
        }

        return $matches;
    }
}
