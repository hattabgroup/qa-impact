<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\Note;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * What the core offers adapters beyond Magento (v0.2 stage L1.7), through an adapter it has never
 * heard of: a page file as an entry point target, a route whose definition changes, and a hint
 * note on a symbol the trace visits.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class GenericAdapterFeaturesTest extends TestCase
{
    private const string PAGE = "<?php\nnamespace App;\n\nclass Page\n{\n    public function render(): string\n    {\n        return '%s';\n    }\n}\n";

    public function testAChangedPageFileReachesTheEntryPointThatTargetsIt(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('pages/home.tpl', "<h1>Welcome back</h1>\n"));

        $reached = self::reached($result, 'ep:page:home');
        self::assertNotNull($reached);
        self::assertSame('file:pages/home.tpl@head', $reached->seed->id);
    }

    public function testARouteWhoseDefinitionChangedIsChanged(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('routes/auth.tpl', "middleware\n"));

        $changed = array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::ENTRY_POINT === $s->origin));
        self::assertSame(['entry_point_changed'], array_map(static fn(Seed $s): string => $s->change, $changed));
        self::assertNotNull(self::reached($result, 'ep:route:GET:/home'));
    }

    public function testAHintBecomesANoteWhereTheTraceVisitsItsSymbol(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('app/Page.php', \sprintf(self::PAGE, 'Welcome back')));

        self::assertNotNull(self::reached($result, 'ep:route:GET:/home'));
        $hints = array_values(array_filter($result->notes, static fn(Note $n): bool => 'fake_policy' === $n->reason));
        self::assertCount(1, $hints);
        self::assertSame('App\Page::render()', $hints[0]->symbol);
        self::assertSame('A policy guards this page: test it signed in and signed out.', $hints[0]->detail);
        self::assertSame('app/Page.php:6', $hints[0]->location->path . ':' . $hints[0]->location->startLine);
    }

    public function testWithoutTheseChangesNothingIsReported(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('README.md', "docs\n"));

        self::assertSame([], $result->reached);
        self::assertSame([], $result->seeds);
    }

    /**
     * @param \Closure(TempGitRepo): TempGitRepo $change the head commit's change
     */
    private function analyze(\Closure $change): AnalysisResult
    {
        $repo = TempGitRepo::create();
        $repo->write('app/Page.php', \sprintf(self::PAGE, 'Welcome'))->write('pages/home.tpl', "<h1>Welcome</h1>\n");
        $base = $repo->commit('v1');
        $head = $change($repo)->commit('v2');

        $adapter = new FakeAdapter(['tpl'], [], self::descriptor(), self::derive(...));
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [$adapter]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    private static function descriptor(): AdapterDescriptor
    {
        return new AdapterDescriptor('fake', [
            new EntryPointKind('page', 'page', 10, false, SelectorSyntax::Name, 'home'),
            new EntryPointKind('route', 'route', 20, true, SelectorSyntax::MethodPath, '"GET /home"', compareDefinition: true),
        ], [], [], 'package', '^[a-z*]+$', 'shop', ['fake_policy']);
    }

    /** A page file, a route whose middleware is "auth" once routes/auth.tpl exists, and a policy hint. */
    private static function derive(SnapshotView $view): DerivedFacts
    {
        $render = SymbolId::method('App\Page', 'render');
        $entryPoints = [new EntryPoint('ep:route:GET:/home', 'route', '*', $render, Strength::Proven, 'middleware: ' . ($view->hasPath('routes/auth.tpl') ? 'auth' : 'none'), '', new SourceLocation($view->commit, 'app/Page.php', 6))];
        if ($view->hasPath('pages/home.tpl')) {
            $entryPoints[] = new EntryPoint('ep:page:home', 'page', '*', SymbolId::file('pages/home.tpl'), Strength::Proven, null, '', new SourceLocation($view->commit, 'pages/home.tpl', 1));
        }

        return new DerivedFacts([], $entryPoints, [], [new Issue('fake_policy', $render->key, 'A policy guards this page: test it signed in and signed out.', 'app/Page.php', 6)]);
    }

    private static function reached(AnalysisResult $result, string $id): ?ReachedEntryPoint
    {
        foreach ($result->reached as $reached) {
            if ($id === $reached->entryPoint->id) {
                return $reached;
            }
        }

        return null;
    }
}
