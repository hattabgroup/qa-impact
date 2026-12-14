<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

/**
 * `laravel:routes`, alone and with --compare against a route:list baseline (v0.2 stage L3.6), and
 * `laravel:bindings` (L5.7).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    /** @var list<string> */
    private static array $common = [];

    private static string $baseline = '';

    public static function setUpBeforeClass(): void
    {
        $repo = LaravelSkeleton::modern()
            ->write('routes/web.php', <<<'PHP'
                <?php

                use App\Http\Controllers\UserController;
                use Illuminate\Support\Facades\Route;

                Route::get('/', fn () => 'home');
                Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show')->middleware('auth');
                Route::get('/about', fn () => 'about');
                Route::get($computed, fn () => 'computed');

                PHP)
            ->write('app/Http/Controllers/UserController.php', <<<'PHP'
                <?php

                namespace App\Http\Controllers;

                class UserController
                {
                    public function show(string $user) {}

                    public function secret() {}
                }

                PHP)
            ->write('app/Providers/AppServiceProvider.php', <<<'PHP'
                <?php

                namespace App\Providers;

                use App\Contracts\Payments;
                use App\Contracts\Reports;
                use App\Services\StripePayments;
                use Illuminate\Support\ServiceProvider;

                class AppServiceProvider extends ServiceProvider
                {
                    public function register(): void
                    {
                        $this->app->singleton(Payments::class, StripePayments::class);
                        $this->app->bind(Reports::class, fn () => $this->reports());
                    }
                }

                PHP)
            ->write('app/Contracts/Payments.php', "<?php\n\nnamespace App\\Contracts;\n\ninterface Payments\n{\n}\n")
            ->write('app/Services/StripePayments.php', "<?php\n\nnamespace App\\Services;\n\nclass StripePayments implements \\App\\Contracts\\Payments\n{\n}\n")
            ->write('app/Facades/Payment.php', <<<'PHP'
                <?php

                namespace App\Facades;

                use Illuminate\Support\Facades\Facade;

                class Payment extends Facade
                {
                    protected static function getFacadeAccessor(): string
                    {
                        return \App\Contracts\Payments::class;
                    }
                }

                PHP)
            ->write('app/Providers/Filament/AdminPanelProvider.php', <<<'PHP'
                <?php

                namespace App\Providers\Filament;

                use App\Filament\Widgets\StatsOverview;
                use Filament\Pages\Dashboard;
                use Filament\Panel;
                use Filament\PanelProvider;

                class AdminPanelProvider extends PanelProvider
                {
                    public function panel(Panel $panel): Panel
                    {
                        return $panel
                            ->default()
                            ->id('admin')
                            ->path('admin')
                            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
                            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
                            ->pages([Dashboard::class])
                            ->widgets([StatsOverview::class])
                            ->login()
                            ->tenantRegistration(\App\Filament\Pages\RegisterTeam::class)
                            ->discoverClusters(in: $this->clusters(), for: 'App\Filament\Clusters');
                    }
                }

                PHP)
            ->write('app/Providers/Filament/ShopPanelProvider.php', <<<'PHP'
                <?php

                namespace App\Providers\Filament;

                use Filament\Panel;

                class ShopPanelProvider extends \Filament\PanelProvider
                {
                    public function panel(Panel $shop): Panel
                    {
                        $shop = $shop->id('shop')->path('store');

                        return $shop->resources([\App\Filament\Resources\Orders\OrderResource::class]);
                    }
                }

                PHP)
            ->write('app/Support/Layout.php', "<?php\n\nnamespace App\\Support;\n\nclass Layout\n{\n    public function panel(\$panel)\n    {\n        return \$panel->id('not-filament');\n    }\n}\n")
            ->write('app/Filament/Resources/Orders/OrderResource.php', <<<'PHP'
                <?php

                namespace App\Filament\Resources\Orders;

                use App\Filament\Resources\Orders\Pages\ListOrders;
                use Filament\Resources\RelationManagers\RelationGroup;

                class OrderResource extends \Filament\Resources\Resource
                {
                    public static function getPages(): array
                    {
                        return ['index' => ListOrders::route('/')];
                    }

                    public static function getRelations(): array
                    {
                        return [RelationGroup::make('Lines', [RelationManagers\ItemsRelationManager::class])];
                    }
                }
                PHP)
            ->write('app/Filament/Resources/Orders/RelationManagers/ItemsRelationManager.php', "<?php\n\nnamespace App\\Filament\\Resources\\Orders\\RelationManagers;\n\nclass ItemsRelationManager extends \\Filament\\Resources\\RelationManagers\\RelationManager\n{\n}\n")
            ->write('app/Filament/Resources/BaseResource.php', "<?php\n\nnamespace App\\Filament\\Resources;\n\nabstract class BaseResource extends \\Filament\\Resources\\Resource\n{\n}\n")
            ->write('app/Filament/Resources/Orders/Pages/ListOrders.php', "<?php\n\nnamespace App\\Filament\\Resources\\Orders\\Pages;\n\nclass ListOrders extends \\Filament\\Resources\\Pages\\ListRecords\n{\n}\n")
            ->write('app/Filament/Resources/Orders/Columns.php', "<?php\n\nnamespace App\\Filament\\Resources\\Orders;\n\nclass Columns\n{\n}\n")
            ->write('app/Filament/Pages/Settings.php', "<?php\n\nnamespace App\\Filament\\Pages;\n\nclass Settings extends \\Filament\\Pages\\Page\n{\n}\n")
            ->write('app/Filament/Pages/RegisterTeam.php', "<?php\n\nnamespace App\\Filament\\Pages;\n\nclass RegisterTeam extends \\Filament\\Pages\\Tenancy\\RegisterTenant\n{\n}\n")
            ->write('app/Filament/Widgets/StatsOverview.php', "<?php\n\nnamespace App\\Filament\\Widgets;\n\nclass StatsOverview extends \\Filament\\Widgets\\StatsOverviewWidget\n{\n}\n");
        $repo->commit('v1');
        self::$common = ['--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create()];

        $route = static fn(string $method, string $uri, ?string $name, string $action, array $middleware, ?string $path = null): array => ['domain' => null, 'method' => $method, 'uri' => $uri, 'name' => $name, 'action' => $action, 'middleware' => $middleware, 'path' => $path];
        self::$baseline = TempDirectory::create() . '/routes.json';
        file_put_contents(self::$baseline, json_encode([
            $route('GET|HEAD', '/', 'home', 'Closure', ['web'], 'routes/web.php:6'),
            $route('GET|HEAD', '_debugbar/open', 'debugbar.openhandler', 'Fruitcake\LaravelDebugbar\Controllers\OpenHandlerController@handle', ['Fruitcake\LaravelDebugbar\Middleware\DebugbarEnabled']),
            $route('GET|HEAD', 'admin/settings', 'filament.admin.pages.settings', 'App\Filament\Pages\Settings', ['panel:admin']),
            $route('GET|HEAD', 'livewire/livewire.js', null, 'Closure', [], 'vendor/livewire/livewire/src/Mechanisms/FrontendAssets/FrontendAssets.php:40'),
            $route('GET|HEAD', 'secret', null, 'App\Http\Controllers\UserController@secret', ['web']),
            $route('GET|HEAD', 'shop/orders', 'filament.shop.resources.orders.index', 'App\Filament\Resources\Orders\Pages\ListOrders', ['panel:shop']),
            $route('GET|HEAD', 'up', null, 'Closure', []),
            $route('GET|HEAD', 'users/{user}', 'users.show', 'App\Http\Controllers\UserController@show', ['web', 'Illuminate\Auth\Middleware\Authenticate']),
        ], \JSON_THROW_ON_ERROR));
    }

    public function testListsTheRoutesAndTheirIssues(): void
    {
        $output = $this->cli(['laravel:routes', ...self::$common])->getOutput();

        self::assertStringContainsString(<<<'TEXT'
              GET|HEAD  /  Closure  [web]  routes/web.php:6
              GET|HEAD  users/{user}  (users.show)  App\Http\Controllers\UserController@show  [web, auth]  routes/web.php:7
              GET|HEAD  about  Closure  [web]  routes/web.php:8
              GET|HEAD  ?  Closure  [web]  routes/web.php:9  {uri_dynamic}
            TEXT, $output);
        self::assertMatchesRegularExpression('/^5 route\(s\) at HEAD \([0-9a-f]{7}\)$/m', $output, 'the four above and the health check');
        self::assertStringContainsString("1 issue(s):\n  route_uri_dynamic ", $output);

        $json = json_decode($this->cli(['laravel:routes', '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(5, $json['routes']);
        self::assertSame(['route_uri_dynamic'], array_column($json['issues'], 'code'));
    }

    public function testComparesWithARouteListBaseline(): void
    {
        $output = $this->cli(['laravel:routes', '--compare=' . self::$baseline, ...self::$common])->getOutput();

        self::assertStringContainsString(<<<'TEXT'
              recall 0.375 (3 of 8 found); 5 missed (2 outside the project, 2 Filament pages); 1 not in the baseline; 1 with an unreadable URI
              project recall 0.833 (5 of the 6 routes the project registers: 3 found as routes, 2 as Filament entry points)
            Missed (in the baseline only):
              GET|HEAD  _debugbar/open  Fruitcake\LaravelDebugbar\Controllers\OpenHandlerController@handle  (outside the project)
              GET|HEAD  admin/settings  App\Filament\Pages\Settings  (a page of the admin Filament panel)
              GET|HEAD  livewire/livewire.js  Closure  (outside the project)
              GET|HEAD  secret  App\Http\Controllers\UserController@secret
              GET|HEAD  shop/orders  App\Filament\Resources\Orders\Pages\ListOrders  (a page of the admin Filament panel)
            Not in the baseline (read statically only):
              GET|HEAD  about  Closure  [web]  routes/web.php:8
            Not compared (URI not readable):
              GET|HEAD  ?  Closure  [web]  routes/web.php:9  {uri_dynamic}
            Differences in found routes:
              GET|HEAD  /  name: baseline "home", read (none)
            TEXT, $output, 'the auth alias matches its class in the baseline; the health check has no middleware; a resource page is served by the first panel that has its resource');

        $json = json_decode($this->cli(['laravel:routes', '--compare=' . self::$baseline, '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([0.375, 0.8333], [$json['recall'], $json['project_recall']]);
        self::assertSame([8, 6, 3, 2, 5], [$json['baseline_routes'], $json['project_routes'], $json['matched'], $json['filament_entry_points'], $json['derived_routes']]);
        self::assertSame([true, false, true, false, false], array_column($json['missed'], 'outside_project'));
        self::assertSame([null, 'admin', null, null, 'admin'], array_column($json['missed'], 'filament_panel'));
        self::assertSame([['field' => 'name', 'baseline' => 'home', 'derived' => null]], array_map(static fn(array $d): array => array_diff_key($d, ['route' => true]), $json['differences']));
    }

    public function testListsTheBindingsAndFacades(): void
    {
        $output = $this->cli(['laravel:bindings', ...self::$common])->getOutput();

        self::assertMatchesRegularExpression('/^1 binding\(s\) at HEAD \([0-9a-f]{7}\)$/m', $output);
        self::assertStringContainsString(<<<'TEXT'
              App\Contracts\Payments → App\Services\StripePayments  (singleton)  app/Providers/AppServiceProvider.php:14
            1 facade(s):
              App\Facades\Payment → App\Contracts\Payments  (accessor)  app/Facades/Payment.php:9
            1 issue(s):
              container_binding_unresolved  The class bound to App\Contracts\Reports at app/Providers/AppServiceProvider.php:15 is built by code
            TEXT, $output);

        $json = json_decode($this->cli(['laravel:bindings', '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([['App\Contracts\Payments', 'App\Services\StripePayments', 'singleton']], array_map(static fn(array $b): array => [$b['abstract'], $b['concrete'], $b['via']], $json['bindings']));
        self::assertSame(['App\Facades\Payment'], array_column($json['facades'], 'facade'));
        self::assertSame(['container_binding_unresolved'], array_column($json['issues'], 'code'));
        self::assertArrayNotHasKey('type', $json);
    }

    public function testShowsTheBindingsOfOneType(): void
    {
        self::assertStringContainsString(<<<'TEXT'
            Bound to:
              App\Services\StripePayments  (singleton)  app/Providers/AppServiceProvider.php:14
            Facades for it:
              App\Facades\Payment  (accessor)  app/Facades/Payment.php:9

            TEXT, $this->cli(['laravel:bindings', 'App\Contracts\Payments', ...self::$common])->getOutput());
        self::assertStringContainsString("Bound for:\n  App\\Contracts\\Payments  (singleton)", $this->cli(['laravel:bindings', '\App\Services\StripePayments', ...self::$common])->getOutput(), 'a leading backslash is accepted');
        self::assertStringContainsString("Entry points targeting it:\n  ep:route:GET:/users/{user} → App\\Http\\Controllers\\UserController::show()", $this->cli(['laravel:bindings', 'App\Http\Controllers\UserController', ...self::$common])->getOutput());
        self::assertStringContainsString('  No binding or facade names it.', $this->cli(['laravel:bindings', 'App\Nothing', ...self::$common])->getOutput());

        $json = json_decode($this->cli(['laravel:bindings', 'App\Contracts\Reports', '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['App\Contracts\Reports', [], ['container_binding_unresolved']], [$json['type'], $json['bindings'], array_column($json['issues'], 'code')]);
    }

    public function testListsTheFilamentPanels(): void
    {
        $output = $this->cli(['laravel:filament', ...self::$common])->getOutput();

        self::assertMatchesRegularExpression('/^2 panel\(s\) at HEAD \([0-9a-f]{7}\)$/m', $output, 'a panel() outside a PanelProvider is not a panel');
        self::assertStringContainsString(<<<'TEXT'
            admin (default)  /admin  App\Providers\Filament\AdminPanelProvider  app/Providers/Filament/AdminPanelProvider.php:12
              page      App\Filament\Pages\RegisterTeam  (->tenantRegistration())  app/Filament/Pages/RegisterTeam.php:5
              page      App\Filament\Pages\Settings  (discovered in app/Filament/Pages)  app/Filament/Pages/Settings.php:5
              page      Filament\Pages\Dashboard  (->pages())
              resource  App\Filament\Resources\Orders\OrderResource  (discovered in app/Filament/Resources)  app/Filament/Resources/Orders/OrderResource.php:8
                page      App\Filament\Resources\Orders\Pages\ListOrders  'index' /  app/Filament/Resources/Orders/Pages/ListOrders.php:5
                relation  App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager  app/Filament/Resources/Orders/RelationManagers/ItemsRelationManager.php:5
              widget    App\Filament\Widgets\StatsOverview  (->widgets())  app/Filament/Widgets/StatsOverview.php:5
            shop  /store  App\Providers\Filament\ShopPanelProvider  app/Providers/Filament/ShopPanelProvider.php:9
              resource  App\Filament\Resources\Orders\OrderResource  (->resources())  app/Filament/Resources/Orders/OrderResource.php:8
                page      App\Filament\Resources\Orders\Pages\ListOrders  'index' /  app/Filament/Resources/Orders/Pages/ListOrders.php:5
                relation  App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager  app/Filament/Resources/Orders/RelationManagers/ItemsRelationManager.php:5
            1 issue(s):
              filament_discovery_dynamic  The admin panel discovers clusters in a computed directory or namespace at app/Providers/Filament/AdminPanelProvider.php:12; those it finds there are not read.
            TEXT, $output, 'an abstract resource, a resource page and a helper class are not resources; a simple page is not discovered, and ->login() without a class is Filament\'s page; a resource lists the pages and relation managers it declares, not Filament\'s RelationGroup');

        $json = json_decode($this->cli(['laravel:filament', '--format=json', ...self::$common])->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['admin', 'shop'], array_column($json['panels'], 'id'));
        self::assertSame(['filament_discovery_dynamic'], array_column($json['issues'], 'code'));
    }

    public function testRejectsAFileThatIsNotARouteList(): void
    {
        $bad = TempDirectory::create() . '/bad.json';
        file_put_contents($bad, '{"routes": []}');
        $process = $this->cli(['laravel:routes', '--compare=' . $bad, ...self::$common], ExitCode::InvalidInput);

        self::assertStringContainsString('is not the output of `php artisan route:list --json`', $process->getErrorOutput());
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, ExitCode $expected = ExitCode::Complete): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args]);
        $process->run();
        self::assertSame($expected->value, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process;
    }
}
