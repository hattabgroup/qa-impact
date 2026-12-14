<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter\Laravel;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Derivation\BaselineRoute;
use QaImpact\Adapter\Laravel\Derivation\Inflector;
use QaImpact\Adapter\Laravel\Derivation\Route;
use QaImpact\Adapter\Laravel\Derivation\RouteDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteListComparison;
use QaImpact\Adapter\Laravel\Derivation\RouteMiddleware;
use QaImpact\Adapter\Laravel\Derivation\RouteTable;
use QaImpact\Adapter\Laravel\Extractor\LaravelPhpExtractor;

/**
 * Routes derived from the facts LaravelPhpExtractor reads from PHP files given here.
 */
final class RouteDerivationTest extends TestCase
{
    private const string MODERN_APP = <<<'PHP'
        <?php
        use Illuminate\Foundation\Application;
        use Illuminate\Foundation\Configuration\Middleware;

        return Application::configure(basePath: dirname(__DIR__))
            ->withRouting(
                web: __DIR__.'/../routes/web.php',
                api: __DIR__.'/../routes/api.php',
                commands: __DIR__.'/../routes/console.php',
                health: '/up',
            )
            ->withMiddleware(function (Middleware $middleware): void {
                $middleware->alias(['admin' => \App\Http\Middleware\EnsureAdmin::class]);
            })
            ->create();
        PHP;

