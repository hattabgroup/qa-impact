<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter\Laravel;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Extractor\LaravelPhpExtractor;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

final class LaravelPhpExtractorTest extends TestCase
{
    public function testReadsRoutesWithTheAttributesOfTheirGroups(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            use App\Http\Controllers\UserController;
            use Illuminate\Support\Facades\Route;

            Route::get('/', fn () => view('welcome'));
            Route::middleware(['auth', 'verified'])->prefix('/admin/')->name('admin.')->group(function () {
                Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show')->middleware('can:view,user');
                Route::prefix('reports')->group(function () {
                    Route::get('/', [UserController::class, 'reports'])->name('reports')->withoutMiddleware('verified');
                });
                Route::delete('/users/{user}', [UserController::class, 'destroy'])->can('delete', 'user');
            });
            Route::domain('{account}.example.com')->group(function () {
                Route::put('settings', [UserController::class, 'update']);
            });
            PHP);

        self::assertSame([
            ['get', '', '/', []],
            ['get', 'admin.users.show', 'admin/users/{user}', ['auth', 'verified', 'can:view,user']],
            ['get', 'admin.reports', 'admin/reports', ['auth', 'verified']],
            ['delete', 'admin.', 'admin/users/{user}', ['auth', 'verified', 'can:delete,user']],
            ['put', '', 'settings', []],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data['middleware']], self::ofType($facts, LaravelFacts::ROUTE)));
        $routes = self::ofType($facts, LaravelFacts::ROUTE);
        self::assertSame(['type' => 'closure', 'symbol' => "closure:routes/web.php@get('/')", 'parameters' => []], $routes[0]->data['action']);
        self::assertSame(['GET', 'HEAD'], $routes[0]->data['methods']);
        self::assertSame(['verified'], $routes[2]->data['without_middleware']);
        self::assertSame('{account}.example.com', $routes[4]->data['domain']);
        self::assertSame(7, $routes[1]->line, 'the line of the verb');
    }

    public function testReadsEachFormOfAction(): void
    {
        $routes = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Routes;

            use App\Http\Controllers\UserController;
            use App\Http\Controllers\ShowDashboard;
            use Illuminate\Support\Facades\Route;

            Route::get('a', [UserController::class, 'index']);
            Route::get('b', ShowDashboard::class);
            Route::get('c', 'App\Http\Controllers\UserController@edit');
            Route::get('d', function () {});
            Route::controller(UserController::class)->group(function () {
                Route::get('e', 'store');
            });
            Route::get('f', ['uses' => 'App\Http\Controllers\UserController@list', 'as' => 'users', 'middleware' => ['auth']]);
            Route::namespace('App\Http\Controllers')->group(function () {
                Route::get('g', 'UserController@old');
            });
            Route::namespace($this->namespace)->group(function () {
                Route::get('h', 'UserController@older');
            });
            Route::get('i', $action);
            $show = static fn () => app()->call(UserController::class);
            Route::get('j', $show);
            $show = 'not a closure';
            Route::get('k', $show);
            PHP), LaravelFacts::ROUTE);

        $actions = array_map(static fn(ConfigFact $f): array => $f->data['action'], $routes);
        $controller = 'App\Http\Controllers\UserController';
        self::assertSame([
            ['type' => 'controller', 'class' => $controller, 'method' => 'index'],
            ['type' => 'invokable', 'class' => 'App\Http\Controllers\ShowDashboard'],
            ['type' => 'controller', 'class' => $controller, 'method' => 'edit', 'relative' => 'true'],
            ['type' => 'closure', 'symbol' => "closure:routes/web.php@get('d')", 'parameters' => []],
            ['type' => 'controller', 'class' => $controller, 'method' => 'store'],
            ['type' => 'controller', 'class' => $controller, 'method' => 'list', 'relative' => 'true'],
            ['type' => 'controller', 'class' => $controller, 'method' => 'old', 'relative' => 'true'],
            ['type' => 'unresolved'],
            ['type' => 'unresolved'],
            ['type' => 'closure', 'symbol' => 'closure:routes/web.php@$show', 'parameters' => []],
            ['type' => 'unresolved'],
        ], $actions, 'a closure held in a variable is the action, until the variable is assigned something else');
        self::assertSame('users', $routes[5]->name, 'the name of an action array');
        self::assertSame(['auth'], $routes[5]->data['middleware']);
    }

    public function testReadsTheMethodsOfEachRegistration(): void
    {
        $routes = self::ofType(self::extract(<<<'PHP'
            <?php
            use Illuminate\Support\Facades\Route;

            Route::match(['get', 'post'], '/search', fn () => 1);
            Route::any('/hook', fn () => 1);
            Route::view('/about', 'pages.about');
            Route::redirect('/here', '/there');
            Route::permanentRedirect('/old', '/new');
            Route::fallback(fn () => 1);
            Route::options('/x', fn () => 1);
            Route::livewire('/posts/create', 'pages::post.create');
            Route::livewire('/counter', App\Livewire\Counter::class);
            Route::inertia('/team', 'About/Team', ['members' => 3]);
            PHP), LaravelFacts::ROUTE);

        self::assertSame([
            ['match', 'search', 'GET|POST|HEAD'],
            ['any', 'hook', 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS'],
            ['view', 'about', 'GET|HEAD'],
            ['redirect', 'here', 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS'],
            ['permanentRedirect', 'old', 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS'],
            ['fallback', '{fallbackPlaceholder}', 'GET|HEAD'],
            ['options', 'x', 'OPTIONS'],
            ['livewire', 'posts/create', 'GET|HEAD'],
            ['livewire', 'counter', 'GET|HEAD'],
            ['inertia', 'team', 'GET|HEAD'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, implode('|', $f->data['methods'])], $routes));
        self::assertSame(['type' => 'view', 'view' => 'pages.about'], $routes[2]->data['action']);
        self::assertSame(['type' => 'redirect', 'to' => '/there'], $routes[3]->data['action']);
        self::assertSame(['type' => 'livewire', 'component' => 'pages::post.create'], $routes[7]->data['action']);
        self::assertSame(['type' => 'livewire', 'component' => 'App\Livewire\Counter'], $routes[8]->data['action']);
    }

    public function testReadsResourcesWithTheirOptions(): void
    {
        $resources = self::ofType(self::extract(<<<'PHP'
            <?php
            use App\Http\Controllers\PhotoController;
            use App\Http\Controllers\CommentController;
            use App\Http\Controllers\ProfileController;
            use Illuminate\Support\Facades\Route;

            Route::middleware('auth')->prefix('me')->name('me.')->group(function () {
                Route::resource('photos', PhotoController::class)->only(['index', 'show'])->names(['index' => 'gallery'])->middleware('verified');
            });
            Route::apiResources(['photos.comments' => CommentController::class], ['except' => ['destroy']]);
            Route::singleton('profile', ProfileController::class)->creatable()->parameter('profile', 'me');
            Route::resource('things', $controller);
            PHP), LaravelFacts::RESOURCE);

        self::assertSame([
            ['resource', 'photos', 'App\Http\Controllers\PhotoController', ['only' => ['index', 'show'], 'names' => ['index' => 'gallery']]],
            ['apiResource', 'photos.comments', 'App\Http\Controllers\CommentController', ['except' => ['destroy']]],
            ['singleton', 'profile', 'App\Http\Controllers\ProfileController', ['creatable' => true, 'parameters' => ['profile' => 'me']]],
            ['resource', 'things', '', []],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data['options']], $resources));
        self::assertSame(['me', 'me.', ['auth', 'verified']], [$resources[0]->data['prefix'], $resources[0]->data['name_prefix'], $resources[0]->data['middleware']]);
        self::assertTrue($resources[3]->data['action_dynamic'] ?? false);
    }

    public function testFlagsWhatCannotBeRead(): void
    {
        $routes = self::ofType(self::extract(<<<'PHP'
            <?php
            use Illuminate\Support\Facades\Route;

            Route::get($uri, fn () => 1);
            Route::prefix($tenant)->group(function () {
                Route::get('/home', fn () => 1);
            });
            Route::get('/a', fn () => 1)->name($name)->middleware($middleware);
            Route::match($methods, '/b', fn () => 1);
            PHP), LaravelFacts::ROUTE);

        self::assertSame([
            ['', ['uri_dynamic' => true]],
            ['', ['uri_dynamic' => true]],
            ['a', ['name_dynamic' => true, 'middleware_dynamic' => true]],
            ['b', ['methods_dynamic' => true]],
        ], array_map(static fn(ConfigFact $f): array => [$f->value, array_filter($f->data, static fn($v, $k): bool => str_ends_with($k, '_dynamic'), \ARRAY_FILTER_USE_BOTH)], $routes));
    }

    public function testReadsTheFilesOfRoutesAndHowTheyAreLoaded(): void
    {
        $modern = self::extract(<<<'PHP'
            <?php
            use Illuminate\Foundation\Application;
            use Illuminate\Support\Facades\Route;

            return Application::configure(basePath: dirname(__DIR__))
                ->withRouting(
                    web: [__DIR__.'/../routes/web.php', __DIR__.'/../routes/shop.php'],
                    api: __DIR__.'/../routes/api.php',
                    commands: __DIR__.'/../routes/console.php',
                    health: '/up',
                    apiPrefix: 'api/v1',
                    then: function () {
                        Route::middleware('web')->prefix('webhooks')->group(base_path('routes/webhooks.php'));
                    },
                )
                ->create();
            PHP, 'bootstrap/app.php');

        self::assertSame([
            ['routes/web.php', 'web', 'with_routing', ['web'], ''],
            ['routes/shop.php', 'web', 'with_routing', ['web'], ''],
            ['routes/api.php', 'api', 'with_routing', ['api'], 'api/v1'],
            ['routes/console.php', 'commands', 'with_routing', [], ''],
            ['routes/webhooks.php', '', 'group', ['web'], 'webhooks'],
        ], self::files($modern));
        $health = self::ofType($modern, LaravelFacts::ROUTE);
        self::assertSame([['health', 'up', ['type' => 'health']]], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->data['action']], $health));

        $provider = self::extract(<<<'PHP'
            <?php
            namespace App\Providers;

            use Illuminate\Support\Facades\Route;

            class RouteServiceProvider extends \Illuminate\Foundation\Support\Providers\RouteServiceProvider
            {
                public function boot(): void
                {
                    $this->routes(function () {
                        Route::middleware('api')->prefix('api')->group(base_path('routes/api.php'));
                        Route::group(['middleware' => 'web', 'as' => 'web.'], base_path('routes/web.php'));
                    });
                    $this->loadRoutesFrom(__DIR__.'/../../routes/extra.php');
                    Route::group(['middleware' => 'web'], $file);
                }
            }
            PHP, 'app/Providers/RouteServiceProvider.php');

        self::assertSame([
            ['routes/api.php', '', 'group', ['api'], 'api'],
            ['routes/web.php', '', 'group', ['web'], ''],
            ['routes/extra.php', '', 'load_routes_from', [], ''],
            ['', '', 'group', ['web'], ''],
        ], self::files($provider));
        $files = self::ofType($provider, LaravelFacts::ROUTE_FILE);
        self::assertSame('web.', $files[1]->data['name_prefix']);
        self::assertSame('App\Providers\RouteServiceProvider', $files[0]->data['class']);
        self::assertTrue($files[3]->data['path_dynamic'] ?? false);

        $package = self::extract("<?php\nclass P extends \\Illuminate\\Support\\ServiceProvider {\n    public function boot() { \$this->loadRoutesFrom(__DIR__.'/../routes/web.php'); }\n}\n", 'vendor/acme/blog/src/P.php');
        self::assertSame([['vendor/acme/blog/routes/web.php', '', 'load_routes_from', [], '']], self::files($package));
    }

    public function testReadsRequiredFilesOnlyInRouteFiles(): void
    {
        $web = self::extract(<<<'PHP'
            <?php
            use Illuminate\Support\Facades\Route;

            Route::get('/', fn () => 1);
            require __DIR__.'/auth.php';
            Route::middleware('auth')->group(function () {
                require base_path('routes/account.php');
            });
            PHP);
        self::assertSame([
            ['routes/auth.php', '', 'require', [], ''],
            ['routes/account.php', '', 'require', ['auth'], ''],
        ], self::files($web));

        $index = self::extract("<?php\nrequire __DIR__.'/../vendor/autoload.php';\n\$app = require_once __DIR__.'/../bootstrap/app.php';\n\$router = \$app->make('router');\n", 'public/index.php');
        self::assertSame([], $index, 'no routes, so the requires are not route files');
    }

    public function testRecordsUnknownRouteCallsAndRouterMiddleware(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            use Illuminate\Support\Facades\Route;

            Route::auth();
            Route::bind('user', fn ($value) => $value);
            Route::aliasMiddleware('admin', \App\Http\Middleware\Admin::class);
            Route::pushMiddlewareToGroup('web', \App\Http\Middleware\Locale::class);
            if (Route::has('home')) {
            }
            PHP);

        self::assertSame([
            [LaravelFacts::ROUTE_MACRO, 'auth', '', ''],
            [LaravelFacts::MIDDLEWARE_ALIAS, 'admin', '', 'App\Http\Middleware\Admin'],
            [LaravelFacts::MIDDLEWARE, 'web', 'append', 'App\Http\Middleware\Locale'],
        ], array_map(static fn(ConfigFact $f): array => [$f->type, $f->subject, $f->name, $f->value], $facts));
    }

    public function testReadsTheMiddlewareOfAnHttpKernel(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Http;

            use Illuminate\Foundation\Http\Kernel as HttpKernel;

            class Kernel extends HttpKernel
            {
                protected $middleware = [
                    \Illuminate\Http\Middleware\HandleCors::class,
                    Middleware\TrimStrings::class,
                ];

                protected $middlewareGroups = [
                    'web' => [\Illuminate\Session\Middleware\StartSession::class],
                    'api' => ['throttle:api', \Illuminate\Routing\Middleware\SubstituteBindings::class],
                ];

                protected $routeMiddleware = [
                    'auth' => \App\Http\Middleware\Authenticate::class,
                ];
            }
            PHP, 'app/Http/Kernel.php');

        self::assertSame([
            [LaravelFacts::MIDDLEWARE, '', 'set', 'Illuminate\Http\Middleware\HandleCors', 0],
            [LaravelFacts::MIDDLEWARE, '', 'set', 'App\Http\Middleware\TrimStrings', 1],
            [LaravelFacts::MIDDLEWARE, 'web', 'set', 'Illuminate\Session\Middleware\StartSession', 0],
            [LaravelFacts::MIDDLEWARE, 'api', 'set', 'throttle:api', 0],
            [LaravelFacts::MIDDLEWARE, 'api', 'set', 'Illuminate\Routing\Middleware\SubstituteBindings', 1],
            [LaravelFacts::MIDDLEWARE_ALIAS, 'auth', '', 'App\Http\Middleware\Authenticate', null],
        ], array_map(static fn(ConfigFact $f): array => [$f->type, $f->subject, $f->name, $f->value, $f->data['index'] ?? null], $facts));
    }

    public function testReadsWithMiddleware(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            use Illuminate\Foundation\Application;
            use Illuminate\Foundation\Configuration\Middleware;

            return Application::configure(basePath: dirname(__DIR__))
                ->withMiddleware(function (Middleware $mw): void {
                    $mw->append(\App\Http\Middleware\Audit::class);
                    $mw->web(append: [\App\Http\Middleware\Locale::class], remove: ['csrf'], replace: [\Old::class => \New_::class]);
                    $mw->api(prepend: 'auth:sanctum');
                    $mw->alias(['admin' => \App\Http\Middleware\Admin::class]);
                    $mw->group('partner', [\App\Http\Middleware\Partner::class, 'throttle:60,1']);
                    $mw->appendToGroup('partner', \App\Http\Middleware\Signed::class);
                    $mw->statefulApi();
                    $mw->redirectGuestsTo('/login');
                })
                ->create();
            PHP, 'bootstrap/app.php');
        $facts = array_values(array_filter($facts, static fn(ConfigFact $f): bool => LaravelFacts::EVENT_DISCOVERY !== $f->type));

        self::assertSame([
            ['', 'append', 'App\Http\Middleware\Audit'],
            ['web', 'append', 'App\Http\Middleware\Locale'],
            ['web', 'remove', 'csrf'],
            ['web', 'replace', 'Old'],
            ['api', 'prepend', 'auth:sanctum'],
            ['admin', '', 'App\Http\Middleware\Admin'],
            ['partner', 'set', 'App\Http\Middleware\Partner'],
            ['partner', 'set', 'throttle:60,1'],
            ['partner', 'append', 'App\Http\Middleware\Signed'],
            ['api', 'prepend', 'Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value], $facts), 'Application::configure() also turns on event discovery');
        self::assertSame('New_', $facts[3]->data['with']);
    }

    public function testReadsTheMiddlewareControllersDeclare(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Http\Controllers;

            use Illuminate\Routing\Attributes\Controllers\Authorize;
            use Illuminate\Routing\Attributes\Controllers\Middleware;
            use Illuminate\Routing\Controllers\HasMiddleware;
            use Illuminate\Routing\Controllers\Middleware as RouteMiddleware;

            #[Middleware('auth')]
            class PostController implements HasMiddleware
            {
                public static function middleware(): array
                {
                    return ['verified', new RouteMiddleware('log', only: ['store']), new RouteMiddleware(\App\Http\Middleware\Audit::class, except: ['index'])];
                }

                #[Authorize('update', 'post')]
                public function update() {}
            }

            class LegacyController
            {
                public function __construct()
                {
                    $this->middleware('auth')->except(['index', 'show']);
                    $this->middleware(['throttle:10,1'])->only('store');
                    $this->middleware([\App\Http\Middleware\Audit::class, 'verified'], ['except' => ['index']]);
                    $this->middleware('signed', ['only' => 'download']);
                    $this->middleware(fn ($request, $next) => $next($request));
                    $this->middleware(Permission::Export->middleware());
                }
            }
            PHP, 'app/Http/Controllers/PostController.php');

        self::assertSame([
            ['App\Http\Controllers\PostController', '', 'auth', [], [], 'attribute'],
            ['App\Http\Controllers\PostController', '', 'verified', [], [], 'has_middleware'],
            ['App\Http\Controllers\PostController', '', 'log', ['store'], [], 'has_middleware'],
            ['App\Http\Controllers\PostController', '', 'App\Http\Middleware\Audit', [], ['index'], 'has_middleware'],
            ['App\Http\Controllers\PostController', 'update', 'can:update,post', [], [], 'attribute'],
            ['App\Http\Controllers\LegacyController', '', 'auth', [], ['index', 'show'], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', 'throttle:10,1', ['store'], [], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', 'App\Http\Middleware\Audit', [], ['index'], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', 'verified', [], ['index'], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', 'signed', ['download'], [], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', 'Closure', [], [], 'constructor'],
            ['App\Http\Controllers\LegacyController', '', '', [], [], 'constructor'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data['only'], $f->data['except'], $f->data['source']], $facts));
    }

    public function testReadsArtisanCommands(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Console\Commands;

            use Illuminate\Console\Command;
            use Illuminate\Support\Facades\Artisan;
            use Symfony\Component\Console\Attribute\AsCommand;

            #[AsCommand(name: 'ignored:name')]
            class SendInvoices extends Command
            {
                protected $signature = 'invoices:send
                    {customer? : Only this customer}
                    {--dry-run}';

                protected $name = 'ignored:too';
            }

            class Prune extends BaseCommand
            {
                protected static $name = 'static:ignored';

                protected $name = 'app:prune';
            }

            #[AsCommand('|hidden:task|alias')]
            abstract class Hidden extends Command
            {
            }

            class Computed extends Command
            {
                protected $signature = self::PREFIX . ':run';
            }

            Artisan::command('shop:about {--json}', function () {
                $this->info('A shop.');
            })->purpose('About the shop');
            Artisan::command($name, fn () => 1);
            PHP, 'app/Console/Commands/SendInvoices.php'), LaravelFacts::COMMAND);

        self::assertSame([
            ['App\Console\Commands\SendInvoices', 'invoices:send', 'signature', 'Illuminate\Console\Command', false, false],
            ['App\Console\Commands\Prune', 'app:prune', 'name', 'App\Console\Commands\BaseCommand', false, false],
            ['App\Console\Commands\Hidden', 'hidden:task', 'attribute', 'Illuminate\Console\Command', true, false],
            ['App\Console\Commands\Computed', '', 'signature', 'Illuminate\Console\Command', false, true],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->data['source'], $f->data['extends'] ?? null, $f->bool('abstract'), $f->bool('name_dynamic')], \array_slice($facts, 0, 4)));
        self::assertStringStartsWith("invoices:send\n", $facts[0]->value, 'the whole signature, for the definition');

        [$about, $computed] = \array_slice($facts, 4);
        self::assertSame(['shop:about', 'shop:about {--json}', 'closure'], [$about->name, $about->value, $about->data['source']]);
        self::assertStringStartsWith('closure:', $about->subject);
        self::assertSame(['', true], [$computed->name, $computed->bool('name_dynamic')]);
    }

    public function testReadsTheSchedule(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            use App\Console\Commands\SendInvoices;
            use Illuminate\Console\Scheduling\Schedule;
            use Illuminate\Foundation\Application;

            return Application::configure(basePath: dirname(__DIR__))
                ->withSchedule(function (Schedule $schedule) {
                    $schedule->command(SendInvoices::class, ['--force', '--limit' => 10])->dailyAt('08:00')->timezone(config('app.tz'));
                    $schedule->call('App\Support\Cleanup@run')->hourly();
                    $schedule->call([\App\Support\Cleanup::class, 'prune']);
                    $schedule->job(app(\App\Jobs\Heartbeat::class))->everyMinute();
                    $schedule->exec('node /srv/report.js')->daily();
                    $other = new Schedule();
                    $other->command('not:read');
                })
                ->create();

            class AppServiceProvider
            {
                public function boot(): void
                {
                    $this->callAfterResolving(Schedule::class, fn (Schedule $s) => $s->command('reports:sales')->weekly());
                    $schedule->command('not:typed');
                }
            }
            PHP, 'bootstrap/app.php'), LaravelFacts::SCHEDULE);

        self::assertSame([
            ['command', 'App\Console\Commands\SendInvoices', "dailyAt('08:00')->timezone(…)", "['--force', '--limit' => 10]", true, false],
            ['call', 'App\Support\Cleanup::run', 'hourly()', null, false, false],
            ['call', 'App\Support\Cleanup::prune', '', null, false, false],
            ['job', '', 'everyMinute()', null, false, true],
            ['exec', 'node /srv/report.js', 'daily()', null, false, false],
            ['command', 'reports:sales', 'weekly()', null, false, false],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data['parameters'] ?? null, $f->bool('class'), $f->bool('target_dynamic')], $facts), 'a Schedule that is not a typed parameter is not read');
    }

    public function testReadsContainerBindings(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Providers;

            use App\Contracts\Gateway;
            use App\Contracts\Mailer;
            use App\Contracts\Reports;
            use App\Services\StripeGateway;
            use Illuminate\Container\Container;
            use Illuminate\Support\Facades\App;
            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public $bindings = [Gateway::class => StripeGateway::class];
                public array $singletons = ['App\Contracts\Clock' => \App\Support\SystemClock::class, 'cache.alias' => \App\Support\Cache::class];

                public function register(): void
                {
                    $this->app->singleton(Mailer::class, fn ($app): \App\Services\SmtpMailer => $app->make(\App\Services\SmtpMailer::class));
                    $this->app->bind(Reports::class, function ($app) {
                        return new \App\Services\PdfReports($app['config']['reports']);
                    });
                    app()->scopedIf(\App\Contracts\Tenant::class, \App\Support\CurrentTenant::class);
                    App::bind(\App\Contracts\Search::class, fn () => config('search.fast') ? new \App\Search\Fast() : new \App\Search\Slow());
                    Container::getInstance()->bind(\App\Contracts\Queue::class, 'App\Support\SyncQueue');
                    $this->app->bind('reports', \App\Services\PdfReports::class);
                    $this->app->singleton(\App\Services\SmtpMailer::class);
                    $this->app->when([\App\Http\Controllers\PhotoController::class, \App\Jobs\Resize::class])->needs(\App\Contracts\Filesystem::class)->give(\App\Support\LocalDisk::class);
                    $this->app->when(\App\Jobs\Resize::class)->needs('$limit')->give(10);
                    $other->bind(\App\Contracts\Ignored::class, \App\Ignored::class);
                }
            }

            #[\Illuminate\Container\Attributes\Bind(\App\Payments\Live::class, environments: ['production'])]
            #[\Illuminate\Container\Attributes\Bind(\App\Payments\Fake::class)]
            #[\Illuminate\Container\Attributes\BindWhen(\App\Payments\Beta::class, fn () => true)]
            #[\Illuminate\Container\Attributes\Singleton]
            interface Payments
            {
            }
            PHP, 'app/Providers/AppServiceProvider.php'), LaravelFacts::BINDING);

        self::assertSame([
            ['App\Contracts\Gateway', 'bind', 'App\Services\StripeGateway', ['source' => 'property']],
            ['App\Contracts\Clock', 'singleton', 'App\Support\SystemClock', ['source' => 'property']],
            ['cache.alias', 'singleton', 'App\Support\Cache', ['source' => 'property', 'alias' => true]],
            ['App\Contracts\Mailer', 'singleton', 'App\Services\SmtpMailer', []],
            ['App\Contracts\Reports', 'bind', 'App\Services\PdfReports', []],
            ['App\Contracts\Tenant', 'scoped', 'App\Support\CurrentTenant', []],
            ['App\Contracts\Search', 'bind', '', []],
            ['App\Contracts\Queue', 'bind', 'App\Support\SyncQueue', []],
            ['reports', 'bind', 'App\Services\PdfReports', ['alias' => true]],
            ['App\Contracts\Filesystem', 'contextual', 'App\Support\LocalDisk', ['when' => ['App\Http\Controllers\PhotoController', 'App\Jobs\Resize']]],
            ['App\Providers\Payments', 'singleton', 'App\Payments\Live', ['source' => 'attribute', 'environments' => ['production']]],
            ['App\Providers\Payments', 'singleton', 'App\Payments\Fake', ['source' => 'attribute', 'environments' => ['*']]],
            ['App\Providers\Payments', 'singleton', 'App\Payments\Beta', ['source' => 'attribute', 'condition' => true]],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data], $facts), 'a class bound to itself, primitives and other variables are not read; string aliases are marked');
    }

    public function testReadsFacadeAccessors(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Facades;

            use App\Services\Gateway;
            use Illuminate\Support\Facades\Facade;

            class Payment extends Facade
            {
                protected static function getFacadeAccessor(): string
                {
                    return Gateway::class;
                }
            }

            class Pdf extends BaseFacade
            {
                protected static function getFacadeAccessor()
                {
                    return 'pdf';
                }
            }

            class Named extends Facade
            {
                protected static function getFacadeAccessor()
                {
                    return '\App\Services\Named';
                }
            }

            class Computed extends Facade
            {
                protected static function getFacadeAccessor()
                {
                    return config('facades.computed');
                }
            }

            class NotAFacade
            {
                protected static function getFacadeAccessor()
                {
                    return 'x';
                }
            }
            PHP, 'app/Facades/Payment.php'), LaravelFacts::FACADE);

        self::assertSame([
            ['App\Facades\Payment', 'Illuminate\Support\Facades\Facade', 'App\Services\Gateway', []],
            ['App\Facades\Pdf', 'App\Facades\BaseFacade', 'pdf', ['alias' => true]],
            ['App\Facades\Named', 'Illuminate\Support\Facades\Facade', 'App\Services\Named', []],
            ['App\Facades\Computed', 'Illuminate\Support\Facades\Facade', '', ['dynamic' => true]],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data], $facts), 'a class that extends nothing is not a facade');
    }

    public function testReadsDispatchedJobs(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Http\Controllers;

            use App\Jobs\CreateThread;
            use App\Jobs\Resize;
            use Illuminate\Support\Facades\Bus;
            use Illuminate\Support\Facades\Queue;

            class ThreadsController
            {
                public function store(): void
                {
                    $this->dispatchSync(CreateThread::fromRequest(request()));
                    dispatch(new Resize(1))->onQueue('images');
                    Bus::chain([new Resize(2), fn () => 1, new \App\Jobs\Notify()])->dispatch();
                    Queue::later(60, new Resize(3));
                    $this->dispatch('saved');
                    dispatch($this->job);
                }

                public static function make(): void
                {
                    dispatch_sync(new static());
                }
            }
            PHP, 'app/Http/Controllers/ThreadsController.php'), LaravelFacts::DISPATCH);

        self::assertSame([
            ['App\Http\Controllers\ThreadsController::store()', '$this->dispatchSync', 'App\Jobs\CreateThread', ['factory' => true]],
            ['App\Http\Controllers\ThreadsController::store()', 'dispatch', 'App\Jobs\Resize', []],
            ['App\Http\Controllers\ThreadsController::store()', 'Bus::chain', 'App\Jobs\Resize', []],
            ['App\Http\Controllers\ThreadsController::store()', 'Bus::chain', 'App\Jobs\Notify', []],
            ['App\Http\Controllers\ThreadsController::store()', 'Queue::later', 'App\Jobs\Resize', []],
            ['App\Http\Controllers\ThreadsController::store()', 'dispatch', '', ['dynamic' => true]],
            ['App\Http\Controllers\ThreadsController::make()', 'dispatch_sync', 'App\Http\Controllers\ThreadsController', []],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data], $facts), 'a queued closure and a browser event are not jobs');
    }

    public function testReadsListenersAndDispatchedEvents(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Providers;

            use App\Events\OrderShipped;
            use App\Events\PaymentFailed;
            use App\Listeners\Audit;
            use Illuminate\Support\Facades\Event;

            class EventServiceProvider extends \Illuminate\Foundation\Support\Providers\EventServiceProvider
            {
                protected $listen = [
                    OrderShipped::class => [Audit::class, 'App\Listeners\Mailer@send'],
                    'user.login' => Audit::class,
                ];

                protected $subscribe = [\App\Subscribers\Users::class];

                public function boot(): void
                {
                    Event::listen([OrderShipped::class, PaymentFailed::class], [Audit::class, 'record']);
                    Event::listen(queueable(function (OrderShipped|PaymentFailed $event) {
                    }));
                    Event::listen($this->event, Audit::class);
                    Event::dispatch(new PaymentFailed());
                    app('events')->until('orders.paid');
                    broadcast(OrderShipped::make());
                }
            }
            PHP, 'app/Providers/EventServiceProvider.php');

        $listeners = array_map(static fn(ConfigFact $f): array => [$f->subject, str_starts_with($f->name, 'closure:') ? 'closure' : $f->name, $f->value, $f->data], self::ofType($facts, LaravelFacts::LISTENER));
        self::assertSame([
            ['App\Events\OrderShipped', 'App\Listeners\Audit', '', ['source' => '$listen']],
            ['App\Events\OrderShipped', 'App\Listeners\Mailer', 'send', ['source' => '$listen']],
            ['user.login', 'App\Listeners\Audit', '', ['source' => '$listen']],
            ['App\Events\OrderShipped', 'App\Listeners\Audit', 'record', ['source' => 'Event::listen']],
            ['App\Events\PaymentFailed', 'App\Listeners\Audit', 'record', ['source' => 'Event::listen']],
            ['App\Events\OrderShipped', 'closure', '', ['source' => 'Event::listen', 'closure' => true, 'queued' => true]],
            ['App\Events\PaymentFailed', 'closure', '', ['source' => 'Event::listen', 'closure' => true, 'queued' => true]],
            ['', 'App\Listeners\Audit', '', ['source' => 'Event::listen', 'event_dynamic' => true]],
        ], $listeners);
        self::assertSame(['App\Subscribers\Users'], array_map(static fn(ConfigFact $f): string => $f->subject, self::ofType($facts, LaravelFacts::EVENT_SUBSCRIBER)));
        self::assertSame([
            ['Event::dispatch', 'App\Events\PaymentFailed', []],
            ['events->until', 'orders.paid', ['name' => true]],
            ['broadcast', 'App\Events\OrderShipped', ['factory' => true]],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data], self::ofType($facts, LaravelFacts::EVENT)));
    }

    public function testReadsListenerCandidatesAndDiscoveryPaths(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            use App\Events\OrderShipped;

            return Application::configure(basePath: dirname(__DIR__))
                ->withEvents(discover: [__DIR__ . '/../app/Domain/Listeners'])
                ->create();

            abstract class ShipmentListener
            {
                public function handleShipped(OrderShipped $event): void
                {
                }

                public function __invoke(?OrderShipped $event): void
                {
                }

                public function handle(string $name): void
                {
                }

                protected function handlePrivate(OrderShipped $event): void
                {
                }
            }
            PHP, 'bootstrap/app.php');

        self::assertSame([['app/Domain/Listeners', 'path']], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name], self::ofType($facts, LaravelFacts::EVENT_DISCOVERY)));
        self::assertSame([
            ['App\Events\OrderShipped', 'ShipmentListener', 'handleShipped', true],
            ['App\Events\OrderShipped', 'ShipmentListener', '__invoke', true],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->bool('abstract')], self::ofType($facts, LaravelFacts::LISTENER)), 'a public handle*() or __invoke() typed with a class');
    }

    public function testReadsWhatRunsOnModelEvents(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Models;

            use App\Events\OrderSaved;
            use App\Observers\AuditObserver;
            use App\Observers\OrderObserver;
            use Illuminate\Database\Eloquent\Attributes\ObservedBy;

            #[ObservedBy([OrderObserver::class, AuditObserver::class])]
            class Order extends \Illuminate\Database\Eloquent\Model
            {
                protected $dispatchesEvents = [
                    'saved' => OrderSaved::class,
                    'forcedeleted' => OrderSaved::class,
                    'shipped' => OrderSaved::class,
                ];

                protected static function booted(): void
                {
                    static::created(function (Order $order) {});
                    static::forceDeleted(queueable(fn (Order $order) => null));
                    static::saved();
                }

                public function boot(): void
                {
                    User::observe(new \App\Observers\UserObserver());
                    User::observe([AuditObserver::class]);
                    User::observe($this->observer);
                    User::observe(...);
                }
            }
            PHP, 'app/Models/Order.php');

        self::assertSame([
            ['App\Models\Order', '', 'App\Observers\OrderObserver', ['source' => 'attribute']],
            ['App\Models\Order', '', 'App\Observers\AuditObserver', ['source' => 'attribute']],
            ['App\Models\Order', 'saved', 'App\Events\OrderSaved', ['source' => 'dispatches_events']],
            ['App\Models\Order', 'forceDeleted', 'App\Events\OrderSaved', ['source' => 'dispatches_events']],
            ['App\Models\Order', 'created', 'closure', ['source' => 'closure']],
            ['App\Models\Order', 'forceDeleted', 'closure', ['source' => 'closure', 'queued' => true]],
            ['App\Models\User', '', 'App\Observers\UserObserver', ['source' => 'observe']],
            ['App\Models\User', '', 'App\Observers\AuditObserver', ['source' => 'observe']],
            ['App\Models\User', '', '', ['source' => 'observe', 'dynamic' => true]],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, str_starts_with($f->value, 'closure:') ? 'closure' : $f->value, $f->data], self::ofType($facts, LaravelFacts::MODEL_EVENT)));
    }

    public function testReadsPoliciesAndGates(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Providers;

            use App\Models\Post;
            use App\Policies\PostPolicy;
            use Illuminate\Support\Facades\Gate;

            class AuthServiceProvider extends \Illuminate\Foundation\Support\Providers\AuthServiceProvider
            {
                protected $policies = [Post::class => PostPolicy::class, 'App\Models\Tag' => 'App\Policies\TagPolicy'];

                public function boot(): void
                {
                    Gate::policy(\App\Models\User::class, \App\Policies\UserPolicy::class);
                    Gate::define('admin', [\App\Auth\Admin::class, 'check']);
                    Gate::define('editor', 'App\Auth\Editor@check');
                    Gate::define('owner', fn ($user) => true);
                    Gate::define($this->ability, fn () => true);
                    Gate::define('any', $this->callback);
                }
            }

            #[\Illuminate\Database\Eloquent\Attributes\UsePolicy(\App\Policies\CommentPolicy::class)]
            class Comment extends \Illuminate\Database\Eloquent\Model
            {
            }
            PHP, 'app/Providers/AuthServiceProvider.php');

        self::assertSame([
            ['App\Models\Post', 'App\Policies\PostPolicy', '$policies'],
            ['App\Models\Tag', 'App\Policies\TagPolicy', '$policies'],
            ['App\Models\User', 'App\Policies\UserPolicy', 'Gate::policy'],
            ['App\Providers\Comment', 'App\Policies\CommentPolicy', 'attribute'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value, $f->data['source']], self::ofType($facts, LaravelFacts::POLICY)));
        self::assertSame([
            ['admin', 'App\Auth\Admin::check()'],
            ['editor', 'App\Auth\Editor::check()'],
            ['owner', 'closure'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, str_starts_with($f->value, 'closure:') ? 'closure' : $f->value], self::ofType($facts, LaravelFacts::GATE)), 'a computed ability or callback is left out');
    }

    public function testReadsModelAccessorsAndRelations(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Models;

            use Illuminate\Database\Eloquent\Casts\Attribute;
            use Illuminate\Database\Eloquent\Relations\HasMany;

            class Post extends \Illuminate\Database\Eloquent\Model
            {
                public function getFullTitleAttribute($value) {}
                public function setFullTitleAttribute($value) {}
                protected function firstName(): Attribute {}
                public function comments(): HasMany {}
                public function author() { return $this->belongsTo(User::class)->withDefault(); }
                public function tags() { return $this->morphToMany(Tag::class, 'taggable'); }
                public function summary() { return $this->body; }
                public static function getStaticAttribute() {}
            }
            PHP, 'app/Models/Post.php');

        self::assertSame([
            ['getFullTitleAttribute', 'accessor', 'full_title'],
            ['setFullTitleAttribute', 'mutator', 'full_title'],
            ['firstName', 'attribute', 'first_name'],
            ['comments', 'relation', 'comments'],
            ['author', 'relation', 'author'],
            ['tags', 'relation', 'tags'],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data['attribute']], self::ofType($facts, LaravelFacts::MODEL_MEMBER)));
    }

    public function testReadsTheCastClassesOfModelCasts(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Models;

            use App\Casts\Money;
            use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;

            class Invoice extends \Illuminate\Database\Eloquent\Model
            {
                protected $casts = ['total' => Money::class, 'tax' => Money::class . ':2', 'paid' => 'boolean'];

                protected function casts(): array
                {
                    return [
                        'fee' => 'App\Casts\Money:4',
                        'lines' => AsEncryptedCollection::of(Line::class),
                        'issued_at' => 'datetime:Y-m-d',
                        $this->dynamic() => Money::class,
                    ];
                }
            }
            PHP, 'app/Models/Invoice.php');

        self::assertSame([
            ['total', 'App\Casts\Money', 'property'],
            ['tax', 'App\Casts\Money', 'property'],
            ['fee', 'App\Casts\Money', 'method'],
            ['lines', 'Illuminate\Database\Eloquent\Casts\AsEncryptedCollection', 'method'],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data['source']], self::ofType($facts, LaravelFacts::MODEL_CAST)), 'built-in casts and a computed attribute are left out');
    }

    public function testReadsViewsViewNamespacesBladeAndLivewireComponents(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Providers;

            use App\View\Components\Alert;
            use Illuminate\Mail\Mailables\Content;
            use Illuminate\Support\Facades\Blade;
            use Illuminate\Support\Facades\View;
            use Inertia\Inertia;

            class AppServiceProvider extends \Illuminate\Support\ServiceProvider
            {
                public function boot(): void
                {
                    $this->loadViewsFrom(__DIR__ . '/../../resources/blog', 'blog');
                    View::addNamespace('admin', [base_path('resources/admin'), $this->path]);
                    Blade::component('alert', Alert::class);
                    Blade::component(Alert::class, 'notice', 'app');
                    Blade::components([Alert::class => 'warning']);
                    Blade::componentNamespace('App\View\Admin', 'admin');
                    Blade::anonymousComponentPath(resource_path('views/ui'), 'ui');
                    Livewire::component('cart', \App\Livewire\ShoppingCart::class);
                    Livewire::component($name, $class);
                }

                public function pages(): void
                {
                    view('home', ['user' => 1]);
                    view()->make('posts.index');
                    View::first(['custom.post', 'posts.show']);
                    response()->view('errors.gone', [], 410);
                    view($this->template);
                    view();
                    $this->markdown('mail.order');
                    $message->view('mail.receipt')->text('mail.receipt-text');
                    $builder->text($label);
                    new Content(view: 'mail.html', markdown: 'mail.markdown');
                    new Content('mail.positional');
                    Inertia::render('Users/Index', ['users' => []]);
                    inertia('Users/Show');
                    inertia()->render(component: 'Users/Edit');
                    Inertia::render('Reports/' . $type);
                    inertia();
                }
            }
            PHP, 'app/Providers/AppServiceProvider.php');

        self::assertSame([
            ['blog', 'resources/blog'],
            ['admin', 'resources/admin'],
            ['admin', ''],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->value], self::ofType($facts, LaravelFacts::VIEW_NAMESPACE)));
        self::assertSame([
            ['alias', 'alert', 'App\View\Components\Alert'],
            ['alias', 'app-notice', 'App\View\Components\Alert'],
            ['alias', 'warning', 'App\View\Components\Alert'],
            ['namespace', 'admin', 'App\View\Admin'],
            ['anonymous_path', 'ui', 'resources/views/ui'],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->subject, $f->value], self::ofType($facts, LaravelFacts::BLADE_COMPONENT)));
        self::assertSame([['alias', 'cart', 'App\Livewire\ShoppingCart']], array_map(static fn(ConfigFact $f): array => [$f->name, $f->subject, $f->value], self::ofType($facts, LaravelFacts::LIVEWIRE_COMPONENT)), 'a computed alias is skipped');
        self::assertSame([
            ['view()', 'home', []],
            ['view()->make', 'posts.index', []],
            ['View::first', 'custom.post', ['candidates' => ['custom.post', 'posts.show']]],
            ['response()->view', 'errors.gone', []],
            ['view()', '', ['dynamic' => true, 'expression' => 'view($this->template)']],
            ['->markdown', 'mail.order', ['loose' => true]],
            ['->text', 'mail.receipt-text', ['loose' => true]],
            ['->view', 'mail.receipt', ['loose' => true]],
            ['new Content', 'mail.html', []],
            ['new Content', 'mail.markdown', []],
            ['new Content', 'mail.positional', []],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data], self::ofType($facts, LaravelFacts::VIEW)), 'view() alone and a computed ->text() are not views');
        self::assertSame(['App\Providers\AppServiceProvider::pages()'], array_values(array_unique(array_map(static fn(ConfigFact $f): string => $f->subject, self::ofType($facts, LaravelFacts::VIEW)))));
        self::assertSame([
            ['Inertia::render', 'Users/Index', []],
            ['inertia()', 'Users/Show', []],
            ['inertia()->render', 'Users/Edit', []],
            ['Inertia::render', '', ['dynamic' => true, 'expression' => "\\Inertia\\Inertia::render('Reports/' . \$type)", 'prefix' => 'Reports/']],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data], self::ofType($facts, LaravelFacts::INERTIA)), 'inertia() alone renders nothing');
    }

    public function testReadsFilamentPanels(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Providers\Filament;

            use App\Filament\Pages\Reports;
            use Filament\Http\Middleware\Authenticate;
            use Filament\Panel;
            use Illuminate\Session\Middleware\StartSession;

            class AdminPanelProvider extends \Filament\PanelProvider
            {
                public function panel(Panel $panel): Panel
                {
                    $panel = $panel->id('admin')->default(false);
                    $panel->path('backoffice')
                        ->discoverResources(app_path('Filament/Resources'), 'App\\Filament\\Resources')
                        ->discoverWidgets(for: 'App\Filament\Widgets', in: app_path('Filament/Widgets'))
                        ->pages([Reports::class, $this->extraPage()])
                        ->pages([\App\Filament\Pages\Settings::class])
                        ->middleware([StartSession::class, 'throttle:60'])
                        ->authMiddleware([Authenticate::class])
                        ->login(\App\Filament\Pages\Auth\Login::class)
                        ->registration();
                    $other->id('ignored');

                    return $panel;
                }

                public function boot(): void
                {
                    $this->panel->id('not-in-panel');
                }
            }
            PHP, 'app/Providers/Filament/AdminPanelProvider.php'), LaravelFacts::FILAMENT_PANEL);

        self::assertCount(1, $facts);
        self::assertSame(['App\Providers\Filament\AdminPanelProvider::panel()', 'admin', 'backoffice', 11], [$facts[0]->subject, $facts[0]->name, $facts[0]->value, $facts[0]->line]);
        self::assertSame([
            'default' => false,
            'discover' => [
                ['kind' => 'resources', 'in' => 'app/Filament/Resources', 'for' => 'App\Filament\Resources'],
                ['kind' => 'widgets', 'in' => 'app/Filament/Widgets', 'for' => 'App\Filament\Widgets'],
            ],
            'resources' => [],
            'pages' => ['App\Filament\Pages\Reports', 'App\Filament\Pages\Settings'],
            'widgets' => [],
            'page_methods' => [['method' => 'login', 'class' => 'App\Filament\Pages\Auth\Login'], ['method' => 'registration', 'class' => '']],
            'middleware' => ['Illuminate\Session\Middleware\StartSession'],
            'auth_middleware' => ['Filament\Http\Middleware\Authenticate'],
        ], $facts[0]->data, 'positional and named arguments; computed items and middleware aliases are skipped; calls on other variables are not the panel');
    }

    public function testReadsWhatAFilamentResourceReturns(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App\Filament\Resources\Orders;

            use App\Filament\Resources\Orders\Pages;
            use Filament\Resources\RelationManagers\RelationGroup;

            class OrderResource extends \Filament\Resources\Resource
            {
                public static function getPages(): array
                {
                    return [
                        'index' => Pages\ListOrders::route('/'),
                        'edit' => Pages\EditOrder::route('/{record}/edit'),
                        'custom' => static::customPage(),
                    ];
                }

                public static function getRelations(): array
                {
                    return [
                        RelationManagers\ItemsRelationManager::class,
                        RelationGroup::make('Notes', [RelationManagers\NotesRelationManager::class]),
                        RelationManagers\ItemsRelationManager::class,
                    ];
                }

                public static function getWidgets(): array
                {
                    return static::$widgets;
                }

                public function getPagesOfTheInstance(): array
                {
                    return [];
                }
            }
            PHP, 'app/Filament/Resources/Orders/OrderResource.php'), LaravelFacts::FILAMENT_RESOURCE);

        self::assertSame([
            ['App\Filament\Resources\Orders\OrderResource::getPages()', 'pages', 9, [
                ['name' => 'index', 'class' => 'App\Filament\Resources\Orders\Pages\ListOrders', 'path' => '/', 'line' => 12],
                ['name' => 'edit', 'class' => 'App\Filament\Resources\Orders\Pages\EditOrder', 'path' => '/{record}/edit', 'line' => 13],
            ]],
            ['App\Filament\Resources\Orders\OrderResource::getRelations()', 'relations', 18, [
                ['class' => 'App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager', 'line' => 21],
                ['class' => 'Filament\Resources\RelationManagers\RelationGroup', 'line' => 22],
                ['class' => 'App\Filament\Resources\Orders\RelationManagers\NotesRelationManager', 'line' => 22],
            ]],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->line, $f->data['items']], $facts), 'a computed page is skipped, each class is named once, and a method that returns no array records nothing');
    }

    public function testFirstClassCallablesHaveNoArgumentsToRead(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            use Illuminate\Support\Facades\Route;

            class SortRuleOperation
            {
                public function route(): mixed
                {
                    $sort = Comparisons::$name(...);
                    $this->middleware(...);
                    Route::get(...);

                    return array_map(self::fromModel(...), $this->items(...)());
                }
            }

            Route::get('/sorted', [SortController::class, 'index'])->middleware(strtolower(...));
            PHP, 'routes/web.php');

        self::assertSame(['sorted'], array_map(static fn(ConfigFact $f): string => $f->value, self::ofType($facts, LaravelFacts::ROUTE)), 'Route::get(...) registers nothing');
    }

    public function testReadsAuthorizeAsAbilityModelsOnlyExcept(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            namespace App\Http\Controllers;

            use Illuminate\Routing\Attributes\Controllers\Authorize;

            #[Authorize('view', ['post', 'comment'], ['show'])]
            #[Authorize('admin', except: ['index'])]
            class CommentController
            {
            }
            PHP, 'app/Http/Controllers/CommentController.php');

        self::assertSame([
            ['can:view,post,comment', ['show'], []],
            ['can:admin', [], ['index']],
        ], array_map(static fn(ConfigFact $f): array => [$f->value, $f->data['only'], $f->data['except']], $facts));
    }

    public function testReadsTheLaravel13InsertCallsAndAuthenticatedSessions(): void
    {
        $facts = self::extract(<<<'PHP'
            <?php
            return Application::configure(basePath: dirname(__DIR__))
                ->withMiddleware(function (Middleware $middleware): void {
                    $middleware->insertBefore(\Illuminate\Http\Middleware\HandleCors::class, \App\Http\Middleware\Early::class);
                    $middleware->insertAfterInGroup('web', \Illuminate\Session\Middleware\StartSession::class, [\App\Http\Middleware\Locale::class]);
                    $middleware->authenticateSessions();
                })
                ->create();
            PHP, 'bootstrap/app.php');

        self::assertSame([
            ['', 'append', 'App\Http\Middleware\Early'],
            ['web', 'append', 'App\Http\Middleware\Locale'],
            ['web', 'append', 'auth.session'],
        ], array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value], $facts));
    }

    public function testReadsNothingFromBladeUnparsableOrUnrelatedFiles(): void
    {
        $extractor = new LaravelPhpExtractor();
        self::assertTrue($extractor->supports('routes/web.php'));
        self::assertFalse($extractor->supports('resources/views/welcome.blade.php'));
        self::assertFalse($extractor->supports('composer.json'));
        self::assertSame([], self::extract("<?php\nRoute::get('/', fn () => 1\n"));
        self::assertSame([], self::extract("<?php\nfunction add(int \$a, int \$b): int { return \$a + \$b; }\n"));
        self::assertSame([], self::extract("<?php\nnamespace App;\nclass Route { public static function get() {} }\nRoute::get('/x');\n", 'app/Route.php'), 'App\Route is not the facade');
    }

    public function testReadsAConfigurationDirectoryOtherThanConfig(): void
    {
        $override = self::ofType(self::extract(<<<'PHP'
            <?php
            namespace App;

            class Application extends \Illuminate\Foundation\Application
            {
                public function configPath($path = '')
                {
                    return $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Config' . ($path ? DIRECTORY_SEPARATOR . $path : $path);
                }
            }

            class Computed extends \Illuminate\Foundation\Application
            {
                public function configPath($path = '')
                {
                    return $this->basePath . DIRECTORY_SEPARATOR . $this->folder . DIRECTORY_SEPARATOR . 'config';
                }
            }
            PHP, 'app/Application.php'), LaravelFacts::CONFIG_PATH);
        $used = self::ofType(self::extract(<<<'PHP'
            <?php
            $app = new Illuminate\Foundation\Application(dirname(__DIR__));
            $app->useConfigPath(base_path('settings'));
            $app->useConfigPath(__DIR__ . '/../conf');
            $app->useConfigPath($path);
            PHP, 'bootstrap/app.php'), LaravelFacts::CONFIG_PATH);

        $line = static fn(ConfigFact $f): string => $f->subject . ' ' . $f->name . ' ' . $f->value;
        self::assertSame(['App\Application configPath app/Config'], array_map($line, $override), 'a computed segment before the last part is not read');
        self::assertSame([' useConfigPath settings', ' useConfigPath conf'], array_map($line, $used));
    }

    public function testReadsTheCallablesAConfigurationFileNames(): void
    {
        $facts = self::ofType(self::extract(<<<'PHP'
            <?php

            use App\Models\Thread;

            return [
                'feeds' => [
                    'main' => [
                        'items' => [Thread::class, 'getFeedItems'],
                        'url' => '/feed',
                    ],
                    'news' => ['items' => ['App\Models\Article', 'feed']],
                ],
                'pair' => ['local', 'production'],
                'dynamic' => [Thread::class, $method],
                'list' => [[Thread::class, 'first']],
            ];
            PHP, 'config/feed.php'), LaravelFacts::CONFIG_CALLABLE);

        $line = static fn(ConfigFact $f): string => $f->subject . '::' . $f->name . ' ' . $f->value . ' L' . $f->line;
        self::assertSame([
            'App\Models\Thread::getFeedItems feeds.main.items L8',
            'App\Models\Article::feed feeds.news.items L11',
            'App\Models\Thread::first list.0 L15',
        ], array_map($line, $facts), 'two strings without a class name, or a method that is not a name, are not callables');
    }

    /**
     * @return list<ConfigFact>
     */
    private static function extract(string $code, string $path = 'routes/web.php'): array
    {
        $facts = (new LaravelPhpExtractor())->extract($code, 'c0ffee', $path);
        self::assertSame([], $facts->parseErrors);

        return $facts->config;
    }

    /**
     * @param list<ConfigFact> $facts
     *
     * @return list<ConfigFact>
     */
    private static function ofType(array $facts, string $type): array
    {
        return array_values(array_filter($facts, static fn(ConfigFact $f): bool => $type === $f->type));
    }

    /**
     * @param list<ConfigFact> $facts
     *
     * @return list<array{string, string, string, mixed, mixed}>
     */
    private static function files(array $facts): array
    {
        return array_map(static fn(ConfigFact $f): array => [$f->subject, $f->name, $f->value, $f->data['middleware'], $f->data['prefix']], self::ofType($facts, LaravelFacts::ROUTE_FILE));
    }
}
