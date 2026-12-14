<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Derivation\HintDerivation;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Model\Strength;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;

/**
 * What the static reading of routes misses is reported (v0.2 stage L3.5).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelRouteIssuesTest extends TestCase
{
    public function testEveryRouteTheAdapterCannotReadIsAnIssue(): void
    {
        $repo = LaravelSkeleton::modern()
            ->write('routes/web.php', <<<'PHP'
                <?php
                use App\Http\Controllers\MissingController;
                use Illuminate\Support\Facades\Route;

                Route::get('/', fn () => 'home');
                Route::get($uri, fn () => 'computed');
                Route::resource($name, \App\Http\Controllers\Controller::class);
                Route::get('/mw', fn () => 1)->middleware($middleware);
                Route::get('/action', $action);
                Route::get('/missing', [MissingController::class, 'index']);
                Route::auth();
                Route::group([], $file);
                Route::group([], base_path('routes/gone.php'));
                Route::get('/exports/{id}', [\App\Http\Controllers\ExportController::class, 'show']);
                Route::get('/exports/{id}/zip', [\App\Http\Controllers\ExportController::class, 'zip']);
                Route::group([], base_path(sprintf('routes/%s.extra.php', $type)));

                PHP)
            ->write('routes/admin.extra.php', "<?php\n\nRoute::get('/admin', fn () => 1);\n")
            ->write('app/Http/Controllers/ExportController.php', <<<'PHP'
                <?php
                namespace App\Http\Controllers;

                class ExportController extends Controller
                {
                    public function __construct()
                    {
                        $this->middleware(Permission::Export->middleware());
                    }

                    public function show() {}

                    public function zip() {}
                }

                PHP)
            ->write('routes/orphan.php', "<?php\n\nRoute::get('/orphan', fn () => 1);\n")
            ->write('composer.json', json_encode([
                'name' => 'acme/shop',
                'require' => ['laravel/framework' => '^12.0', 'acme/blog' => '^1.0', 'acme/indexed' => '^1.0', 'acme/quiet' => '^1.0'],
                'extra' => ['laravel' => ['dont-discover' => ['acme/quiet']]],
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR))
            ->write('composer.lock', json_encode(['packages' => [
                ['name' => 'acme/blog', 'version' => '1.2.0', 'extra' => ['laravel' => ['providers' => ['Acme\Blog\BlogServiceProvider']]]],
                ['name' => 'acme/indexed', 'version' => '1.0.0', 'extra' => ['laravel' => ['providers' => ['Acme\Indexed\IndexedServiceProvider']]]],
                ['name' => 'acme/quiet', 'version' => '1.0.0', 'extra' => ['laravel' => ['providers' => ['Acme\Quiet\QuietServiceProvider']]]],
                ['name' => 'acme/plain', 'version' => '1.0.0'],
                ['name' => 'laravel/framework', 'version' => 'v12.3.0'],
            ]], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR))
            ->write('vendor/acme/indexed/src/IndexedServiceProvider.php', "<?php\n\nnamespace Acme\\Indexed;\n\nclass IndexedServiceProvider\n{\n}\n");
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $issues = self::problems($service);

        $lines = array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' @' . $i->path . ':' . $i->line, $issues);
        sort($lines);
        self::assertSame([
            'package_routes_not_read acme/blog @composer.lock:4',
            'route_action_unresolved App\Http\Controllers\MissingController @routes/web.php:10',
            'route_action_unresolved routes/web.php:9 @routes/web.php:9',
            'route_file_inferred routes/web.php:16 @routes/web.php:16',
            'route_file_not_loaded routes/gone.php @routes/web.php:13',
            'route_file_not_loaded routes/orphan.php @routes/orphan.php:3',
            'route_file_not_loaded routes/web.php:12 @routes/web.php:12',
            'route_macro Route::auth() @routes/web.php:11',
            'route_middleware_dynamic app/Http/Controllers/ExportController.php:8 @app/Http/Controllers/ExportController.php:8',
            'route_middleware_dynamic routes/web.php:8 @routes/web.php:8',
            'route_uri_dynamic routes/web.php:6 @routes/web.php:6',
            'route_uri_dynamic routes/web.php:7 @routes/web.php:7',
        ], $lines, 'the resource with a computed name is one issue; acme/quiet is not discovered, acme/indexed is indexed, acme/plain has no providers');

        $byCode = [];
        foreach ($issues as $issue) {
            $byCode[$issue->code . ' ' . $issue->subject] = $issue->message;
        }
        self::assertSame('Route::auth() at routes/web.php:11 is not a router method (a macro, or a package\'s); the routes it registers are not read.', $byCode['route_macro Route::auth()']);
        self::assertStringContainsString('Acme\Blog\BlogServiceProvider', $byCode['package_routes_not_read acme/blog']);
        self::assertSame("The action of the route GET|HEAD /action at routes/web.php:9 can't be read statically; it has no middleware of its own either, so it has no entry point (its groups' middleware is traced through their route_group entry points).", $byCode['route_action_unresolved routes/web.php:9'], 'only the web group\'s middleware');
        self::assertSame('The file of routes loaded at routes/web.php:16 has a computed path, read as routes/*.extra.php: the routes of routes/admin.extra.php are read, with inferred entry points.', $byCode['route_file_inferred routes/web.php:16']);

        $admin = array_values(array_filter($service->reader()->entryPoints($service->snapshotFor($service->resolve('HEAD')), 'route'), static fn(EntryPoint $e): bool => 'ep:route:GET:/admin' === $e->id));
        self::assertSame([Strength::Inferred], array_map(static fn(EntryPoint $e): Strength => $e->strength, $admin), 'its file may not be the one loaded');
    }

    public function testACleanApplicationHasNoIssues(): void
    {
        $repo = LaravelSkeleton::modern();
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));

        self::assertSame([], self::problems($service));
    }

    /**
     * The issues that are not hints for testers (HintDerivation).
     *
     * @return list<Issue>
     */
    private static function problems(IndexService $service): array
    {
        return array_values(array_filter($service->reader()->issues($service->snapshotFor($service->resolve('HEAD'))), static fn(Issue $i): bool => !\in_array($i->code, HintDerivation::CODES, true)));
    }
}
