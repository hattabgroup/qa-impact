<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Change\ChangeSet;
use QaImpact\Change\ChangeStatus;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Model\SourceLocation;
use QaImpact\Php\ChangedSymbols;
use QaImpact\Php\ModuleMoves;
use QaImpact\Php\PhpFiles;
use QaImpact\Php\SymbolChangeKind;
use QaImpact\Php\SymbolId;
use QaImpact\Php\SymbolKind;

/**
 * Turns changes into trace seeds.
 *
 * PHP symbols: removed and signature-changed code is traced in the **base** snapshot (who called
 * it before), added, body-changed and class-level changes in the **head** snapshot; a signature
 * change on both sides. Formatting-only and moved symbols are listed but not traced. A changed
 * class or property affects every method of its class. A file's top-level code is traced only when
 * an adapter notes something about the file (a hint, e.g. Laravel's `config_file`).
 *
 * Configuration: the derived edge kinds the adapters compare as configuration (Magento: preferences,
 * plugins, virtual types, observers) are compared per area between the two snapshots; each
 * difference seeds the bound type, intercepted method or event in the areas where it differs.
 * Entry points whose definition changed are reported directly.
 *
 * Files: a changed file that is not PHP seeds `file:<path>` when the snapshot's graph links it to
 * something (an adapter's edge, e.g. a page's layout file or a template a layout file renders, or
 * an entry point that targets the file): in the head snapshot, or the base snapshot for a deleted file.
 */
final class SeedBuilder
{
    /** @var list<ConfigChange> */
    public array $configChanges = [];

    /** @var list<array{EntryPoint, string, string}> entry point, side, change */
    public array $changedEntryPoints = [];

    /** @var list<string> every area of the adapters; "*" alone when they have none */
    private readonly array $areas;

    public function __construct(
        private readonly KindRegistry $kinds,
        private readonly PhpFiles $php = new PhpFiles(),
    ) {
        $this->areas = [] === $kinds->areas() ? ['*'] : $kinds->areas();
    }

    /**
     * @param (\Closure(string, SymbolId): bool)|null $noted whether the side's graph notes something about a node
     *
     * @return list<Seed>
     */
    public function fromSymbols(ChangedSymbols $changed, ?\Closure $noted = null): array
    {
        $seeds = [];
        foreach ($changed->changes as $change) {
            $sides = match ($change->change) {
                SymbolChangeKind::Removed => ['base'],
                SymbolChangeKind::SignatureChanged => ['base', 'head'],
                SymbolChangeKind::Added, SymbolChangeKind::BodyChanged, SymbolChangeKind::ClassLevel => ['head'],
                SymbolChangeKind::FileLevel => null === $noted ? [] : ['head'],
                default => [],
            };
            foreach ($sides as $side) {
                $location = 'base' === $side ? $change->base : $change->head;
                if (null === $location) {
                    continue;
                }
                // Code moved to another namespace has its base name in the base snapshot.
                $symbol = 'base' === $side ? $change->baseSymbol ?? $change->symbol : $change->symbol;
                $node = self::node($symbol, $change->kind);
                // Top-level code is traced only when an adapter notes something about its file (Laravel's configuration).
                if (SymbolChangeKind::FileLevel === $change->change && (null === $noted || !$noted($side, $node))) {
                    continue;
                }
                $id = 'sym:' . $symbol->display . '@' . $side;
                $seeds[$id] = new Seed($id, Seed::SYMBOL, $node, $side, '*', $change->change->value, $location, $node->key === $symbol->key ? null : $symbol);
            }
        }
        ksort($seeds, \SORT_STRING);

        return array_values($seeds);
    }

    /**
     * A file removed from a moved directory whose counterpart is added (ModuleMoves) is not a seed:
     * its counterpart is, in the head snapshot.
     *
     * @param \Closure(string, SymbolId): bool $linked whether the side's graph links the node to anything
     *
     * @return list<Seed>
     */
    public function fromFiles(ChangeSet $changes, \Closure $linked, ModuleMoves $moves = new ModuleMoves()): array
    {
        $headPaths = [];
        foreach ($changes->files as $file) {
            if (null !== $file->newPath) {
                $headPaths[$file->newPath] = true;
            }
        }
        $seeds = [];
        foreach ($changes->files as $file) {
            if ($file->binary || $this->php->isPhp($file->path())) {
                continue;
            }
            $counterpart = null === $file->newPath && null !== $file->oldPath ? $moves->counterpart($file->oldPath) : null;
            if (null !== $counterpart && isset($headPaths[$counterpart])) {
                continue;
            }
            [$side, $path, $ranges, $revision] = null === $file->newPath
                ? ['base', $file->oldPath, $file->oldRanges(), $changes->base]
                : ['head', $file->newPath, $file->newRanges(), $changes->head];
            \assert(null !== $path);
            $node = SymbolId::file($path);
            if (!$linked($side, $node)) {
                continue;
            }
            $change = match ($file->status) {
                ChangeStatus::Added, ChangeStatus::Copied => 'file_added',
                ChangeStatus::Deleted => 'file_removed',
                ChangeStatus::Renamed => [] === $ranges ? 'file_renamed' : 'file_renamed_changed',
                default => 'file_changed',
            };
            $location = [] === $ranges ? new SourceLocation($revision->commit, $path, 1) : new SourceLocation($revision->commit, $path, $ranges[0]->start, $ranges[\count($ranges) - 1]->end);
            $id = 'file:' . $path . '@' . $side;
            $seeds[$id] = new Seed($id, Seed::FILE, $node, $side, '*', $change, $location);
        }
        ksort($seeds, \SORT_STRING);

        return array_values($seeds);
    }

