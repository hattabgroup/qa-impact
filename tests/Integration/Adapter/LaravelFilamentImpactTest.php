<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * What a Filament panel serves as entry points, and a resource's pages reached through it (v0.2 stage L7.2).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelFilamentImpactTest extends TestCase
{
    private const array DEFAULTS = ['price' => '10', 'title' => 'Orders', 'items' => 'Items', 'orderStats' => '1', 'stats' => '2'];

    private const array APP = [
        'app/Services/Pricing.php' => <<<'PHP'
            <?php

            namespace App\Services;

            class Pricing
            {
                public function total(): int
                {
                    return %price%;
                }
            }

            PHP,
        'app/Providers/Filament/AdminPanelProvider.php' => <<<'PHP'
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
                    return $panel->default()->id('admin')->path('admin')
                        ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
                        ->pages([Dashboard::class])
                        ->widgets([StatsOverview::class]);
                }
            }

            PHP,
        'app/Filament/Resources/Orders/OrderResource.php' => <<<'PHP'
            <?php

            namespace App\Filament\Resources\Orders;

            use App\Services\Pricing;
            use Filament\Resources\Resource;

            class OrderResource extends Resource
            {
                public static function form($schema)
                {
                    return $schema->default((new Pricing())->total());
                }

                public static function getPages(): array
                {
                    return [
                        'index' => Pages\ListOrders::route('/'),
                        'create' => Pages\CreateOrder::route('/create'),
                        'edit' => Pages\EditOrder::route('/{record}/edit'),
                    ];
                }

                public static function getRelations(): array
                {
                    return [RelationManagers\ItemsRelationManager::class];
                }

                public static function getWidgets(): array
                {
                    return [Widgets\OrderStats::class];
                }
            }

            PHP,
        'app/Filament/Resources/Orders/Pages/ListOrders.php' => <<<'PHP'
            <?php

            namespace App\Filament\Resources\Orders\Pages;

            use App\Filament\Resources\Orders\OrderResource;
            use Filament\Resources\Pages\ListRecords;

            class ListOrders extends ListRecords
            {
                protected static string $resource = OrderResource::class;

                public function getTitle(): string
                {
                    return '%title%';
                }
            }

            PHP,
        'app/Filament/Resources/Orders/Pages/CreateOrder.php' => "<?php\n\nnamespace App\\Filament\\Resources\\Orders\\Pages;\n\nclass CreateOrder extends \\Filament\\Resources\\Pages\\CreateRecord\n{\n}\n",
        'app/Filament/Resources/Orders/Pages/EditOrder.php' => "<?php\n\nnamespace App\\Filament\\Resources\\Orders\\Pages;\n\nclass EditOrder extends \\Filament\\Resources\\Pages\\EditRecord\n{\n}\n",
        'app/Filament/Resources/Orders/RelationManagers/ItemsRelationManager.php' => <<<'PHP'
            <?php

            namespace App\Filament\Resources\Orders\RelationManagers;

            use Filament\Resources\RelationManagers\RelationManager;

            class ItemsRelationManager extends RelationManager
            {
                public function getTitle(): string
                {
                    return '%items%';
                }
            }

            PHP,
        'app/Filament/Resources/Orders/Widgets/OrderStats.php' => <<<'PHP'
            <?php

            namespace App\Filament\Resources\Orders\Widgets;

            class OrderStats extends \Filament\Widgets\StatsOverviewWidget
            {
                protected function getStats(): array
                {
                    return [%orderStats%];
                }
            }

            PHP,
        'app/Filament/Widgets/StatsOverview.php' => <<<'PHP'
            <?php

            namespace App\Filament\Widgets;

            class StatsOverview extends \Filament\Widgets\StatsOverviewWidget
            {
                protected function getStats(): array
                {
                    return [%stats%];
                }
            }

            PHP,
    ];

    public function testWhatThePanelServesAndThePagesOfItsResource(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        $entryPoints = [];
        foreach ($service->reader()->entryPoints($snapshot, 'filament') as $ep) {
            $entryPoints[] = $ep->id . ' → ' . $ep->target->display . ' (' . $ep->via . ')';
        }
        self::assertSame([
            "ep:filament:admin:App\\Filament\\Resources\\Orders\\OrderResource → App\\Filament\\Resources\\Orders\\OrderResource (resource of the admin panel, discovered in app/Filament/Resources)",
            "ep:filament:admin:App\\Filament\\Resources\\Orders\\Pages\\CreateOrder → App\\Filament\\Resources\\Orders\\Pages\\CreateOrder (admin page 'create' of OrderResource, /create)",
            "ep:filament:admin:App\\Filament\\Resources\\Orders\\Pages\\EditOrder → App\\Filament\\Resources\\Orders\\Pages\\EditOrder (admin page 'edit' of OrderResource, /{record}/edit)",
            "ep:filament:admin:App\\Filament\\Resources\\Orders\\Pages\\ListOrders → App\\Filament\\Resources\\Orders\\Pages\\ListOrders (admin page 'index' of OrderResource, /)",
            'ep:filament:admin:App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager → App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager (admin relation manager of OrderResource)',
            'ep:filament:admin:App\Filament\Resources\Orders\Widgets\OrderStats → App\Filament\Resources\Orders\Widgets\OrderStats (admin widget of OrderResource)',
            'ep:filament:admin:App\Filament\Widgets\StatsOverview → App\Filament\Widgets\StatsOverview (widget of the admin panel, ->widgets())',
        ], $entryPoints, "Filament's own Dashboard is not in the repository, so no change reaches it");

        self::assertSame([
            "App\\Filament\\Resources\\Orders\\Pages\\CreateOrder → App\\Filament\\Resources\\Orders\\OrderResource ('create' => CreateOrder::route('/create')) app/Filament/Resources/Orders/OrderResource.php:19",
            "App\\Filament\\Resources\\Orders\\Pages\\EditOrder → App\\Filament\\Resources\\Orders\\OrderResource ('edit' => EditOrder::route('/{record}/edit')) app/Filament/Resources/Orders/OrderResource.php:20",
            "App\\Filament\\Resources\\Orders\\Pages\\ListOrders → App\\Filament\\Resources\\Orders\\OrderResource ('index' => ListOrders::route('/')) app/Filament/Resources/Orders/OrderResource.php:18",
        ], array_map(static fn(IndexedEdge $e): string => \sprintf('%s → %s (%s) %s:%d', $e->source->display, $e->target->display, $e->via, $e->location->path, $e->location->startLine), $service->reader()->derivedEdges($snapshot, ['filament_resource'])));
    }

    public function testAChangeInAResourceReachesItsPages(): void
    {
        $resource = 'ep:filament:admin:App\Filament\Resources\Orders\\';
        self::assertSame([$resource . 'OrderResource', $resource . 'Pages\CreateOrder', $resource . 'Pages\EditOrder', $resource . 'Pages\ListOrders'], self::reached(['price' => '12']), 'a service the resource calls');
        self::assertSame([$resource . 'Pages\ListOrders'], self::reached(['title' => 'All orders']), 'a page alone');
        self::assertSame([$resource . 'RelationManagers\ItemsRelationManager'], self::reached(['items' => 'Lines']), 'a relation manager');
        self::assertSame([$resource . 'Widgets\OrderStats'], self::reached(['orderStats' => '3']), "a resource's widget");
        self::assertSame(['ep:filament:admin:App\Filament\Widgets\StatsOverview'], self::reached(['stats' => '4']), "a panel's widget");
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo ??= LaravelSkeleton::modern();
        $placeholders = array_combine(array_map(static fn(string $k): string => '%' . $k . '%', array_keys($values)), array_values($values));
        foreach (self::APP as $path => $code) {
            $repo->write($path, strtr($code, $placeholders));
        }

        return $repo;
    }

    private static function service(TempGitRepo $repo): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
    }

    /**
     * @param array<string, string> $changes values that differ in the head commit
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return self::ids((new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0));
    }

    /**
     * @return list<string>
     */
    private static function ids(AnalysisResult $result): array
    {
        $ids = array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached)));
        sort($ids);

        return $ids;
    }
}