    public function testAModernApplication(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\DashboardController;
                use Illuminate\Support\Facades\Route;

                Route::get('/', fn () => view('welcome'))->name('home');
                Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
                    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');
                });
                PHP,
            'routes/api.php' => "<?php\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/user', fn () => 1)->middleware('auth:sanctum');\n",
            'routes/console.php' => "<?php\nuse Illuminate\\Support\\Facades\\Artisan;\n\nArtisan::command('about', fn () => 1);\n",
        ]);

        self::assertSame([
            'GET|HEAD up  Closure',
            'GET|HEAD api/user  Closure',
            'GET|HEAD / home Closure',
            'GET|HEAD admin/dashboard admin.dashboard App\Http\Controllers\DashboardController@show',
        ], self::lines($table));
        $dashboard = $table->routes[3];
        self::assertSame([
            'Illuminate\Cookie\Middleware\EncryptCookies',
            'Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse',
            'Illuminate\Session\Middleware\StartSession',
            'Illuminate\View\Middleware\ShareErrorsFromSession',
            'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
            'Illuminate\Routing\Middleware\SubstituteBindings',
            'Illuminate\Auth\Middleware\Authenticate',
            'App\Http\Middleware\EnsureAdmin',
        ], array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $dashboard->middleware));
        self::assertSame(['web', 'web', 'web', 'web', 'web', 'web', null, null], array_map(static fn(RouteMiddleware $m): ?string => $m->group, $dashboard->middleware));
        self::assertSame([['path' => 'bootstrap/app.php', 'line' => 7]], $dashboard->loadedBy);
        self::assertSame(['Illuminate\Routing\Middleware\SubstituteBindings', 'Illuminate\Auth\Middleware\Authenticate:sanctum'], array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $table->routes[1]->middleware));
        self::assertSame([], $table->routes[0]->middleware, 'the health route is in no group');
        self::assertSame([], $table->unloaded, 'routes/console.php declares no HTTP route');
    }

    public function testTheFrameworkDefaultsFollowTheMajor(): void
    {
        $files = ['bootstrap/app.php' => self::MODERN_APP, 'routes/web.php' => "<?php\nRoute::get('/', fn () => 1);\n"];
        $csrf = static fn(?int $major): array => array_values(array_filter(
            array_map(static fn(RouteMiddleware $m): string => $m->resolved(), self::derive($files, $major)->routes[1]->middleware),
            static fn(string $class): bool => str_contains($class, 'Csrf') || str_contains($class, 'Forgery'),
        ));

        self::assertSame(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'], $csrf(11));
        self::assertSame(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'], $csrf(12));
        self::assertSame(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery'], $csrf(13));
        self::assertNotContains('Illuminate\Http\Middleware\ValidatePathEncoding', self::derive($files, 11)->middleware->global);
        self::assertSame('Illuminate\Http\Middleware\ValidatePathEncoding', self::derive($files, 12)->middleware->global[0]);
    }

    public function testLaravel13AddsQueryAndAHealthCheckClass(): void
    {
        $files = ['bootstrap/app.php' => self::MODERN_APP, 'routes/web.php' => <<<'PHP'
            <?php
            Route::any('/any', fn () => 1);
            Route::redirect('/old', '/new');
            Route::permanentRedirect('/older', '/new');
            Route::query('/search', fn () => 1);
            Route::get('/', fn () => 1);
            PHP];
        $twelve = self::lines(self::derive($files, 12));
        $thirteen = self::lines(self::derive($files, 13));

        $all = 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS';
        self::assertContains("{$all} any  Closure", $twelve);
        self::assertContains("{$all}|QUERY any  Closure", $thirteen);
        self::assertContains("{$all}|QUERY old  Illuminate\\Routing\\RedirectController", $thirteen);
        self::assertContains("{$all}|QUERY older  Illuminate\\Routing\\RedirectController", $thirteen);
        self::assertContains('QUERY search  Closure', $thirteen);
        self::assertContains('GET|HEAD /  Closure', $thirteen, 'other verbs are unchanged');
        self::assertContains('GET|HEAD up  Closure', $twelve);
        self::assertContains('GET|HEAD up  Illuminate\\Foundation\\Http\\HealthCheck', $thirteen);
    }

    public function testWithMiddlewareChangesTheDefaults(): void
    {
        $middleware = self::derive(['bootstrap/app.php' => <<<'PHP'
            <?php
            return Application::configure(basePath: dirname(__DIR__))
                ->withMiddleware(function (Middleware $middleware): void {
                    $middleware->prepend(\App\Http\Middleware\First::class);
                    $middleware->remove(\Illuminate\Http\Middleware\ValidatePostSize::class);
                    $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustProxies::class);
                    $middleware->web(append: [\App\Http\Middleware\Locale::class], remove: [\Illuminate\Session\Middleware\StartSession::class]);
                    $middleware->statefulApi();
                    $middleware->group('partner', ['throttle:60,1', \App\Http\Middleware\Partner::class]);
                    $middleware->alias(['partner.key' => \App\Http\Middleware\PartnerKey::class]);
                })
                ->create();
            PHP], 12)->middleware;

        self::assertSame('App\Http\Middleware\First', $middleware->global[0]);
        self::assertContains('App\Http\Middleware\TrustProxies', $middleware->global);
        self::assertNotContains('Illuminate\Http\Middleware\TrustProxies', $middleware->global);
        self::assertNotContains('Illuminate\Http\Middleware\ValidatePostSize', $middleware->global);
        self::assertNotContains('Illuminate\Session\Middleware\StartSession', $middleware->groups['web']);
        self::assertSame('App\Http\Middleware\Locale', $middleware->groups['web'][\count($middleware->groups['web']) - 1]);
        self::assertSame(['Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful', 'Illuminate\Routing\Middleware\SubstituteBindings'], $middleware->groups['api']);
        self::assertSame(['Illuminate\Routing\Middleware\ThrottleRequests:60,1', 'App\Http\Middleware\Partner'], array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $middleware->group('partner')));
        self::assertSame('App\Http\Middleware\PartnerKey', $middleware->aliases['partner.key']);
        self::assertSame('Illuminate\Auth\Middleware\Authenticate', $middleware->aliases['auth'], 'the default aliases stay');
    }

    public function testAClassicApplication(): void
    {
        $table = self::derive([
            'app/Http/Kernel.php' => <<<'PHP'
                <?php
                namespace App\Http;

                class Kernel extends \Illuminate\Foundation\Http\Kernel
                {
                    protected $middleware = [\Illuminate\Http\Middleware\HandleCors::class];
                    protected $middlewareGroups = [
                        'web' => [\Illuminate\Session\Middleware\StartSession::class],
                        'api' => ['throttle:api'],
                    ];
                    protected $routeMiddleware = [
                        'auth' => \App\Http\Middleware\Authenticate::class,
                        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
                    ];
                }
                PHP,
            'app/Providers/RouteServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;

                use Illuminate\Support\Facades\Route;

                class RouteServiceProvider extends \Illuminate\Foundation\Support\Providers\RouteServiceProvider
                {
                    public function boot(): void
                    {
                        $this->routes(function () {
                            Route::prefix('api')->middleware('api')->group(base_path('routes/api.php'));
                            Route::middleware('web')->namespace('App\Http\Controllers')->group(base_path('routes/web.php'));
                        });
                    }
                }
                PHP,
            'routes/web.php' => "<?php\nRoute::get('/home', 'HomeController@index')->middleware('auth');\nRoute::get('/legacy', '\\Legacy\\Page@show');\n",
            'routes/api.php' => "<?php\nRoute::get('/ping', fn () => 'pong');\n",
            'app/Http/Middleware/Authenticate.php' => "<?php\nnamespace App\\Http\\Middleware;\nclass Authenticate {}\n",
        ], 10);

        self::assertSame([
            'GET|HEAD api/ping  Closure',
            'GET|HEAD home  App\Http\Controllers\HomeController@index',
            'GET|HEAD legacy  Legacy\Page@show',
        ], self::lines($table));
        self::assertSame(['Illuminate\Routing\Middleware\ThrottleRequests:api'], array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $table->routes[0]->middleware));
        self::assertSame(['Illuminate\Session\Middleware\StartSession', 'App\Http\Middleware\Authenticate'], array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $table->routes[1]->middleware));
        self::assertSame(['Illuminate\Http\Middleware\HandleCors'], $table->middleware->global, 'the Kernel replaces the defaults');
        self::assertArrayNotHasKey('verified', $table->middleware->aliases);
    }

    public function testResources(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\PhotoController;
                use App\Http\Controllers\CommentController;
                use App\Http\Controllers\ProfileController;
                use App\Http\Controllers\CategoryController;

                Route::resource('photos', PhotoController::class)->except(['create', 'edit', 'destroy']);
                Route::resource('photos.comments', CommentController::class)->only(['index', 'show'])->shallow();
                Route::singleton('profile', ProfileController::class);
                Route::apiSingleton('photos.thumbnail', PhotoController::class)->creatable();
                Route::apiResource('admin/blog-categories', CategoryController::class)->only('show')->names(['show' => 'categories.view']);
                Route::resource('people', PhotoController::class)->only('show')->parameters(['people' => 'member']);
                PHP,
        ]);

        self::assertSame([
            'GET|HEAD photos photos.index App\Http\Controllers\PhotoController@index',
            'POST photos photos.store App\Http\Controllers\PhotoController@store',
            'GET|HEAD photos/{photo} photos.show App\Http\Controllers\PhotoController@show',
            'PUT|PATCH photos/{photo} photos.update App\Http\Controllers\PhotoController@update',
            'GET|HEAD photos/{photo}/comments photos.comments.index App\Http\Controllers\CommentController@index',
            'GET|HEAD comments/{comment} comments.show App\Http\Controllers\CommentController@show',
            'GET|HEAD profile profile.show App\Http\Controllers\ProfileController@show',
            'GET|HEAD profile/edit profile.edit App\Http\Controllers\ProfileController@edit',
            'PUT|PATCH profile profile.update App\Http\Controllers\ProfileController@update',
            'POST photos/{photo}/thumbnail photos.thumbnail.store App\Http\Controllers\PhotoController@store',
            'GET|HEAD photos/{photo}/thumbnail photos.thumbnail.show App\Http\Controllers\PhotoController@show',
            'PUT|PATCH photos/{photo}/thumbnail photos.thumbnail.update App\Http\Controllers\PhotoController@update',
            'DELETE photos/{photo}/thumbnail photos.thumbnail.destroy App\Http\Controllers\PhotoController@destroy',
            'GET|HEAD admin/blog-categories/{blog_category} categories.view App\Http\Controllers\CategoryController@show',
            'GET|HEAD people/{member} people.show App\Http\Controllers\PhotoController@show',
        ], array_values(array_filter(self::lines($table), static fn(string $line): bool => !str_starts_with($line, 'GET|HEAD up '))));
    }

    public function testControllerMiddlewareAndExclusions(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\PostController;

                Route::middleware('auth')->group(function () {
                    Route::get('/posts', [PostController::class, 'index']);
                    Route::put('/posts/{post}', [PostController::class, 'update']);
                    Route::get('/posts/feed', [PostController::class, 'feed'])->withoutMiddleware(['auth', \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
                });
                PHP,
            'app/Http/Controllers/PostController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;

                use Illuminate\Routing\Attributes\Controllers\Authorize;
                use Illuminate\Routing\Controllers\HasMiddleware;
                use Illuminate\Routing\Controllers\Middleware;

                class PostController implements HasMiddleware
                {
                    public static function middleware(): array
                    {
                        return ['verified', new Middleware('log', except: ['index'])];
                    }

                    #[Authorize('update', 'post')]
                    public function update() {}
                }
                PHP,
        ], 12);

        $routeMiddleware = static fn(Route $route): array => array_map(static fn(RouteMiddleware $m): string => $m->name . '/' . $m->source, array_values(array_filter($route->middleware, static fn(RouteMiddleware $m): bool => null === $m->group)));
        self::assertSame(['auth/route', 'verified/controller'], $routeMiddleware($table->routes[1]));
        self::assertSame(['auth/route', 'verified/controller', 'log/controller', 'can:update,post/controller'], $routeMiddleware($table->routes[2]));
        self::assertSame(['verified/controller', 'log/controller'], $routeMiddleware($table->routes[3]), 'withoutMiddleware removes auth');
        self::assertNotContains('Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', array_map(static fn(RouteMiddleware $m): ?string => $m->class, $table->routes[3]->middleware));
        $log = array_values(array_filter($table->routes[2]->middleware, static fn(RouteMiddleware $m): bool => 'log' === $m->name))[0];
        self::assertNull($log->class, 'an alias nothing defines');
        $can = array_values(array_filter($table->routes[2]->middleware, static fn(RouteMiddleware $m): bool => str_starts_with($m->name, 'can:')))[0];
        self::assertSame(['Illuminate\Auth\Middleware\Authorize', 'update,post'], [$can->class, $can->parameters]);
    }

    public function testComputedControllerMiddlewareFlagsItsRoutes(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ExportController;

                Route::get('/exports', [ExportController::class, 'index']);
                Route::get('/exports/{id}', [ExportController::class, 'show']);
                PHP,
            'app/Http/Controllers/ExportController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;

                class ExportController extends Controller
                {
                    public function __construct()
                    {
                        $this->middleware(Permission::Export->middleware(), ['except' => ['index']]);
                        $this->middleware(function ($request, $next) { return $next($request); });
                    }
                }
                PHP,
        ], 12);

        self::assertSame([[], ['controller_middleware_dynamic']], [$table->routes[1]->flags, $table->routes[2]->flags]);
        self::assertSame(['web', 'Closure'], RouteListComparison::middleware($table->routes[2], false), 'the closure is listed as route:list does');
    }

    public function testTheComparisonAcceptsMiddlewareTheBaselineRepeatsFromAGroup(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => str_replace('$middleware->alias(', '$middleware->api(append: [\'throttle:api\']); $middleware->alias(', self::MODERN_APP),
            'routes/api.php' => "<?php\nRoute::middleware('throttle:api')->get('/articles', fn () => 1);\n",
        ], 12);
        $route = array_values(array_filter($table->routes, static fn(Route $r): bool => 'api/articles' === $r->uri))[0];
        $baseline = static fn(array $middleware): BaselineRoute => new BaselineRoute(['GET', 'HEAD'], 'api/articles', null, null, 'Closure', array_values($middleware), null);
        $differences = static fn(array $middleware): int => \count(RouteListComparison::compare([$route], [$baseline($middleware)], static fn(array $c): array => [])->differences);

        self::assertSame(0, $differences(['api', 'Illuminate\Routing\Middleware\ThrottleRequests:api']));
        self::assertSame(0, $differences(['api']));
        self::assertSame(1, $differences(['api', 'auth']), 'middleware no group holds is a difference');
    }

    public function testFollowsRequiredFilesAndReportsWhatItCannotLoad(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => <<<'PHP'
                <?php
                Route::get('/a', fn () => 1);
                Route::middleware('auth')->prefix('account')->name('account.')->group(function () {
                    require __DIR__.'/account.php';
                });
                Route::group(['prefix' => 'x'], $file);
                Route::group([], base_path('routes/missing.php'));
                Route::get('/a', fn () => 2)->name('a.again');
                PHP,
            'routes/account.php' => "<?php\nRoute::get('/settings', fn () => 1)->name('settings');\nrequire __DIR__.'/web.php';\n",
            'routes/orphan.php' => "<?php\nRoute::get('/orphan', fn () => 1);\n",
            'routes/api.php' => "<?php\n",
        ]);

        self::assertSame([
            'GET|HEAD up  Closure',
            'GET|HEAD account/settings account.settings Closure',
            'GET|HEAD a a.again Closure',
        ], self::lines($table), 'the second /a replaces the first; the cycle back to web.php stops');
        self::assertSame([['path' => 'bootstrap/app.php', 'line' => 7], ['path' => 'routes/web.php', 'line' => 4]], $table->routes[1]->loadedBy);
        $settings = $table->routes[1]->middleware;
        self::assertSame(['web', 'auth'], [$settings[0]->group, $settings[\count($settings) - 1]->name], 'web from the loader, auth from the group around the require');
        self::assertSame([['path' => 'routes/orphan.php', 'line' => 2]], $table->unloaded);
        self::assertSame(['bootstrap/app.php', 'routes/account.php', 'routes/api.php', 'routes/web.php'], $table->loaded);
        self::assertSame([['path' => 'routes/web.php', 'line' => 6]], $table->dynamicLoaders);
        self::assertSame([['path' => 'routes/web.php', 'line' => 7, 'file' => 'routes/missing.php']], $table->missing);
    }

    public function testFlagsWhatCannotBeRead(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => self::MODERN_APP,
            'routes/web.php' => "<?php\nRoute::get(\$uri, fn () => 1);\nRoute::prefix(\$tenant)->group(function () { Route::get('/a', 'Ctl@m'); });\nRoute::resource('things', \$controller)->only(\$only);\n",
        ]);

        $routes = array_values(array_filter($table->routes, static fn(Route $r): bool => 'up' !== $r->uri));
        self::assertSame([['uri_dynamic'], ['uri_dynamic']], [$routes[0]->flags, $routes[1]->flags]);
        self::assertSame(['', ''], [$routes[0]->uri, $routes[1]->uri]);
        self::assertCount(7, \array_slice($routes, 2), 'unreadable only: every resource route');
        self::assertSame(['action_dynamic', 'options_dynamic'], $routes[2]->flags);
        self::assertSame('unresolved', $routes[2]->action->type);
    }

    public function testComputedRouteFilesAndLoopsOverLiteralArrays(): void
    {
        $table = self::derive([
            'bootstrap/app.php' => <<<'PHP'
                <?php
                use App\Providers\RouteServiceProvider;
                use Illuminate\Foundation\Application;
                use Illuminate\Support\Facades\Route;

                return Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(
                        using: function (): void {
                            RouteServiceProvider::loadRoutes('web');
                            Route::middleware('api')->group(base_path('routes/rest.php'));
                        },
                        web: __DIR__.'/../routes/web.php',
                        health: '/up',
                    )
                    ->create();
                PHP,
            'app/Providers/RouteServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;

                use Illuminate\Support\Facades\Route;

                class RouteServiceProvider extends \Illuminate\Foundation\Support\Providers\RouteServiceProvider
                {
                    public static function loadRoutes(string $type): void
                    {
                        Route::group([], base_path(sprintf('routes/%s.base.php', $type)));
                        Route::prefix('admin')->group(base_path('routes/admin.base.php'));
                        Route::group([], $versioned);
                        Route::group([], base_path("routes/{$type}.missing.php"));
                    }
                }
                PHP,
            'routes/web.php' => "<?php\nRoute::get('/ignored', fn () => 1);\n",
            'routes/web.base.php' => "<?php\nRoute::middleware('web')->get('/home', fn () => 1);\n",
            'routes/api.base.php' => "<?php\nRoute::get('/api/me', fn () => 1);\n",
            'routes/admin.base.php' => "<?php\nRoute::get('/users', fn () => 1);\n",
            'routes/rest.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\AlbumController;
                use App\Http\Controllers\PingController;

                $endpoints = ['ping' => PingController::class, 'getAlbum' => AlbumController::class];

                Route::prefix('rest')->group(static function () use ($endpoints): void {
                    foreach ($endpoints as $endpoint => $controller) {
                        Route::match(['get', 'post'], "{$endpoint}{format?}", $controller)->name("rest.{$endpoint}");
                    }
                });
                foreach (['a', 'b'] as $letter) {
                    Route::get('letters/' . $letter, [PingController::class, $letter]);
                }
                foreach ($computed as $uri) {
                    Route::get($uri, fn () => 1);
                }
                PHP,
        ]);

        self::assertSame([
            'GET|HEAD admin/users  Closure',
            'GET|HEAD api/me  Closure',
            'GET|POST|HEAD rest/ping{format?} rest.ping App\Http\Controllers\PingController',
            'GET|POST|HEAD rest/getAlbum{format?} rest.getAlbum App\Http\Controllers\AlbumController',
            'GET|HEAD letters/a  App\Http\Controllers\PingController@a',
            'GET|HEAD letters/b  App\Http\Controllers\PingController@b',
            'GET|HEAD   Closure',
            'GET|HEAD home  Closure',
        ], self::lines($table), 'using without then: web and health are ignored; a named file is not one of the glob\'s');
        self::assertSame([[], ['file_inferred'], ['file_inferred']], array_map(static fn(Route $r): array => $r->flags, [$table->routes[0], $table->routes[1], $table->routes[7]]));
        self::assertSame([['path' => 'app/Providers/RouteServiceProvider.php', 'line' => 10, 'pattern' => 'routes/*.base.php', 'files' => ['routes/api.base.php', 'routes/web.base.php']]], $table->inferredLoaders);
        self::assertSame([['path' => 'app/Providers/RouteServiceProvider.php', 'line' => 12], ['path' => 'app/Providers/RouteServiceProvider.php', 'line' => 13]], $table->dynamicLoaders, 'a variable, and a glob no file matches');
        self::assertSame(['uri_dynamic'], $table->routes[6]->flags, 'a loop over a computed array');
        self::assertSame(['web'], array_values(array_unique(array_map(static fn(RouteMiddleware $m): ?string => $m->group, $table->routes[7]->middleware))), 'the file\'s own middleware');
    }

    public function testPathPatterns(): void
    {
        $pattern = static function (string $code, string $file = 'app/Providers/X.php'): ?string {
            $expr = (new \PhpParser\ParserFactory())->createForHostVersion()->parse('<?php ' . $code . ';')[0] ?? null;

            return \QaImpact\Adapter\Laravel\Extractor\Values::pathPattern($expr instanceof \PhpParser\Node\Stmt\Expression ? $expr->expr : null, $file);
        };

        self::assertSame('routes/*.base.php', $pattern("base_path(sprintf('routes/%s.base.php', \$type))"));
        self::assertSame('routes/*-*.php', $pattern("base_path(sprintf('routes/%1\$s-%02d.php', \$a, \$b))"));
        self::assertSame('routes/*.php', $pattern('base_path("routes/{$type}.php")'));
        self::assertSame('routes/v*.php', $pattern("__DIR__ . '/v' . \$version . '.php'", 'routes/web.php'));
        self::assertNull($pattern("base_path('routes/' . \$dir . '/../api/' . \$name . '.php')"), '.. out of a computed part');
        self::assertNull($pattern("base_path('routes/web.php')"), 'literal');
        self::assertNull($pattern('base_path($file)'), 'no file name');
        self::assertNull($pattern("base_path(\$dir . '/web.php')"), 'a computed directory');
        self::assertNull($pattern("base_path('routes/' . \$dir . '/web.php')"), 'a computed directory');
        self::assertNull($pattern('$file'), 'not anchored in the repository');
    }

    public function testInflector(): void
    {
        $cases = ['photos' => 'photo', 'categories' => 'category', 'addresses' => 'address', 'statuses' => 'status', 'people' => 'person',
            'blog-posts' => 'blog-post', 'boxes' => 'box', 'drives' => 'drive', 'wolves' => 'wolf', 'knives' => 'knife', 'news' => 'news',
            'analyses' => 'analysis', 'heroes' => 'hero', 'quizzes' => 'quiz', 'profile' => 'profile', 'matrices' => 'matrix', 'archives' => 'archive'];
        foreach ($cases as $plural => $singular) {
            self::assertSame($singular, Inflector::singular($plural), $plural);
        }
    }

    /**
     * @param array<string, string> $files path → PHP code
     */
    private static function derive(array $files, ?int $major = 12): RouteTable
    {
        ksort($files);
        $facts = [];
        foreach ($files as $path => $code) {
            foreach ((new LaravelPhpExtractor())->extract($code, 'c0ffee', $path)->config as $fact) {
                $facts[] = ['path' => $path, 'fact' => $fact];
            }
        }

        return RouteDerivation::fromFacts($facts, $major, array_fill_keys(array_keys($files), true));
    }

    /**
     * @return list<string> "METHODS uri name action" per route
     */
    private static function lines(RouteTable $table): array
    {
        return array_map(static fn(Route $r): string => $r->methodList() . ' ' . $r->uri . ' ' . $r->name . ' ' . $r->action->display(), $table->routes);
    }
}