    /**
     * Relationships of code moved to another namespace (ModuleMoves) are compared under its head
     * names: a moved observer still subscribed to the same event is no change.
     *
     * An interception of a class added (or removed) in the range, declared in a file the range does
     * not change, is no change either: the class inherits a plugin declared on a type it extends or
     * implements (Magento's plugins on ActionInterface reach every new controller). The new class's
     * own code is seeded already. Leaving it out needs the changed paths; without them (null) every
     * interception counts.
     *
     * @param array<string, true>|null $changedPaths path → true, both sides of the range
     *
     * @return list<Seed>
     */
    public function fromConfiguration(IndexReader $reader, Snapshot $base, Snapshot $head, ModuleMoves $moves = new ModuleMoves(), ?array $changedPaths = null): array
    {
        $kinds = $this->kinds->configurationEdgeKinds();
        // The reader reads an empty list as "any kind".
        $before = [] === $kinds ? [] : $this->perArea($reader->derivedEdges($base, $kinds), $moves);
        $after = [] === $kinds ? [] : $this->perArea($reader->derivedEdges($head, $kinds));

        /** @var array<string, array{change: string, edge: IndexedEdge, before: ?IndexedEdge, side: string, areas: list<string>}> $groups */
        $groups = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $identity) {
            foreach ($this->areas as $area) {
                $old = $before[$identity][$area] ?? null;
                $new = $after[$identity][$area] ?? null;
                if (null === $old && null !== $new) {
                    [$change, $edge, $side] = ['added', $new, 'head'];
                } elseif (null !== $old && null === $new) {
                    [$change, $edge, $side] = ['removed', $old, 'base'];
                } elseif (null !== $old && self::meaning($moves->translateCode((string) $old->via)) !== self::meaning($new->via)) {
                    [$change, $edge, $side] = ['changed', $new, 'head'];
                } else {
                    continue;
                }
                $group = $identity . "\0" . $change . "\0" . self::meaning($edge->via);
                $groups[$group] ??= ['change' => $change, 'edge' => $edge, 'before' => 'changed' === $change ? $old : null, 'side' => $side, 'areas' => []];
                $groups[$group]['areas'][] = $area;
            }
        }
        ksort($groups, \SORT_STRING);

        $seeds = [];
        $interceptions = $this->kinds->edgeKindsWith(EdgeRole::Interception);
        if (null !== $changedPaths) {
            $groups = array_filter($groups, fn(array $group): bool => !self::inherited($group, $interceptions, $changedPaths, $reader, ['added' => $base, 'removed' => $head]));
        }
        $subscriptions = $this->kinds->edgeKindsWith(EdgeRole::Subscription);
        $methodLevelPlugins = [];
        foreach ($groups as $group) {
            if (\in_array($group['edge']->kind, $interceptions, true) && str_contains($group['edge']->source->key, '::')) {
                $methodLevelPlugins[$group['change'] . "\0" . substr($group['edge']->source->key, 0, (int) strpos($group['edge']->source->key, '::'))] = true;
            }
        }
        foreach ($groups as $group) {
            $edge = $group['edge'];
            $areas = \count($group['areas']) === \count($this->areas) ? ['*'] : $group['areas'];
            $this->configChanges[] = new ConfigChange($group['change'], $edge->kind, $edge->source->display, $edge->target->display, $areas, $edge->via, $group['before']?->via, $group['side'], $edge->location);

            $node = match (true) {
                // A subscriber's event; an interceptor's method, or its class when its methods are unknown; a binding's or alias's type.
                \in_array($edge->kind, $subscriptions, true) => $edge->source,
                \in_array($edge->kind, $interceptions, true) => str_contains($edge->source->key, '::') || !isset($methodLevelPlugins[$group['change'] . "\0" . $edge->source->key]) ? $edge->source : null,
                default => SymbolId::classLike($edge->source->display),
            };
            if (null === $node) {
                continue; // the method-level edges of the same plugin seed the intercepted methods
            }
            foreach ($areas as $area) {
                $id = \sprintf('cfg:%s:%s→%s@%s:%s', $edge->kind, $edge->source->display, $edge->target->display, $area, $group['change']);
                $seeds[$id] = new Seed($id, Seed::CONFIGURATION, $node, $group['side'], $area, $edge->kind . '_' . $group['change'], $edge->location);
            }
        }

