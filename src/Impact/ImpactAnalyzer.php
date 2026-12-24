<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Change\ChangeSet;
use QaImpact\Change\FileChange;
use QaImpact\Cli\Application;
use QaImpact\Coverage\CoverageMap;
use QaImpact\Coverage\PhpunitXmlCoverage;
use QaImpact\Git\BlobReader;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\ComponentMap;
use QaImpact\Index\IndexReader;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\Snapshot;
use QaImpact\Index\SourceListing;
use QaImpact\Model\SourceLocation;
use QaImpact\Php\ChangedSymbolMapper;
use QaImpact\Php\SymbolId;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\PartialReason;
use QaImpact\Scenario\Catalog;
use QaImpact\Scenario\ScenarioMapper;
use QaImpact\Vendor\PackageSource;
use QaImpact\Vendor\VendorChanges;

/**
 * Change → impact:
 *
 *  1. map changed lines to PHP symbols (Stage 3);
 *  2. build or reuse the base and head snapshots (Stage 4/5);
 *  3. seed from changed symbols, from configuration that differs between the snapshots, and from
 *     changed files the graph links to entry points (layout files, templates);
 *  4. trace each seed backwards in its side's snapshot to entry points;
 *  5. classify every changed file, collect affected modules, unresolved notes and partial reasons;
 *  6. map the reached entry points and symbols onto the scenario catalog (when there is one):
 *     scenarios to run, entry points no scenario covers with a question each, linked tests.
 */
final class ImpactAnalyzer
{
    /** Beyond this many stopped traces, "truncated" lists each place once (collapseTruncations()). */
    public const int MAX_TRUNCATIONS = 2000;

    /** The "truncated" partial reason names this many of the entry points beyond max_depth. */
    private const int MISSED_SHOWN = 10;

    public function __construct(
        private readonly IndexService $index,
        private readonly int $maxDepth = 8,
        private readonly int $maxFanout = 200,
    ) {}

    /** @var list<AdapterFiles>|null */
    private ?array $adapterFiles = null;

