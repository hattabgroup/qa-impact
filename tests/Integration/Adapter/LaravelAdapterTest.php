<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterRegistry;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\Laravel\ComposerFacts;
use QaImpact\Adapter\Laravel\Derivation\Route;
use QaImpact\Adapter\Laravel\Derivation\RouteDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteMiddleware;
use QaImpact\Adapter\Laravel\Extractor\ComposerExtractor;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Adapter\Laravel\LaravelVersion;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\SnapshotView;
use QaImpact\Scenario\Selector;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * The Laravel adapter (v0.2 stages L3.1–L3.3): detection, file rules, Composer facts, the Laravel
 * version, the route and middleware facts of both structures, and the routes derived from them. Routes become entry points in
 * L3.3–L3.5, and with them comes the adapter contract suite.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelAdapterTest extends TestCase
{
    public function testDetectsALaravelApplicationOfEitherStructure(): void
    {
        $adapter = new LaravelAdapter();

        foreach (['modern' => LaravelSkeleton::modern(), 'classic' => LaravelSkeleton::classic()] as $structure => $repo) {
            $repo->commit('v1');
            self::assertTrue($adapter->detect(new RepositoryTree($repo->path, $repo->head())), $structure);
            self::assertFalse((new MagentoAdapter())->detect(new RepositoryTree($repo->path, $repo->head())), 'Magento does not claim a Laravel app');
        }
    }

    public function testDoesNotDetectMagentoAPackageOrABrokenManifest(): void
    {
        $magento = AcmeGreetingFixture::create();
        $package = TempGitRepo::create()->write('composer.json', '{"name": "acme/billing", "require": {"illuminate/support": "^12.0"}}');
        $package->commit('v1');
        $broken = TempGitRepo::create()->write('composer.json', '{"require": {"laravel/framework": ');
        $broken->commit('v1');

        foreach ([$magento, $package, $broken] as $repo) {
            self::assertFalse((new LaravelAdapter())->detect(new RepositoryTree($repo->path, $repo->head())), $repo->path);
        }
    }

    public function testTheDescriptorDeclaresRoutesAndTurnsOnThePhpFeatures(): void
    {
        $descriptor = (new LaravelAdapter())->descriptor();
        $registry = new KindRegistry([$descriptor]);

        self::assertSame(['route', 'route_group', 'filament', 'livewire', 'command', 'job', 'schedule'], array_keys($descriptor->entryPointKinds));
        self::assertSame('ep:schedule:command:invoices:send', Selector::parse('schedule', 'command:invoices:send', 1, $registry)->glob);
        self::assertSame('ep:command:invoices:send', Selector::parse('command', 'invoices:send', 1, $registry)->glob);
        self::assertSame('ep:route:GET:/users/{user}', Selector::parse('route', 'GET /users/{user}', 1, $registry)->glob);
        self::assertSame('ep:route_group:web', Selector::parse('route_group', 'web', 1, $registry)->glob);
        self::assertSame('module', Selector::parse('module', 'acme/billing', 1, $registry)->kind);
        self::assertSame('+closures+container+scopes', $descriptor->phpFeatures->suffix());
        self::assertCount(2, KindRegistry::of(AdapterRegistry::create(AdapterRegistry::NAMES))->descriptors, 'no clash with Magento');
    }

    public function testTheIndexReadsComposerAndLeavesBladeAndStorageOut(): void
    {
        $repo = LaravelSkeleton::modern();
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $reader = $service->reader();

        self::assertSame([], $reader->parseErrors($snapshot), 'a Blade template is not parsed as PHP');
        self::assertSame([], $reader->symbolsAt($snapshot, 'storage/logs/laravel.log'));
        self::assertContains('php@3+closures+container+scopes', array_map(static fn($e): string => $e->id(), $service->settings()->extractors));
        $facts = $reader->configFacts($snapshot, [ComposerFacts::PACKAGE, ComposerFacts::REQUIRE, ComposerFacts::AUTOLOAD]);
        self::assertSame(
            ['composer.json composer_autoload App\\ app/', 'composer.json composer_autoload Database\\Factories\\ database/factories/', 'composer.json composer_autoload Tests\\ tests/', 'composer.json composer_require laravel/framework ^12.0', 'composer.json composer_require php ^8.2', 'composer.json composer_require phpunit/phpunit ^11.5', 'composer.lock composer_package laravel/framework v12.3.0', 'composer.lock composer_package phpunit/phpunit 11.5.2'],
            self::sorted(array_map(static fn(array $f): string => $f['location']->path . ' ' . $f['fact']->type . ' ' . $f['fact']->subject . ' ' . $f['fact']->value, $facts)),
        );
        $lock = array_values(array_filter($facts, static fn(array $f): bool => 'laravel/framework' === $f['fact']->subject && ComposerFacts::PACKAGE === $f['fact']->type));
        self::assertSame(4, $lock[0]['fact']->line, 'the line of the package in composer.lock');
    }

    public function testTheIndexReadsRoutesAndMiddlewareOfEitherStructure(): void
    {
        $types = [LaravelFacts::ROUTE, LaravelFacts::ROUTE_FILE, LaravelFacts::MIDDLEWARE, LaravelFacts::MIDDLEWARE_ALIAS];
        $line = static fn(array $f): string => $f['location']->path . ' ' . $f['fact']->type . ' ' . $f['fact']->subject . ' ' . $f['fact']->value;

        self::assertSame([
            'bootstrap/app.php laravel_route health up',
            'bootstrap/app.php laravel_route_file routes/console.php with_routing',
            'bootstrap/app.php laravel_route_file routes/web.php with_routing',
            'routes/web.php laravel_route get /',
        ], self::sorted(array_map($line, self::facts(LaravelSkeleton::modern(), $types))));

        self::assertSame([
            'app/Http/Kernel.php laravel_middleware  Illuminate\Http\Middleware\HandleCors',
            'app/Http/Kernel.php laravel_middleware api Illuminate\Routing\Middleware\SubstituteBindings',
            'app/Http/Kernel.php laravel_middleware web Illuminate\Session\Middleware\StartSession',
            'app/Http/Kernel.php laravel_middleware_alias auth App\Http\Middleware\Authenticate',
            'app/Providers/RouteServiceProvider.php laravel_route_file routes/api.php group',
            'app/Providers/RouteServiceProvider.php laravel_route_file routes/web.php group',
            'routes/web.php laravel_route get /',
        ], self::sorted(array_map($line, self::facts(LaravelSkeleton::classic(), $types))));
    }

    public function testDerivesTheRoutesOfEitherStructureFromTheIndex(): void
    {
        $routes = static function (TempGitRepo $repo): array {
            $repo->commit('v1');
            $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
            $snapshot = $service->snapshotFor($service->resolve('HEAD'));
            $table = RouteDerivation::derive(new SnapshotView($service->database(), $snapshot->id, $snapshot->commit));

            return array_map(static fn(Route $r): string => $r->methodList() . ' ' . $r->uri . ' ' . $r->action->display() . ' [' . implode(', ', array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $r->middleware)) . ']', $table->routes);
        };

        self::assertSame([
            'GET|HEAD up Closure []',
            'GET|HEAD / Closure [Illuminate\Cookie\Middleware\EncryptCookies, Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse, Illuminate\Session\Middleware\StartSession, Illuminate\View\Middleware\ShareErrorsFromSession, Illuminate\Foundation\Http\Middleware\ValidateCsrfToken, Illuminate\Routing\Middleware\SubstituteBindings]',
        ], $routes(LaravelSkeleton::modern()));
        self::assertSame([
            'GET|HEAD / Closure [Illuminate\Session\Middleware\StartSession]',
        ], $routes(LaravelSkeleton::classic()), 'Laravel 10: the Kernel\'s web group');
    }

    public function testTheVersionComesFromTheLockThenTheConstraint(): void
    {
        $fact = static fn(string $type, string $value, string $path): array => ['path' => $path, 'fact' => new ConfigFact($type, '*', ComposerFacts::FRAMEWORK, '', $value, [], 1)];

        $locked = LaravelVersion::fromFacts([$fact(ComposerFacts::REQUIRE, '^11.0', 'composer.json'), $fact(ComposerFacts::PACKAGE, 'v12.3.0', 'composer.lock')]);
        self::assertSame(['12.3.0', 12, 'composer.lock', LaravelVersion::FULL], [$locked->version, $locked->major, $locked->source, $locked->support()]);

        $constraint = LaravelVersion::fromFacts([$fact(ComposerFacts::REQUIRE, '^11.31|^12.0', 'composer.json')]);
        self::assertSame([null, 12, 'composer.json'], [$constraint->version, $constraint->major, $constraint->source]);

        self::assertSame(LaravelVersion::WORKS, LaravelVersion::fromFacts([$fact(ComposerFacts::PACKAGE, 'v11.44.0', 'composer.lock')])->support());
        self::assertSame(LaravelVersion::BEST_EFFORT, LaravelVersion::fromFacts([$fact(ComposerFacts::PACKAGE, '10.48.0', 'composer.lock')])->support());
        self::assertSame(LaravelVersion::UNTESTED, LaravelVersion::fromFacts([$fact(ComposerFacts::PACKAGE, 'v14.0.0', 'composer.lock')])->support());
        self::assertSame(LaravelVersion::UNKNOWN, LaravelVersion::fromFacts([])->support());
    }

    public function testComposerExtractorReportsInvalidJson(): void
    {
        $facts = (new ComposerExtractor())->extract('{"require": ', str_repeat('a', 40), 'composer.json');

        self::assertCount(1, $facts->parseErrors);
        self::assertStringStartsWith('Invalid JSON', $facts->parseErrors[0]->message);
        self::assertFalse((new ComposerExtractor())->supports('vendor/acme/billing/composer.json'), 'only the root files');
    }

    /**
     * @param list<string> $types
     *
     * @return list<array{location: \QaImpact\Model\SourceLocation, fact: ConfigFact}>
     */
    private static function facts(TempGitRepo $repo, array $types): array
    {
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));

        return $service->reader()->configFacts($service->snapshotFor($service->resolve('HEAD')), $types);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function sorted(array $lines): array
    {
        sort($lines);

        return $lines;
    }
}
