<?php

declare(strict_types=1);

namespace QaImpact\Result;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\Revision;
use QaImpact\Ci\Deployment;
use QaImpact\Impact\ConfigChange;
use QaImpact\Impact\Hop;
use QaImpact\Impact\Note;
use QaImpact\Impact\PossibleCallers;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Impact\Truncation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolChange;

/**
 * The analysis of one change, in the shape of the versioned JSON document v1
 * (resources/schema/qa-impact-result.v1.json). Every array is sorted and every object has a fixed
 * key order, so equal inputs give byte-identical JSON; only `run.generated_at` varies (it honours
 * SOURCE_DATE_EPOCH).
 *
 * Compatibility: a minor version (1.x) only adds keys; removing or changing one is version 2.
 * 1.1 added `deployment` (null unless the range is a deployment), the modes deploy and rollback, and
 * `input.warnings` (the comparison's warnings: force push, skipped rename detection, shallow clone).
 * Findings carry a stable `id` derived from their content (`ep:…`, `sym:…`, `cfg:…`, `scn:…`,
 * `q:…`, `test:…`, `unr:…`); the Markdown report anchors each one with that id.
 */
final readonly class AnalysisResult
{
    public const string SCHEMA_VERSION = '1.1';

    /**
     * @param array<string, string>                                                                       $adapters    id → version
     * @param array<string, int|string>                                                                   $settings
     * @param list<array{path: string, old_path: ?string, status: string, kind: string, module: ?string}> $files
     * @param list<SymbolChange>                                                                          $symbols
     * @param list<ConfigChange>                                                                          $configChanges
     * @param list<Seed>                                                                                  $seeds
     * @param list<ReachedEntryPoint>                                                                     $reached
     * @param list<array{name: string, type: string, status: string, reasons: list<string>}>              $modules
     * @param list<Note>                                                                                  $notes
     * @param list<PossibleCallers>                                                                       $possibleCallers
     * @param list<Truncation>                                                                            $truncations
     * @param list<PartialReason>                                                                         $partialReasons
     * @param array<string, mixed>                                                                        $coverage
     * @param list<array<string, mixed>>                                                                  $scenarios   matched scenarios
     * @param list<string>                                                                                $uncovered   entry point ids no scenario covers
     * @param list<array{id: string, entry_point: string, seed: ?string, text: string}>                   $questions
     * @param list<array<string, mixed>>                                                                  $tests       linked tests
     * @param list<array{path: string, sha256: string, scenarios: int}>                                    $catalogs
     */
    public function __construct(
        public string $toolVersion,
        public array $adapters,
        public ChangeSet $changeSet,
        public array $settings,
        public array $files,
        public array $symbols,
        public array $configChanges,
        public array $seeds,
        public array $reached,
        public array $modules,
        public array $notes,
        public array $possibleCallers,
        public array $truncations,
        public array $partialReasons,
        public array $coverage,
        public int $generatedAt,
        public array $scenarios = [],
        public array $uncovered = [],
        public array $questions = [],
        public array $tests = [],
        public array $catalogs = [],
        public ?Deployment $deployment = null,
    ) {}

    /** The same result with the deployed range's deliveries (merge requests) attached. */
    public function withDeployment(Deployment $deployment): self
    {
        return new self(
            $this->toolVersion,
            $this->adapters,
            $this->changeSet,
            $this->settings,
            $this->files,
            $this->symbols,
            $this->configChanges,
            $this->seeds,
            $this->reached,
            $this->modules,
            $this->notes,
            $this->possibleCallers,
            $this->truncations,
            $this->partialReasons,
            $this->coverage,
            $this->generatedAt,
            $this->scenarios,
            $this->uncovered,
            $this->questions,
            $this->tests,
            $this->catalogs,
            $deployment,
        );
    }

    public function isPartial(): bool
    {
        return [] !== $this->partialReasons;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $revision = static fn(?Revision $r): ?array => null === $r ? null : ['ref' => $r->ref, 'commit' => $r->commit];

        $entryPoints = self::entryPointRows($this->reached);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'tool' => ['name' => 'qa-impact', 'version' => $this->toolVersion, 'adapters' => (object) $this->adapters],
            'input' => [
                'mode' => $this->changeSet->mode->value,
                'base' => $revision($this->changeSet->base),
                'head' => $revision($this->changeSet->head),
                'target' => $revision($this->changeSet->target),
                'settings' => (object) $this->settings,
                'catalogs' => $this->catalogs,
                'warnings' => $this->changeSet->warnings,
            ],
            'status' => $this->isPartial() ? 'partial' : 'complete',
            'partial_reasons' => $this->partialReasons,
            'coverage' => (object) $this->coverage,
            'changes' => $this->files,
            'changed_symbols' => array_map(static fn(SymbolChange $c): array => [
                'id' => 'sym:' . $c->symbol->display,
                'change' => $c->change->value,
                'kind' => $c->kind->value,
                'symbol' => $c->symbol->display,
                'base' => $c->base,
                'head' => $c->head,
            ], $this->symbols),
            'config_changes' => $this->configChanges,
            'seeds' => $this->seeds,
            'entry_points' => $entryPoints,
            'scenarios' => $this->scenarios,
            'uncovered_entry_points' => $this->uncovered,
            'questions' => $this->questions,
            'tests' => $this->tests,
            'affected_modules' => $this->modules,
            'unresolved' => self::noteRows($this->notes),
            'possible_callers' => $this->possibleCallers,
            'truncated' => $this->truncations,
            'deployment' => $this->deployment?->toArray($this->seeds, $entryPoints, $this->scenarios, $this->uncovered, array_values(array_filter(array_map(
                static fn(PartialReason $r): ?string => PartialReason::UNTRACED_VIEW_FILE === $r->code ? $r->path : null,
                $this->partialReasons,
            )))),
            'run' => ['generated_at' => gmdate('Y-m-d\TH:i:s\Z', $this->generatedAt)],
        ];
    }

    /**
     * Notes in their (path, line) order, each with an id; the same place and reason seen twice gets
     * a counter suffix.
     *
     * @param list<Note> $notes
     *
     * @return list<array<string, mixed>>
     */
    private static function noteRows(array $notes): array
    {
        $rows = [];
        $seen = [];
        foreach ($notes as $note) {
            $id = \sprintf('unr:%s:%s:%d:%s', $note->side, $note->location->path, $note->location->startLine, $note->reason);
            $seen[$id] = ($seen[$id] ?? 0) + 1;

            $rows[] = ['id' => $seen[$id] > 1 ? $id . ':' . $seen[$id] : $id, ...$note->jsonSerialize()];
        }

        return $rows;
    }

    /**
     * One entry per entry point id, with the shortest path from each seed that reaches it.
     *
     * @param list<ReachedEntryPoint> $reachedEntryPoints
     *
     * @return list<array<string, mixed>>
     */
    public static function entryPointRows(array $reachedEntryPoints): array
    {
        $grouped = [];
        foreach ($reachedEntryPoints as $reached) {
            $grouped[$reached->entryPoint->id][] = $reached;
        }
        ksort($grouped, \SORT_STRING);

        $result = [];
        foreach ($grouped as $id => $paths) {
            usort($paths, static fn(ReachedEntryPoint $a, ReachedEntryPoint $b): int => [$a->length(), Strength::Proven === $a->strength() ? 0 : 1, $a->seed->id, $a->pathKey()] <=> [$b->length(), Strength::Proven === $b->strength() ? 0 : 1, $b->seed->id, $b->pathKey()]);
            $ep = $paths[0]->entryPoint;
            $proven = array_filter($paths, static fn(ReachedEntryPoint $p): bool => Strength::Proven === $p->strength());
            $sides = array_values(array_unique(array_map(static fn(ReachedEntryPoint $p): string => $p->seed->side, $paths)));
            sort($sides);
            $result[] = [
                'id' => (string) $id,
                'kind' => $ep->kind,
                'area' => $ep->area,
                'target' => $ep->target->display,
                'module' => $ep->module,
                'declared_at' => $ep->location,
                'strength' => [] === $proven ? 'inferred' : 'proven',
                'hops' => $paths[0]->length(),
                'sides' => $sides,
                'paths' => array_map(static fn(ReachedEntryPoint $p): array => [
                    'seed' => $p->seed->id,
                    'change' => $p->seed->change,
                    'side' => $p->seed->side,
                    'strength' => $p->strength()->value,
                    'hops' => $p->length(),
                    'alternatives_count' => $p->alternatives,
                    'steps' => array_map(static fn(Hop $h): array => $h->jsonSerialize(), $p->hops),
                ], $paths),
            ];
        }

        return $result;
    }
}
