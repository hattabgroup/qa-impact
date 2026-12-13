<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\Hop;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\SymbolId;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * A route whose action is a closure (v0.2 stage L2.1, ADR 0004): an edit inside the closure seeds
 * that closure as body_changed and reaches the route; a change of code the closure calls reaches it
 * through the closure. Without named closures the same edit is a file-level change and seeds nothing.
 * With container resolution (L2.2), a service the closure resolves from the container reaches it too.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class NamedClosureTraceTest extends TestCase
{
    private const string ROUTES = "<?php\nuse App\\Greeter;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/', function () {\n    return Greeter::hello('%s');\n});\n\nRoute::get('/about', fn () => app(Greeter::class)->about());\n";

    private const string GREETER = "<?php\nnamespace App;\n\nclass Greeter\n{\n    public static function hello(string \$name): string\n    {\n        return '%s ' . \$name;\n    }\n\n    public function about(): string\n    {\n        return 'about us';\n    }\n}\n";

    public function testAnEditInsideARouteClosureSeedsTheClosureAndReachesTheRoute(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('routes/web.php', \sprintf(self::ROUTES, 'friend')));

        self::assertSame(["sym:closure:routes/web.php@get('/')@head body_changed"], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, $result->seeds));
        self::assertSame(['ep:route:GET:/'], array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached));
    }

    public function testCodeTheClosureCallsReachesTheRouteThroughIt(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('app/Greeter.php', \sprintf(self::GREETER, 'Hi')));

        self::assertSame(['ep:route:GET:/'], array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached));
        self::assertContains(
            "closure:routes/web.php@get('/') -static_call-> App\\Greeter::hello()",
            array_map(static fn(Hop $h): string => $h->from->display . ' -' . $h->kind . '-> ' . $h->to->display, $result->reached[0]->hops),
        );
    }

    public function testWithoutNamedClosuresTheEditSeedsNothing(): void
    {
        $result = $this->analyze(static fn(TempGitRepo $repo) => $repo->write('routes/web.php', \sprintf(self::ROUTES, 'friend')), closures: false);

        self::assertSame([], $result->seeds);
        self::assertSame([], $result->reached);
    }

    public function testAServiceResolvedFromTheContainerReachesTheRouteThatResolvesIt(): void
    {
        $change = static fn(TempGitRepo $repo) => $repo->write('app/Greeter.php', str_replace("'about us'", "'about the team'", \sprintf(self::GREETER, 'Hello')));

        $resolved = $this->analyze($change, container: true);
        self::assertSame(['ep:route:GET:/about'], array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $resolved->reached));
        self::assertContains(
            "closure:routes/web.php@get('/about') -call-> App\\Greeter::about()",
            array_map(static fn(Hop $h): string => $h->from->display . ' -' . $h->kind . '-> ' . $h->to->display, $resolved->reached[0]->hops),
        );

        self::assertSame([], $this->analyze($change)->reached, 'without container resolution app(…) has no known type');
    }

    /**
     * @param \Closure(TempGitRepo): TempGitRepo $change the head commit's change
     */
    private function analyze(\Closure $change, bool $closures = true, bool $container = false): AnalysisResult
    {
        $repo = TempGitRepo::create();
        $repo->write('routes/web.php', \sprintf(self::ROUTES, 'world'))->write('app/Greeter.php', \sprintf(self::GREETER, 'Hello'));
        $base = $repo->commit('v1');
        $head = $change($repo)->commit('v2');

        $descriptor = new AdapterDescriptor(
            'fake',
            [new EntryPointKind('route', 'route', 10, true, SelectorSyntax::MethodPath, '"GET /"')],
            [],
            [],
            'package',
            '^[a-z*]+$',
            'shop',
            phpFeatures: new PhpAnalysisFeatures(namedClosures: $closures, containerResolution: $container),
        );
        $adapter = new FakeAdapter([], [], $descriptor, self::derive(...));
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [$adapter]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    /** The routes "GET /" and "GET /about" run the closures that are their actions. */
    private static function derive(SnapshotView $view): DerivedFacts
    {
        $route = static fn(string $path, int $line): EntryPoint => new EntryPoint('ep:route:GET:' . $path, 'route', '*', SymbolId::closure(SymbolId::file('routes/web.php'), "get('{$path}')"), Strength::Proven, null, '', new SourceLocation($view->commit, 'routes/web.php', $line));

        return new DerivedFacts([], [$route('/', 5), $route('/about', 9)]);
    }
}