    public function analyze(ChangeSet $changes, float $lockTimeout = IndexService::DEFAULT_LOCK_TIMEOUT, ?int $generatedAt = null, ?Catalog $catalog = null, ?PhpunitXmlCoverage $testCoverage = null): AnalysisResult
    {
        $catalog ??= Catalog::empty();
        $coverageMap = CoverageMap::empty();
        [$changes, $uncompared] = $this->withPackageChanges($changes);
        $blobs = new BlobReader($this->index->repositoryRoot(), $changes->outsideGit);
        try {
            $symbols = (new ChangedSymbolMapper($blobs, $this->index->settings()->php, $this->index->settings()->phpAnalyzer()))->map($changes);
            $devCode = [];
            foreach (['base' => $changes->base->commit, 'head' => $changes->head->commit] as $side => $commit) {
                $devCode[$side] = DevCode::fromComposer($blobs->read($commit . ':composer.json'), $blobs->read($commit . ':composer.lock'));
            }
            if (null !== $testCoverage) {
                $coverageMap = CoverageMap::resolve($testCoverage, self::headPhpFiles($changes, $blobs));
            }
        } finally {
            $blobs->close();
        }

        $head = $this->index->build($changes->head, $lockTimeout)->snapshot;
        $base = $changes->base->commit === $changes->head->commit ? $head : $this->index->build($changes->base, $lockTimeout)->snapshot;
        $reader = $this->index->reader();
        $snapshots = ['base' => $base, 'head' => $head];
        $dispatched = array_merge([], ...array_map(static fn(FrameworkAdapter $a): array => $a->frameworkDispatchedMethods(), $this->index->settings()->adapters));
        $kinds = KindRegistry::of($this->index->settings()->adapters);
        $components = ['base' => new ComponentMap($reader->components($base)), 'head' => new ComponentMap($reader->components($head))];
        $graphs = ['base' => new ImpactGraph($reader, $base, 'base', $kinds, $dispatched, $components['base'], $devCode['base']), 'head' => new ImpactGraph($reader, $head, 'head', $kinds, $dispatched, $components['head'], $devCode['head'])];

        $builder = new SeedBuilder($kinds, $this->index->settings()->php);
        [$compareBase, $compareHead, $configurationCompared] = $this->comparableSnapshots($base, $head, $changes, $lockTimeout);
        $seeds = [
            ...$builder->fromSymbols($symbols, static fn(string $side, SymbolId $node): bool => [] !== $graphs[$side]->notesFor($node)),
            ...$builder->fromConfiguration($reader, $compareBase, $compareHead, $symbols->moves, self::changedPaths($changes)),
            ...$builder->fromFiles($changes, static fn(string $side, SymbolId $node): bool => $graphs[$side]->isLinked($node), $symbols->moves),
        ];

        $tracer = new ImpactTracer($this->maxDepth, $this->maxFanout);
        $reached = [];
        $notes = [];
        $truncations = [];
        $followed = [];
        $visited = 0;
        /** @var array<string, PossibleCallers> $possible side + member → merged entry */
        $possible = [];
        /** @var array<string, ReachedSymbol> $symbolsReached */
        $symbolsReached = [];
        foreach ($seeds as $seed) {
            $outcome = $tracer->trace($seed, $graphs[$seed->side]);
            $reached = [...$reached, ...$outcome->entryPoints];
            foreach ($outcome->notes as $note) {
                $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
            }
            $truncations = [...$truncations, ...$outcome->truncations];
            foreach ($outcome->hops as $hop) {
                $followed[$seed->side][] = $hop;
            }
            $visited += $outcome->visited;
            foreach ($outcome->symbols as $key => $reachedSymbol) {
                if (!isset($symbolsReached[$key]) || $reachedSymbol->isBetterThan($symbolsReached[$key])) {
                    $symbolsReached[$key] = $reachedSymbol;
                }
            }
            foreach ($outcome->possibleCallers as $p) {
                $key = $p->side . "\0" . strtolower($p->member);
                $methods = array_values(array_unique([...($possible[$key]->methods ?? []), ...$p->methods]));
                sort($methods, \SORT_STRING);
                $possible[$key] = new PossibleCallers($p->member, $methods, $p->total, $p->sample, $p->side);
            }
        }
        // Most specific first: a method name few unresolved calls share is the one worth checking.
        uasort($possible, static fn(PossibleCallers $a, PossibleCallers $b): int => [$a->total, strtolower($a->member), $a->side] <=> [$b->total, strtolower($b->member), $b->side]);
        $changedIds = [];
        foreach ($builder->changedEntryPoints as [$ep, $side, $change]) {
            // An id can have several targets (a page creates several classes): one seed per id and side.
            if (isset($changedIds[$ep->id . '@' . $side])) {
                continue;
            }
            $changedIds[$ep->id . '@' . $side] = true;
            $seed = new Seed('ep:' . $ep->id . '@' . $side, Seed::ENTRY_POINT, $ep->target, $side, $ep->area, 'entry_point_' . $change, $ep->location);
            $seeds[] = $seed;
            $reached[] = new ReachedEntryPoint($ep, $seed, [ImpactGraph::entryHop($ep)], 0);
        }

        [$files, $fileReasons, $fileNotes, $counts] = $this->classifyFiles($changes, $reader, $snapshots, $components);
        foreach ($fileNotes as $note) {
            $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
        }
        ksort($notes, \SORT_STRING);

        $partial = [...$fileReasons, ...$this->untracedViewFiles($changes, $reader, $snapshots, $components, $reached), ...$this->snapshotReasons($changes, $reader, $snapshots, $uncompared)];
        foreach ($symbols->parseErrors as $error) {
            $partial[] = new PartialReason(PartialReason::PARSE_ERROR, $error['message'], $error['location']->path, $error['location']->rev, $error['location']->startLine);
        }
        // A cut that only hides entry points another trace reached loses nothing.
        $reachedIds = array_fill_keys(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $reached), true);
        $truncations = array_values(array_filter($truncations, static fn(Truncation $t): bool => $t->hides($reachedIds)));
        usort($truncations, static fn(Truncation $a, Truncation $b): int => [$a->seed, $a->symbol, $a->reason] <=> [$b->seed, $b->symbol, $b->reason]);
        if ([] !== $truncations) {
            $stopped = \count($truncations);
            $missed = self::missedEntryPoints($truncations, $reachedIds);
            $truncations = self::collapseTruncations($truncations);
            $partial[] = new PartialReason(PartialReason::TRUNCATED, \sprintf(
                '%d trace(s) stopped at analysis.max_depth=%d, analysis.max_fanout=%d or %d states per trace; see "truncated"%s.%s',
                $stopped,
                $this->maxDepth,
                $this->maxFanout,
                ImpactTracer::MAX_STATES,
                \count($truncations) === $stopped ? '' : \sprintf(', which lists each of the %d places once', \count($truncations)),
                [] === $missed ? '' : \sprintf(
                    ' Beyond analysis.max_depth they reach %d entry point(s) this report does not list: %s%s. Raise analysis.max_depth to trace them.',
                    \count($missed),
                    implode(', ', \array_slice($missed, 0, self::MISSED_SHOWN)),
                    \count($missed) > self::MISSED_SHOWN ? \sprintf(' and %d more', \count($missed) - self::MISSED_SHOWN) : '',
                ),
            ));
        }
        if (AnalysisResult::pathsCapped(\count($reached))) {
            $partial[] = new PartialReason(PartialReason::TRUNCATED, \sprintf(
                '%d paths from %d seeds reach %d entry points, too many to list: each entry point lists its %d shortest in "entry_points". The entry points and merge requests still count every path.',
                \count($reached),
                \count(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->seed->id, $reached))),
                \count(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $reached))),
                AnalysisResult::PATHS_PER_ENTRY_POINT,
            ));
        }
        usort($partial, static fn(PartialReason $a, PartialReason $b): int => strcmp($a->sortKey(), $b->sortKey()));
        usort($seeds, static fn(Seed $a, Seed $b): int => strcmp($a->id, $b->id));

        $affected = $this->affectedModules($files, $followed, $reached, $seeds, $components);
        $qa = (new ScenarioMapper($reader, $snapshots, $coverageMap))->map($catalog, AnalysisResult::entryPointRows($reached), $symbolsReached, $affected, $seeds);

        return new AnalysisResult(
            Application::VERSION,
            $this->adapterVersions(),
            $changes,
            ['max_depth' => $this->maxDepth, 'max_fanout' => $this->maxFanout, 'index_settings' => $this->index->settings()->inputHash()],
            $files,
            $symbols->changes,
            $builder->configChanges,
            $seeds,
            $reached,
            $affected,
            array_values($notes),
            array_values($possible),
            $truncations,
            $partial,
            [
                'changed_files' => \count($changes->files),
                'files_by_kind' => (object) $counts,
                'seeds' => \count($seeds),
                'visited_states' => $visited,
                'unresolved_on_paths' => \count($notes),
                'possible_caller_sites' => array_sum(array_map(static fn(PossibleCallers $p): int => $p->total, $possible)),
                'vendor' => ['base' => $base->vendorState, 'head' => $head->vendorState],
                ...self::substitutedCoverage($base, $head),
                'configuration_compared' => $configurationCompared,
                'catalog_scenarios' => \count($catalog->active()),
                'scenarios_matched' => \count($qa['scenarios']),
                'uncovered_entry_points' => \count($qa['uncovered']),
                'linked_tests' => \count($qa['tests']),
                ...($coverageMap->isEmpty() ? [] : ['test_coverage' => $coverageMap->counters()]),
            ],
            $generatedAt ?? self::generatedAt(),
            $qa['scenarios'],
            $qa['uncovered'],
            $qa['questions'],
            $qa['tests'],
            $catalog->files,
            warnings: [...$this->index->settings()->selection?->reportWarnings() ?? [], ...$coverageMap->warnings()],
        );
    }

    /**
     * The head contents and changed head line ranges of every changed PHP file that exists at the
     * head revision, for matching them with test coverage by SHA-1 and narrowing to changed lines.
     *
     * @return array<string, array{contents: string|null, changed: list<array{int, int}>}>
     */
    private static function headPhpFiles(ChangeSet $changes, BlobReader $blobs): array
    {
        $files = [];
        foreach ($changes->files as $file) {
            if (null === $file->newPath || null === $file->newBlob || !str_ends_with(strtolower($file->newPath), '.php')) {
                continue;
            }
            $changed = [];
            foreach ($file->hunks as $hunk) {
                $range = $hunk->newRange();
                if (null !== $range) {
                    $changed[] = [$range->start, $range->end];
                }
            }
            $files[$file->newPath] = ['contents' => $blobs->read($file->newBlob), 'changed' => $changed];
        }

        return $files;
    }

    /**
     * Every path the range touches, on either side.
     *
     * @return array<string, true>
     */
    private static function changedPaths(ChangeSet $changes): array
    {
        $paths = [];
        foreach ($changes->files as $file) {
            foreach ([$file->oldPath, $file->newPath] as $path) {
                if (null !== $path) {
                    $paths[$path] = true;
                }
            }
        }

        return $paths;
    }

    /**
     * The entry points the probes found beyond max_depth that no trace reached, sorted.
     *
     * @param list<Truncation>    $truncations
     * @param array<string, true> $reachedIds
     *
     * @return list<string>
     */
    private static function missedEntryPoints(array $truncations, array $reachedIds): array
    {
        $missed = [];
        foreach ($truncations as $truncation) {
            foreach ($truncation->beyond ?? [] as $id) {
                if (!isset($reachedIds[$id])) {
                    $missed[$id] = true;
                }
            }
        }
        $ids = array_keys($missed);
        sort($ids, \SORT_STRING);

        return $ids;
    }

    /**
     * Past MAX_TRUNCATIONS rows, one row per place a trace stopped (symbol, limit, side), with the
     * first seed in sort order: many seeds stop at the same busy methods, and listing each pair
     * can take more memory than the rest of the result.
     *
     * @param list<Truncation> $truncations sorted
     *
     * @return list<Truncation>
     */
    public static function collapseTruncations(array $truncations, int $max = self::MAX_TRUNCATIONS): array
    {
        if (\count($truncations) <= $max) {
            return $truncations;
        }
        $places = [];
        foreach ($truncations as $truncation) {
            $places[$truncation->symbol . "\0" . $truncation->reason . "\0" . $truncation->side] ??= $truncation;
        }

        return array_values($places);
    }

    /**
     * With vendor.diff_packages: archives the installed version of those packages (for the next
     * upgrade), then adds the files that differ inside the ones composer.lock moved in this range.
     *
     * @return array{ChangeSet, list<array{name: string, side: string, version: string}>} the changes, and the packages left out (VendorChanges::uncompared())
     */
    private function withPackageChanges(ChangeSet $changes): array
    {
        $settings = $this->index->settings();
        if ([] === $settings->diffPackages) {
            return [$changes, []];
        }
        try {
            PackageSource::forRepository($this->index->repositoryRoot(), $settings)->archiveInstalled();
        } catch (\Throwable) {
            // Only the next upgrade needs the archive: this analysis goes on without it.
        }
        $vendorChanges = new VendorChanges($this->index->repositoryRoot(), $settings);
        $changes = $vendorChanges->extend($changes);

        return [$changes, $vendorChanges->uncompared()];
    }

    /**
     * coverage.vendor_substituted, only when vendor.use_installed indexed a package at the installed
     * version in place of the locked one: [{name, version, installed, side}].
     *
     * @return array<string, list<array{name: string, version: string, installed: string, side: string}>>
     */
    private static function substitutedCoverage(Snapshot $base, Snapshot $head): array
    {
        $rows = [];
        foreach (['base' => $base, 'head' => $head] as $side => $snapshot) {
            if ('head' === $side && $base === $head) {
                break;
            }
            foreach ($snapshot->vendorSubstituted as $package) {
                $rows[] = [...$package, 'side' => $side];
            }
        }

        return [] === $rows ? [] : ['vendor_substituted' => $rows];
    }

    /**
     * @param array{base: Snapshot, head: Snapshot}   $snapshots
     * @param array{base: ComponentMap, head: ComponentMap} $components
     *
     * @return array{list<array{path: string, old_path: ?string, status: string, kind: string, module: ?string}>, list<PartialReason>, list<Note>, array<string, int>}
     */
    private function classifyFiles(ChangeSet $changes, IndexReader $reader, array $snapshots, array $components): array
    {
        $files = [];
        $reasons = [];
        $notes = [];
        $counts = [];
        $settings = $this->index->settings();
        foreach ($changes->files as $file) {
            $path = $file->path();
            $side = null === $file->newPath ? 'base' : 'head';
            $owner = $components[$side]->ownerOf($path);
            $kind = match (true) {
                $file->binary => 'binary',
                'composer.lock' === $path => 'dependencies',
                $this->isView($path) => 'view',
                $settings->php->isPhp($path) => 'php',
                // Read by an extractor, but the adapter keeps it component-level code (a template, a script).
                null !== $owner && $this->isComponentLevel($path, $owner) => 'module_level',
                null !== $settings->extractorIdFor($path) => 'configuration',
                null !== $owner => 'module_level',
                default => 'project',
            };
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            $files[] = ['path' => $path, 'old_path' => $file->oldPath !== $file->newPath ? $file->oldPath : null, 'status' => $file->status->value, 'kind' => $kind, 'module' => $owner?->name];

            if (null === $owner && $this->isCodePath($path)) {
                $reasons[] = new PartialReason(PartialReason::UNOWNED_PATH, 'Changed file is under a code directory but no registered component owns it.', $path, $snapshots[$side]->commit);
            }
            $untraced = $file->binary ? null : $this->untracedFile($path);
            if (null !== $untraced) {
                $reasons[] = new PartialReason(PartialReason::UNTRACED_FILE, $untraced, $path, $snapshots[$side]->commit);
            }
            if ('configuration' === $kind) {
                [$fileReasons, $fileNotes] = $this->configurationFile($file, $reader, $snapshots);
                $reasons = [...$reasons, ...$fileReasons];
                $notes = [...$notes, ...$fileNotes];
            }
        }
        ksort($counts, \SORT_STRING);

        return [$files, $reasons, $notes, $counts];
    }

    /**
     * Changed view files that reach no entry point, with the adapter's explanation.
     * Such a file is shown somewhere; when the trace cannot say where, the report must not read as
     * "nothing to test".
     *
     * @param array{base: Snapshot, head: Snapshot}         $snapshots
     * @param array{base: ComponentMap, head: ComponentMap} $components
     * @param list<ReachedEntryPoint>                       $reached
     *
     * @return list<PartialReason>
     */
    private function untracedViewFiles(ChangeSet $changes, IndexReader $reader, array $snapshots, array $components, array $reached): array
    {
        $traced = [];
        foreach ($reached as $r) {
            $traced[$r->seed->location->path] = true;
        }
        $reasons = [];
        foreach ($changes->files as $file) {
            $side = null === $file->newPath ? 'base' : 'head';
            $path = $file->path();
            if ($file->binary || isset($traced[$path]) || (null !== $file->oldPath && isset($traced[$file->oldPath]))) {
                continue;
            }
            $owner = $components[$side]->ownerOf($path);
            if (null !== $owner && ('' === $owner->root || !str_starts_with($path, $owner->root . '/'))) {
                continue;
            }
            foreach ($this->adapterFiles() as $files) {
                $why = $files->untracedViewFile($reader, $snapshots[$side], $path, $owner);
                if (null !== $why) {
                    $reasons[] = new PartialReason(PartialReason::UNTRACED_VIEW_FILE, $why, $path, $snapshots[$side]->commit);
                    break;
                }
            }
        }

        return $reasons;
    }

    /**
     * Parse errors of a changed configuration file, and declaration changes the tracer does not follow
     * (object arguments).
     *
     * @param array{base: Snapshot, head: Snapshot} $snapshots
     *
     * @return array{list<PartialReason>, list<Note>}
     */
    private function configurationFile(FileChange $file, IndexReader $reader, array $snapshots): array
    {
        $reasons = [];
        $sides = array_filter(['base' => $file->oldPath, 'head' => $file->newPath], static fn(?string $p): bool => null !== $p);
        foreach ($sides as $side => $path) {
            foreach ($reader->parseErrorsAt($snapshots[$side], $path) as $error) {
                $reasons[] = new PartialReason(PartialReason::PARSE_ERROR, $error['message'], $path, $snapshots[$side]->commit, $error['line']);
            }
        }

        $arguments = [];
        foreach ($sides as $side => $path) {
            foreach ($reader->configFactsAt($snapshots[$side], $path) as $fact) {
                if ('argument' === $fact->type) {
                    $arguments[$side][$fact->subject . "\0" . $fact->name . "\0" . $fact->value . "\0" . $fact->area] = $fact;
                }
            }
        }
        $notes = [];
        $added = array_diff_key($arguments['head'] ?? [], $arguments['base'] ?? []);
        $removed = array_diff_key($arguments['base'] ?? [], $arguments['head'] ?? []);
        foreach (['head' => $added, 'base' => $removed] as $side => $changed) {
            $path = ('head' === $side ? $file->newPath : $file->oldPath) ?? $file->path();
            foreach ($changed as $fact) {
                $notes[] = new Note($fact->subject, 'configuration_not_traced', \sprintf('object argument "%s" = %s %s (%s); di.xml arguments are not traced', $fact->name, $fact->value, 'head' === $side ? 'added' : 'removed', $fact->area), new SourceLocation($snapshots[$side]->commit, $path, $fact->line), $side);
            }
        }

        return [$reasons, $notes];
    }

    /**
     * Snapshots whose configuration can be compared. When the two sides do not hold the same
     * vendor code, every vendor declaration present on one side only would look added or removed,
     * and vendor modules change the merged result of app/etc/di.xml. That happens when only one
     * side has vendor code indexed (typically composer.lock changed and the installed vendor/
     * matches one revision), or when composer.lock changed and a side has only some packages
     * indexed (each side then skips other packages). Those sides are compared through snapshots
     * built without vendor/ (their facts are reused from the index). Traces still use the full
     * snapshots; the missing vendor code is already a partial reason.
     *
     * @return array{Snapshot, Snapshot, string} base, head, "with_vendor" or "without_vendor"
     */
    private function comparableSnapshots(Snapshot $base, Snapshot $head, ChangeSet $changes, float $lockTimeout): array
    {
        $hasVendor = static fn(Snapshot $s): bool => \in_array($s->vendorState, [SourceListing::VENDOR_INDEXED, SourceListing::VENDOR_PARTIAL, SourceListing::VENDOR_TRACKED], true);
        $partial = SourceListing::VENDOR_PARTIAL === $base->vendorState || SourceListing::VENDOR_PARTIAL === $head->vendorState;
        // Packages left out of both sides alike (vendor/ installed from a third composer.lock) are missing from
        // both configurations: comparing the rest still shows only what the range changed.
        $sameSkipped = $base->vendorState === $head->vendorState && $base->vendorSkipped === $head->vendorSkipped;
        $sameVendor = $hasVendor($base) === $hasVendor($head) && !($partial && self::lockChanged($changes) && !$sameSkipped);
        if ($sameVendor) {
            return [$base, $head, $hasVendor($head) ? 'with_vendor' : 'without_vendor'];
        }
        $withoutVendor = $this->index->withSettings($this->index->settings()->withVendorMode('none'));
        if ($hasVendor($base)) {
            $base = $withoutVendor->build($changes->base, $lockTimeout)->snapshot;
        }
        if ($hasVendor($head)) {
            $head = $withoutVendor->build($changes->head, $lockTimeout)->snapshot;
        }

        return [$base, $head, 'without_vendor'];
    }

    private static function lockChanged(ChangeSet $changes): bool
    {
        return [] !== array_filter($changes->files, static fn(FileChange $f): bool => 'composer.lock' === $f->path());
    }

    /**
     * @param array{base: Snapshot, head: Snapshot}                   $snapshots
     * @param list<array{name: string, side: string, version: string}> $uncompared packages VendorChanges left out
     *
     * @return list<PartialReason>
     */
    private function snapshotReasons(ChangeSet $changes, IndexReader $reader, array $snapshots, array $uncompared): array
    {
        $reasons = [];
        $lockChanged = self::lockChanged($changes);
        foreach ($snapshots as $side => $snapshot) {
            if (SourceListing::VENDOR_PARTIAL === $snapshot->vendorState) {
                $reasons[$side . 'vendor'] = self::skippedPackagesReason($snapshots, $side, $this->index->settings());
            } elseif (SourceListing::VENDOR_UNAVAILABLE === $snapshot->vendorState) {
                $reasons[$side . 'vendor'] = new PartialReason(PartialReason::VENDOR_SIDE_UNAVAILABLE, \sprintf('The installed vendor/ was built from another composer.lock than the %s revision, so its vendor code was not indexed.', $side), null, $snapshot->commit);
            } elseif ($lockChanged && \in_array($snapshot->vendorState, [SourceListing::VENDOR_NONE, SourceListing::VENDOR_DISABLED], true)) {
                $reasons[$side . 'vendor'] = new PartialReason(PartialReason::VENDOR_NOT_INDEXED, \sprintf('composer.lock changed but vendor/ is not indexed at the %s revision (index.vendor or no vendor/ installed).', $side), 'composer.lock', $snapshot->commit);
            }
            foreach ($reader->issues($snapshot, 'module_config_unreadable') as $issue) {
                $reasons[$side . 'config'] = new PartialReason(PartialReason::MODULE_CONFIG_UNREADABLE, $issue->message, $issue->path, $snapshot->commit, $issue->line);
            }
        }
        $reasons[] = $this->uncomparedReason($snapshots, $uncompared);

        return array_values(array_filter($reasons));
    }

    /**
     * The upgrades whose code was not compared although vendor.use_installed indexed the side:
     * the installed copy stands in for the new version only, so an old version that is nowhere on
     * this machine leaves the upgrade uncompared. (A package the snapshot skipped is named there.)
     *
     * @param array{base: Snapshot, head: Snapshot}                   $snapshots
     * @param list<array{name: string, side: string, version: string}> $uncompared
     */
    private function uncomparedReason(array $snapshots, array $uncompared): ?PartialReason
    {
        $settings = $this->index->settings();
        $shown = [];
        $commit = null;
        foreach ($uncompared as $package) {
            $skipped = array_column($snapshots[$package['side']]->vendorSkipped, 'name');
            if (!$settings->usesInstalled($package['name']) || \in_array($package['name'], $skipped, true)) {
                continue;
            }
            $shown[] = \sprintf('%s %s', $package['name'], $package['version']);
            $commit ??= $snapshots[$package['side']]->commit;
        }
        if ([] === $shown) {
            return null;
        }

        return new PartialReason(
            PartialReason::VENDOR_PACKAGES_SKIPPED,
            \sprintf(
                'composer.lock moves %d package(s) from a version that is neither in the package archive nor in a Git clone in vendor/: %s. The code that changed in them was not compared. vendor.use_installed indexes the installed copy in place of the new version only; each run archives the installed version, so the next upgrade is compared.',
                \count($shown),
                implode(', ', $shown),
            ),
            'composer.lock',
            $commit,
        );
    }

    /**
     * Null for the head side when it skipped exactly the base side's packages (composer.lock did
     * not change in the range): the base reason then names both revisions.
     *
     * @param array{base: Snapshot, head: Snapshot} $snapshots
     */
    private static function skippedPackagesReason(array $snapshots, string $side, IndexSettings $settings): ?PartialReason
    {
        $skipped = $snapshots[$side]->vendorSkipped;
        if ([] === $skipped) {
            return null; // nothing was left out
        }
        $both = SourceListing::VENDOR_PARTIAL === $snapshots['base']->vendorState && SourceListing::VENDOR_PARTIAL === $snapshots['head']->vendorState
            && $snapshots['base']->vendorSkipped === $snapshots['head']->vendorSkipped;
        if ($both && 'head' === $side) {
            return null;
        }
        // Libraries, plugins and language packs add no module, theme or provider: no entry point is
        // missing because of them (VendorPackages, "inert"). The coverage still says vendor: partial.
        $relevant = array_values(array_filter($skipped, static fn(array $p): bool => !$p['inert']));
        if ([] === $relevant) {
            return null;
        }
        $inert = \count($skipped) - \count($relevant);
        $shown = array_map(
            static fn(array $p): string => \sprintf('%s %s (%s)', $p['name'], $p['version'], null === $p['installed'] ? 'not installed' : 'installed: ' . $p['installed']),
            \array_slice($relevant, 0, 20),
        );
        $more = \count($relevant) - \count($shown);
        $diffed = array_values(array_filter(array_column($skipped, 'name'), $settings->diffsPackage(...)));

        return new PartialReason(
            PartialReason::VENDOR_PACKAGES_SKIPPED,
            \sprintf(
                'The installed vendor/ was built from another composer.lock than the %s. Packages at the same version were indexed; %d package(s) that can add modules, themes or providers differ and were not: %s%s.%s%s',
                $both ? 'base and head revisions' : $side . ' revision',
                \count($relevant),
                implode(', ', $shown),
                $more > 0 ? \sprintf(' and %d more', $more) : '',
                0 === $inert ? '' : \sprintf(' %d other package(s) differ too (libraries, Composer plugins, language packs): they add no entry point.', $inert),
                [] === $diffed ? '' : \sprintf(
                    ' vendor.diff_packages names %s, but %s version is neither in the package archive nor in a Git clone in vendor/. Each run archives the installed version, so the next upgrade of %s is compared.',
                    implode(', ', \array_slice($diffed, 0, 5)) . (\count($diffed) > 5 ? \sprintf(' and %d more', \count($diffed) - 5) : ''),
                    1 === \count($diffed) ? 'this' : 'their',
                    1 === \count($diffed) ? 'it' : 'them',
                ),
            ),
            'composer.lock',
            $snapshots[$side]->commit,
        );
    }

    /**
     * @param list<array{path: string, old_path: ?string, status: string, kind: string, module: ?string}> $files
     * @param array<string, list<Hop>>                                                                    $followed
     * @param list<ReachedEntryPoint>                                                                     $reached
     * @param list<Seed>                                                                                  $seeds
     * @param array{base: ComponentMap, head: ComponentMap}                                                     $components
     *
     * @return list<array{name: string, type: string, status: string, reasons: list<string>}>
     */
    private function affectedModules(array $files, array $followed, array $reached, array $seeds, array $components): array
    {
        $affected = [];
        $add = static function (?Component $component, string $reason) use (&$affected): void {
            if (null === $component) {
                return;
            }
            $affected[$component->name] ??= ['name' => $component->name, 'type' => $component->type, 'status' => $component->status, 'reasons' => []];
            $affected[$component->name]['reasons'][$reason] = true;
        };
        foreach ($files as $file) {
            $add($components['head']->ownerOf($file['path']) ?? (null === $file['old_path'] ? null : $components['base']->ownerOf($file['old_path'])) ?? $components['base']->ownerOf($file['path']), 'module_level' === $file['kind'] ? 'module_level_file' : 'changed');
        }
        foreach ($seeds as $seed) {
            $add($components[$seed->side]->ownerOf($seed->location->path), 'changed');
        }
        foreach ($followed as $side => $hops) {
            foreach ($hops as $hop) {
                $add($components[$side]->ownerOf($hop->location->path), 'reached');
            }
        }
        foreach ($reached as $r) {
            $add($components[$r->seed->side]->named($r->entryPoint->module), 'entry_point');
        }
        ksort($affected, \SORT_STRING);

        $order = ['changed' => 0, 'module_level_file' => 1, 'reached' => 2, 'entry_point' => 3];

        return array_values(array_map(static function (array $m) use ($order): array {
            $reasons = array_keys($m['reasons']);
            usort($reasons, static fn(string $a, string $b): int => $order[$a] <=> $order[$b]);
            $m['reasons'] = $reasons;

            return $m;
        }, $affected));
    }

    /**
     * @return array<string, string>
     */
    private function adapterVersions(): array
    {
        $versions = [];
        foreach ($this->index->settings()->adapters as $adapter) {
            $versions[$adapter->id()] = $adapter->version();
        }

        return $versions;
    }

    /**
     * @return list<AdapterFiles>
     */
    private function adapterFiles(): array
    {
        return $this->adapterFiles ??= array_map(static fn(FrameworkAdapter $adapter): AdapterFiles => $adapter->files(), $this->index->settings()->adapters);
    }

    /** Under a directory whose files must belong to a component (AdapterFiles::codeDirectories()). */
    private function isCodePath(string $path): bool
    {
        foreach ($this->adapterFiles() as $files) {
            foreach ($files->codeDirectories() as $directory) {
                if (str_starts_with($path, $directory)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isView(string $path): bool
    {
        foreach ($this->adapterFiles() as $files) {
            if ($files->isView($path)) {
                return true;
            }
        }

        return false;
    }

    /** The first adapter's reason why a changed file is not traced (AdapterFiles::untracedFile()). */
    private function untracedFile(string $path): ?string
    {
        foreach ($this->adapterFiles() as $files) {
            $why = $files->untracedFile($path);
            if (null !== $why) {
                return $why;
            }
        }

        return null;
    }

    private function isComponentLevel(string $path, Component $owner): bool
    {
        foreach ($this->adapterFiles() as $files) {
            if ($files->isComponentLevel($path, $owner)) {
                return true;
            }
        }

        return false;
    }

    /** SOURCE_DATE_EPOCH makes the document reproducible. */
    private static function generatedAt(): int
    {
        $epoch = getenv('SOURCE_DATE_EPOCH');

        return \is_string($epoch) && ctype_digit($epoch) ? (int) $epoch : time();
    }
}
