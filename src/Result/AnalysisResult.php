<?php

declare(strict_types=1);

namespace QaImpact\Result;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\Revision;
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
 * The analysis of one change, in the shape of the versioned JSON document (draft v1, frozen in
 * Stage 7). Every array is sorted and every object has a fixed key order, so equal inputs give
 * byte-identical JSON; only `run.generated_at` varies (it honours SOURCE_DATE_EPOCH).
 */
final readonly class AnalysisResult
{
    public const string SCHEMA_VERSION = '1.0-draft';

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
    ) {}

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

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'tool' => ['name' => 'qa-impact', 'version' => $this->toolVersion, 'adapters' => (object) $this->adapters],
            'input' => [
                'mode' => $this->changeSet->mode->value,
                'base' => $revision($this->changeSet->base),
                'head' => $revision($this->changeSet->head),
                'target' => $revision($this->changeSet->target),
                'settings' => (object) $this->settings,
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
            'entry_points' => $this->entryPoints(),
            'affected_modules' => $this->modules,
            'unresolved' => $this->notes,
            'possible_callers' => $this->possibleCallers,
            'truncated' => $this->truncations,
            'run' => ['generated_at' => gmdate('Y-m-d\TH:i:s\Z', $this->generatedAt)],
        ];
    }

    /**
     * One entry per entry point id, with the shortest path from each seed that reaches it.
     *
     * @return list<array<string, mixed>>
     */
    private function entryPoints(): array
    {
        $grouped = [];
        foreach ($this->reached as $reached) {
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
