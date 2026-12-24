<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Coverage\CoverageMap;
use QaImpact\Impact\ReachedSymbol;
use QaImpact\Impact\Seed;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;

/**
 * Turns the technical impact into the QA view: scenarios to run, entry points no scenario covers
 * (each with a question), and linked tests. Works without a catalog: then every reached entry
 * point is uncovered.
 */
final class ScenarioMapper
{
    /**
     * @param array<string, Snapshot> $snapshots side → snapshot
     */
    public function __construct(
        private readonly IndexReader $reader,
        private readonly array $snapshots,
        private readonly ?CoverageMap $coverage = null,
    ) {}

    /**
     * @param list<array<string, mixed>>                      $entryPoints as in the result
     * @param array<string, ReachedSymbol>                     $symbols
     * @param list<array{name: string, reasons: list<string>}> $modules
     * @param list<Seed>                                       $seeds
     *
     * @return array{scenarios: list<array<string, mixed>>, uncovered: list<string>, questions: list<array{id: string, entry_point: string, seed: ?string, text: string}>, tests: list<array<string, mixed>>}
     */
    public function map(Catalog $catalog, array $entryPoints, array $symbols, array $modules, array $seeds): array
    {
        $matches = (new Matcher())->match($catalog, $entryPoints, $symbols, $modules);
        [$tests, $testsByScenario] = (new TestLinker($this->reader, $this->snapshots, $this->coverage))->link($seeds, $matches);

        $covered = [];
        foreach ($matches as $match) {
            foreach ($match->coveredEntryPoints() as $id) {
                $covered[$id] = true;
            }
        }
        $uncovered = array_values(array_filter($entryPoints, static fn(array $ep): bool => !isset($covered[$ep['id']])));
        // Strongest evidence first, then by id.
        usort($uncovered, static fn(array $a, array $b): int => [ScenarioMatch::strengthRank((string) $a['strength']), $a['id']] <=> [ScenarioMatch::strengthRank((string) $b['strength']), $b['id']]);

        $seedsById = [];
        foreach ($seeds as $seed) {
            $seedsById[$seed->id] = $seed;
        }

        return [
            'scenarios' => array_map(static fn(ScenarioMatch $m): array => $m->toArray($testsByScenario[$m->scenario->id] ?? []), $matches),
            'uncovered' => array_map(static fn(array $ep): string => (string) $ep['id'], $uncovered),
            'questions' => (new QuestionBuilder())->build($uncovered, $seedsById),
            'tests' => $tests,
        ];
    }
}
