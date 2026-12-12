<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\Magento\Derivation\ModuleMap;
use QaImpact\Adapter\Magento\Derivation\WidgetDerivation;
use QaImpact\Change\ChangeSet;
use QaImpact\Change\FileChange;
use QaImpact\Cli\Application;
use QaImpact\Git\BlobReader;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexedEdge;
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
    /** Changed files under these directories must belong to a component; otherwise the result is partial. */
    private const array CODE_DIRECTORIES = ['app/code/', 'app/design/', 'app/i18n/', 'lib/internal/'];

    public function __construct(
        private readonly IndexService $index,
        private readonly int $maxDepth = 8,
        private readonly int $maxFanout = 200,
    ) {}

    public function analyze(ChangeSet $changes, float $lockTimeout = IndexService::DEFAULT_LOCK_TIMEOUT, ?int $generatedAt = null, ?Catalog $catalog = null): AnalysisResult
    {
        $catalog ??= Catalog::empty();
        $changes = $this->withPackageChanges($changes);
        $blobs = new BlobReader($this->index->repositoryRoot(), $changes->outsideGit);
        try {
            $symbols = (new ChangedSymbolMapper($blobs))->map($changes);
        } finally {
            $blobs->close();
        }

        $head = $this->index->build($changes->head, $lockTimeout)->snapshot;
        $base = $changes->base->commit === $changes->head->commit ? $head : $this->index->build($changes->base, $lockTimeout)->snapshot;
        $reader = $this->index->reader();
        $snapshots = ['base' => $base, 'head' => $head];
        $dispatched = array_merge([], ...array_map(static fn(FrameworkAdapter $a): array => $a->frameworkDispatchedMethods(), $this->index->settings()->adapters));
        $kinds = KindRegistry::of($this->index->settings()->adapters);
        $graphs = ['base' => new ImpactGraph($reader, $base, 'base', $kinds, $dispatched), 'head' => new ImpactGraph($reader, $head, 'head', $kinds, $dispatched)];
        $modules = ['base' => new ModuleMap($reader->components($base)), 'head' => new ModuleMap($reader->components($head))];

        $builder = new SeedBuilder($kinds);
        [$compareBase, $compareHead, $configurationCompared] = $this->comparableSnapshots($base, $head, $changes, $lockTimeout);
        $seeds = [
            ...$builder->fromSymbols($symbols),
            ...$builder->fromConfiguration($reader, $compareBase, $compareHead),
            ...$builder->fromFiles($changes, static fn(string $side, SymbolId $node): bool => [] !== $graphs[$side]->predecessors($node)),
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

        [$files, $fileReasons, $fileNotes, $counts] = $this->classifyFiles($changes, $reader, $snapshots, $modules);
        foreach ($fileNotes as $note) {
            $notes[$note->sortKey() . "\0" . $note->symbol] = $note;
        }
        ksort($notes, \SORT_STRING);

        $partial = [...$fileReasons, ...self::untracedViewFiles($changes, $reader, $snapshots, $modules, $reached), ...$this->snapshotReasons($changes, $reader, $snapshots)];
        foreach ($symbols->parseErrors as $error) {
            $partial[] = new PartialReason(PartialReason::PARSE_ERROR, $error['message'], $error['location']->path, $error['location']->rev, $error['location']->startLine);
        }
        if ([] !== $truncations) {
            $partial[] = new PartialReason(PartialReason::TRUNCATED, \sprintf('%d trace(s) stopped at analysis.max_depth=%d, analysis.max_fanout=%d or %d states per trace; see "truncated".', \count($truncations), $this->maxDepth, $this->maxFanout, ImpactTracer::MAX_STATES));
        }
        usort($partial, static fn(PartialReason $a, PartialReason $b): int => strcmp($a->sortKey(), $b->sortKey()));
        usort($truncations, static fn(Truncation $a, Truncation $b): int => [$a->seed, $a->symbol, $a->reason] <=> [$b->seed, $b->symbol, $b->reason]);
        usort($seeds, static fn(Seed $a, Seed $b): int => strcmp($a->id, $b->id));

        $affected = $this->affectedModules($files, $followed, $reached, $seeds, $modules);
        $qa = (new ScenarioMapper($reader, $snapshots))->map($catalog, AnalysisResult::entryPointRows($reached), $symbolsReached, $affected, $seeds);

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
                'configuration_compared' => $configurationCompared,
                'catalog_scenarios' => \count($catalog->active()),
                'scenarios_matched' => \count($qa['scenarios']),
                'uncovered_entry_points' => \count($qa['uncovered']),
                'linked_tests' => \count($qa['tests']),
            ],
            $generatedAt ?? self::generatedAt(),
            $qa['scenarios'],
            $qa['uncovered'],
            $qa['questions'],
            $qa['tests'],
            $catalog->files,
        );
    }

    /**
     * With vendor.diff_packages: archives the installed version of those packages (for the next
     * upgrade), then adds the files that differ inside the ones composer.lock moved in this range.
     */
    private function withPackageChanges(ChangeSet $changes): ChangeSet
    {
        $settings = $this->index->settings();
        if ([] === $settings->diffPackages) {
            return $changes;
        }
        try {
            PackageSource::forRepository($this->index->repositoryRoot(), $settings)->archiveInstalled();
        } catch (\Throwable) {
            // Only the next upgrade needs the archive: this analysis goes on without it.
        }

        return (new VendorChanges($this->index->repositoryRoot(), $settings))->extend($changes);
    }

    /**
     * @param array{base: Snapshot, head: Snapshot}   $snapshots
     * @param array{base: ModuleMap, head: ModuleMap} $modules
     *
     * @return array{list<array{path: string, old_path: ?string, status: string, kind: string, module: ?string}>, list<PartialReason>, list<Note>, array<string, int>}
     */
    private function classifyFiles(ChangeSet $changes, IndexReader $reader, array $snapshots, array $modules): array
    {
        $files = [];
        $reasons = [];
        $notes = [];
        $counts = [];
        $settings = $this->index->settings();
        foreach ($changes->files as $file) {
            $path = $file->path();
            $side = null === $file->newPath ? 'base' : 'head';
            $owner = $modules[$side]->ownerOf($path);
            $kind = match (true) {
                $file->binary => 'binary',
                'composer.lock' === $path => 'dependencies',
                ChangedSymbolMapper::isPhp($path) => 'php',
                // Read for the blocks and scripts it loads, but a template or a script is not configuration:
                // it stays module level. requirejs-config.js is configuration.
                null !== $owner && (str_ends_with(strtolower($path), '.phtml') || (str_ends_with(strtolower($path), '.js') && 'requirejs-config.js' !== basename($path))) => 'module_level',
                null !== $settings->extractorIdFor($path) => 'configuration',
                null !== $owner => 'module_level',
                default => 'project',
            };
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            $files[] = ['path' => $path, 'old_path' => $file->oldPath !== $file->newPath ? $file->oldPath : null, 'status' => $file->status->value, 'kind' => $kind, 'module' => $owner?->name];

            if (null === $owner && self::isCodePath($path)) {
                $reasons[] = new PartialReason(PartialReason::UNOWNED_PATH, 'Changed file is under a code directory but no registered component owns it.', $path, $snapshots[$side]->commit);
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
     * Changed view files (templates, layout, JavaScript, styles, UI components of a module's `view/`
     * or of a theme's `web/` and `<Vendor_Module>/` folders) that reach no entry point. Such a file is shown by some page or admin screen;
     * when the trace cannot say which, the report must not read as "nothing to test".
     *
     * @param array{base: Snapshot, head: Snapshot}   $snapshots
     * @param array{base: ModuleMap, head: ModuleMap} $modules
     * @param list<ReachedEntryPoint>                 $reached
     *
     * @return list<PartialReason>
     */
    private static function untracedViewFiles(ChangeSet $changes, IndexReader $reader, array $snapshots, array $modules, array $reached): array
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
            $owner = $modules[$side]->ownerOf($path);
            if (null === $owner || '' === $owner->root || !str_starts_with($path, $owner->root . '/')) {
                continue;
            }
            $relative = substr($path, \strlen($owner->root) + 1);
            // A theme's view files are its `web/` and `<Vendor_Module>/` folders (not i18n/, etc/, media/ …).
            $view = 'theme' === $owner->type ? 1 === preg_match('#^(web/|[A-Za-z0-9]+_[A-Za-z0-9]+/)#', $relative) : 'module' === $owner->type && str_starts_with($relative, 'view/');
            if (!$view) {
                continue;
            }
            $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
            $widget = $owner->isActive() ? self::widgetOf($reader, $snapshots[$side], SymbolId::file($path)->key) : null;
            if (null !== $widget) {
                $what = (SymbolId::file($path)->key === $widget->target->key ? 'it is the ' : 'it is loaded by the ') . $widget->via;
                $reasons[] = new PartialReason(PartialReason::UNTRACED_VIEW_FILE, \sprintf('Changed view file reaches no entry point: %s. Editors place widgets in CMS pages, CMS blocks or widget instances, which are in the database. Test the pages that show this widget.', $what), $path, $snapshots[$side]->commit);
                continue;
            }
            $what = match (true) {
                !$owner->isActive() => \sprintf('it belongs to %s, which is not enabled or not in use', $owner->name),
                'phtml' === $extension => 'no layout file, block class or other template the index knows renders this template',
                str_contains($relative, '/layout/') && 'xml' === $extension => 'no page loads this layout file',
                str_contains($relative, '/ui_component/') => 'UI components are not traced to pages',
                \in_array($extension, ['less', 'css'], true) && 1 === preg_match('#(^|/)_?email[^/]*$#', $path) => 'e-mail styles are compiled into transactional e-mails, not pages. Send the e-mails that use them',
                'js' === $extension => 'no template, layout file or RequireJS configuration the index knows loads this script',
                'html' === $extension => 'no layout file or script the index knows uses this Knockout template',
                \in_array($extension, ['less', 'css', 'scss'], true) => 'no theme style source and no <head> asset the index knows includes these styles',
                default => 'this kind of view file is not traced to pages',
            };
            $reasons[] = new PartialReason(PartialReason::UNTRACED_VIEW_FILE, \sprintf('Changed view file reaches no entry point: %s. Find the pages or admin screens that show it and test them by hand.', $what), $path, $snapshots[$side]->commit);
        }

        return $reasons;
    }

    /**
     * The widget whose template renders a file, directly or through the scripts and templates it
     * loads (a few front-end edges back), or null.
     */
    private static function widgetOf(IndexReader $reader, Snapshot $snapshot, string $key): ?IndexedEdge
    {
        $kinds = [WidgetDerivation::KIND, 'template', 'js_component', 'js_dependency', 'requirejs_mixin', 'ko_template'];
        $queue = [$key];
        $seen = [$key => true];
        for ($i = 0; $i < \count($queue) && $i < 50; ++$i) {
            foreach ($reader->callersOf($snapshot, $queue[$i], $kinds) as $edge) {
                if (WidgetDerivation::KIND === $edge->kind) {
                    return $edge;
                }
                if (str_starts_with($edge->source->key, 'file:') && !isset($seen[$edge->source->key])) {
                    $seen[$edge->source->key] = true;
                    $queue[] = $edge->source->key;
                }
            }
        }

        return null;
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
        $sameVendor = $hasVendor($base) === $hasVendor($head) && !($partial && self::lockChanged($changes));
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
     * @param array{base: Snapshot, head: Snapshot} $snapshots
     *
     * @return list<PartialReason>
     */
    private function snapshotReasons(ChangeSet $changes, IndexReader $reader, array $snapshots): array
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

        return array_values(array_filter($reasons));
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
        $shown = array_map(
            static fn(array $p): string => \sprintf('%s %s (%s)', $p['name'], $p['version'], null === $p['installed'] ? 'not installed' : 'installed: ' . $p['installed']),
            \array_slice($skipped, 0, 20),
        );
        $more = \count($skipped) - \count($shown);
        $diffed = array_values(array_filter(array_column($skipped, 'name'), $settings->diffsPackage(...)));

        return new PartialReason(
            PartialReason::VENDOR_PACKAGES_SKIPPED,
            \sprintf(
                'The installed vendor/ was built from another composer.lock than the %s. Packages at the same version were indexed; %d package(s) differ and were not: %s%s.%s',
                $both ? 'base and head revisions' : $side . ' revision',
                \count($skipped),
                implode(', ', $shown),
                $more > 0 ? \sprintf(' and %d more', $more) : '',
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
     * @param array{base: ModuleMap, head: ModuleMap}                                                     $modules
     *
     * @return list<array{name: string, type: string, status: string, reasons: list<string>}>
     */
    private function affectedModules(array $files, array $followed, array $reached, array $seeds, array $modules): array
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
            $add($modules['head']->ownerOf($file['path']) ?? (null === $file['old_path'] ? null : $modules['base']->ownerOf($file['old_path'])) ?? $modules['base']->ownerOf($file['path']), 'module_level' === $file['kind'] ? 'module_level_file' : 'changed');
        }
        foreach ($seeds as $seed) {
            $add($modules[$seed->side]->ownerOf($seed->location->path), 'changed');
        }
        foreach ($followed as $side => $hops) {
            foreach ($hops as $hop) {
                $add($modules[$side]->ownerOf($hop->location->path), 'reached');
            }
        }
        foreach ($reached as $r) {
            $add($modules[$r->seed->side]->module($r->entryPoint->module), 'entry_point');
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

    private static function isCodePath(string $path): bool
    {
        foreach (self::CODE_DIRECTORIES as $directory) {
            if (str_starts_with($path, $directory)) {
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
