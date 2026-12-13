<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterRegistry;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Report\Labels;
use QaImpact\Scenario\Selector;

/**
 * What every adapter must do for the core to use it unchanged (ADR 0002). A subclass gives the
 * adapter and a small committed project of its framework; the suite checks the descriptor, the
 * file rules, detection, and the facts the index derives from that project.
 *
 * Needs pdo_sqlite: the subclass declares #[RequiresPhpExtension('pdo_sqlite')].
 */
abstract class AdapterContractTestCase extends TestCase
{
    /** Kind and code names, as the result schema 1.2 accepts them */
    private const string NAME = '/^[a-z][a-z0-9_]*$/';

    abstract protected function adapter(): FrameworkAdapter;

    /** A committed project the adapter detects, with at least one entry point. */
    abstract protected function project(): TempGitRepo;

    public function testIdVersionAndDescriptorAgree(): void
    {
        $adapter = $this->adapter();

        self::assertMatchesRegularExpression(self::NAME, $adapter->id());
        self::assertNotSame('', $adapter->version());
        self::assertSame($adapter->id(), $adapter->descriptor()->adapter);
    }

    public function testEntryPointKindsHaveNamesLabelsAndAcceptedSelectorExamples(): void
    {
        $descriptor = $this->adapter()->descriptor();
        $registry = new KindRegistry([$descriptor]);

        self::assertNotEmpty($descriptor->entryPointKinds, 'an adapter without entry points reaches nothing a tester can run');
        foreach ($descriptor->entryPointKinds as $id => $kind) {
            self::assertMatchesRegularExpression(self::NAME, $id);
            self::assertNotSame('', trim($kind->label), $id);
            // The last quoted value of the hint, or the hint itself when it is a bare value.
            $example = preg_match_all('/"([^"]+)"/', $kind->selectorExample, $m) > 0 ? $m[1][\count($m[1]) - 1] : $kind->selectorExample;
            self::assertSame($id, Selector::parse($id, $example, 1, $registry)->kind, $id . ': ' . $kind->selectorExample);
        }
        foreach ($descriptor->hintIssueCodes as $code) {
            self::assertMatchesRegularExpression(self::NAME, $code);
        }
    }

    public function testTheComponentExampleMatchesItsPattern(): void
    {
        $descriptor = $this->adapter()->descriptor();

        self::assertNotSame('', trim($descriptor->componentNoun));
        self::assertSame(1, preg_match('/' . $descriptor->componentPattern . '/', $descriptor->componentExample));
        self::assertSame('module', Selector::parse('module', $descriptor->componentExample, 1, new KindRegistry([$descriptor]))->kind);
    }

    public function testItsKindsDoNotClashWithTheShippedAdapters(): void
    {
        $adapter = $this->adapter();
        $others = array_values(array_filter(AdapterRegistry::create(AdapterRegistry::NAMES), static fn(FrameworkAdapter $a): bool => $a->id() !== $adapter->id()));

        $registry = KindRegistry::of([...$others, $adapter]);

        self::assertCount(\count($others) + 1, $registry->descriptors);
    }

    public function testFileRulesAreWellFormed(): void
    {
        $files = $this->adapter()->files();

        foreach ($files->indexedExtensions() as $extension) {
            self::assertMatchesRegularExpression('/^[a-z0-9]+$/', $extension, 'lower-case, without the dot');
            self::assertNotSame('php', $extension, 'PHP is always indexed');
        }
        foreach ([...$files->defaultExcludes(), ...$files->codeDirectories(), ...$this->adapter()->environmentFiles()] as $path) {
            self::assertNotSame('', $path);
            self::assertStringStartsNotWith('/', $path, 'repository-relative');
        }
        foreach ($files->codeDirectories() as $directory) {
            self::assertStringEndsWith('/', $directory);
        }
        foreach ($files->notPhpSuffixes() as $suffix) {
            self::assertMatchesRegularExpression('/^\..+\.php$/', $suffix);
        }
        $ids = array_map(static fn($e): string => $e->id(), $this->adapter()->fileExtractors());
        self::assertSame(array_values(array_unique($ids)), $ids, 'extractor ids are unique');
        foreach ($this->adapter()->frameworkDispatchedMethods() as $method) {
            self::assertMatchesRegularExpression('/^[a-z0-9_\\\\]+::[a-z0-9_]+\(\)$/', $method, 'a lower-case method key');
        }
    }

    public function testDetectsItsProjectButNotAnEmptyRepository(): void
    {
        $project = $this->project();
        $empty = TempGitRepo::create()->write('README.md', "docs\n");
        $empty->commit('v1');

        self::assertTrue($this->adapter()->detect(new RepositoryTree($project->path, $project->head())));
        self::assertFalse($this->adapter()->detect(new RepositoryTree($empty->path, $empty->head())));
    }

    public function testTheIndexOfItsProjectHoldsOnlyDeclaredKinds(): void
    {
        $adapter = $this->adapter();
        $project = $this->project();
        [$entryPoints, $edges] = $this->derived($project);
        $descriptor = $adapter->descriptor();
        $labels = new Labels(new KindRegistry([$descriptor]));

        self::assertNotEmpty($entryPoints);
        foreach ($entryPoints as $ep) {
            self::assertArrayHasKey($ep->kind, $descriptor->entryPointKinds, $ep->id);
            self::assertStringStartsWith('ep:' . $ep->kind . ':', $ep->id);
            self::assertSame($descriptor->entryPointKinds[$ep->kind]->label, $labels->entryPoint($ep->id)[0]);
            self::assertTrue('*' === $ep->area || \in_array($ep->area, $descriptor->areas, true), $ep->id . ' in area ' . $ep->area);
        }
        foreach ($edges as $edge) {
            self::assertArrayHasKey($edge->kind, $descriptor->edgeKinds, 'derived edge kind');
            self::assertTrue('*' === $edge->area || \in_array($edge->area, $descriptor->areas, true), $edge->kind . ' in area ' . $edge->area);
        }
        // Files an extractor reads must be indexed, or the extractor never sees them.
        $extensions = ['php', ...$adapter->files()->indexedExtensions()];
        foreach ((new RepositoryTree($project->path, $project->head()))->paths() as $path) {
            foreach ($adapter->fileExtractors() as $extractor) {
                if ($extractor->supports($path)) {
                    self::assertContains(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), $extensions, $extractor->id() . ' reads ' . $path);
                }
            }
        }
    }

    public function testDeriveIsDeterministic(): void
    {
        $project = $this->project();

        self::assertEquals($this->derived($project), $this->derived($project), 'two indexes of the same commit');
    }

    /**
     * @return array{list<EntryPoint>, list<IndexedEdge>}
     */
    private function derived(TempGitRepo $project): array
    {
        $service = new IndexService($project->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [$this->adapter()]));
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $reader = $service->reader();

        return [$reader->entryPoints($snapshot), $reader->derivedEdges($snapshot)];
    }
}