        $this->entryPoints($reader, $base, $head, $moves);
        ksort($seeds, \SORT_STRING);

        return array_values($seeds);
    }

    /**
     * An interception that only appears because its class appears (or only disappears because it
     * goes): the plugin is declared elsewhere, in a file this range does not touch.
     *
     * @param array{change: string, edge: IndexedEdge} $group
     * @param list<string>                             $interceptions
     * @param array<string, true>                      $changedPaths
     * @param array{added: Snapshot, removed: Snapshot} $otherSide where the class must be missing
     */
    private static function inherited(array $group, array $interceptions, array $changedPaths, IndexReader $reader, array $otherSide): bool
    {
        $edge = $group['edge'];
        if (!\in_array($edge->kind, $interceptions, true) || !isset($otherSide[$group['change']]) || isset($changedPaths[$edge->location->path])) {
            return false;
        }
        $separator = strpos($edge->source->display, '::');
        $class = false === $separator ? $edge->source->display : substr($edge->source->display, 0, $separator);

        return !$reader->declares($otherSide[$group['change']], SymbolId::classLike($class)->key);
    }

    /**
     * Entry points added, removed, or whose target, area, strength or module changed; for kinds
     * that compare their definition (EntryPointKind::$compareDefinition), also when its `via`
     * changed, e.g. a route's middleware.
     *
     * Pages that target a layout handle are left out: they exist while the handle has a layout
     * file, so they come and go with layout files, which are seeds of their own (fromFiles). The
     * configuration comparison may also use snapshots without vendor/, where a project file can
     * look like the first file of a handle Magento itself declares.
     *
     * An entry point of code moved to another namespace (ModuleMoves) is matched under its head
     * target: a route served by the moved controller is `changed` (its module), not removed and added.
     */
    private function entryPoints(IndexReader $reader, Snapshot $base, Snapshot $head, ModuleMoves $moves): void
    {
        $index = static function (array $entryPoints, ?ModuleMoves $moves = null): array {
            $byKey = [];
            foreach ($entryPoints as $ep) {
                \assert($ep instanceof EntryPoint);
                if ('layout' === ImpactGraph::nodeType($ep->target->key)) {
                    continue;
                }
                $byKey[$ep->id . "\0" . ($moves?->translateName($ep->target->key) ?? $ep->target->key)] = $ep;
            }

            return $byKey;
        };
        $before = $index($reader->entryPoints($base), $moves);
        $after = $index($reader->entryPoints($head));
        foreach ($after as $key => $ep) {
            $old = $before[$key] ?? null;
            if (null === $old) {
                $this->changedEntryPoints[] = [$ep, 'head', 'added'];
            } elseif ([$old->area, $old->strength, $old->module] !== [$ep->area, $ep->strength, $ep->module] || (true === $this->kinds->entryPointKind($ep->kind)?->compareDefinition && $old->via !== $ep->via)) {
                $this->changedEntryPoints[] = [$ep, 'head', 'changed'];
            }
        }
        foreach ($before as $key => $ep) {
            if (!isset($after[$key])) {
                $this->changedEntryPoints[] = [$ep, 'base', 'removed'];
            }
        }
    }

    /**
     * What a relationship's explanation says about its configuration (plugin name, sort order,
     * virtual type), without the note on whether an area inherits it: the same global declaration
     * is stored once for every area or once per area depending on overrides elsewhere.
     */
    private static function meaning(?string $via): string
    {
        return trim((string) preg_replace('/;?\s*inherited from global configuration$/', '', (string) $via));
    }

    /**
     * @param list<IndexedEdge> $edges
     * @param ModuleMoves|null  $moves base edges: identified by their head names
     *
     * @return array<string, array<string, IndexedEdge>> identity → area → edge
     */
    private function perArea(array $edges, ?ModuleMoves $moves = null): array
    {
        $result = [];
        foreach ($edges as $edge) {
            $identity = $edge->kind . "\0" . ($moves?->translateName($edge->source->key) ?? $edge->source->key) . "\0" . ($moves?->translateName($edge->target->key) ?? $edge->target->key);
            foreach ('*' === $edge->area ? $this->areas : [$edge->area] as $area) {
                $result[$identity][$area] = $edge;
            }
        }

        return $result;
    }

    private static function node(SymbolId $symbol, SymbolKind $kind): SymbolId
    {
        if (SymbolKind::Property === $kind) {
            // A property's default or type affects any method of its class.
            return SymbolId::classLike(substr($symbol->display, 0, (int) strrpos($symbol->display, '::')));
        }

        return $symbol;
    }
}
