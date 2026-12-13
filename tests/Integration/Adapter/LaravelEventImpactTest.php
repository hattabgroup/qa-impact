<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Impact\Seed;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Events and listeners (v0.2 stage L5.4): a change in a listener lists what dispatches its event.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelEventImpactTest extends TestCase
{
    private const array DEFAULTS = ['email' => "'shipped'", 'audit' => "'audited'", 'notify' => "'notified'", 'login' => "'welcome'", 'extra' => ''];

    private const array APP = [
        'app/Events/OrderShipped.php' => <<<'PHP'
            <?php

            namespace App\Events;

            use Illuminate\Foundation\Events\Dispatchable;

            class OrderShipped
            {
                use Dispatchable;
            }

            PHP,
        'app/Events/PaymentFailed.php' => <<<'PHP'
            <?php

            namespace App\Events;

            class PaymentFailed
            {
            }

            PHP,
        'app/Events/UserLoggedIn.php' => <<<'PHP'
            <?php

            namespace App\Events;

            class UserLoggedIn
            {
            }

            PHP,
        'app/Listeners/SendShipmentEmail.php' => <<<'PHP'
            <?php

            namespace App\Listeners;

            use App\Events\OrderShipped;

            class SendShipmentEmail
            {
                public function handle(OrderShipped $event): string
                {
                    return {email};
                }
            }

            PHP,
        'app/Listeners/AuditTrail.php' => <<<'PHP'
            <?php

            namespace App\Listeners;

            use App\Events\OrderShipped;
            use App\Events\PaymentFailed;

            class AuditTrail
            {
                public function handle(OrderShipped|PaymentFailed $event): string
                {
                    return {audit};
                }
            }

            PHP,
        'app/Listeners/NotifyFinance.php' => <<<'PHP'
            <?php

            namespace App\Listeners;

            use App\Events\PaymentFailed;
            use Illuminate\Contracts\Queue\ShouldQueue;

            class NotifyFinance implements ShouldQueue
            {
                public function handle(PaymentFailed $event): string
                {
                    return {notify};
                }
            }

            PHP,
        'app/Listeners/BaseListener.php' => <<<'PHP'
            <?php

            namespace App\Listeners;

            use App\Events\OrderShipped;

            abstract class BaseListener
            {
                public function handle(OrderShipped $event): void
                {
                }
            }

            PHP,
        'app/Support/Reports.php' => <<<'PHP'
            <?php

            namespace App\Support;

            use App\Events\PaymentFailed;

            class Reports
            {
                public function record(object $event): void
                {
                }

                public function handle(PaymentFailed $event): void
                {
                }

                public function orders(string $event): void
                {
                }
            }

            PHP,
        'app/Subscribers/UserEventSubscriber.php' => <<<'PHP'
            <?php

            namespace App\Subscribers;

            use App\Events\UserLoggedIn;
            use Illuminate\Events\Dispatcher;

            class UserEventSubscriber
            {
                public function onLogin(UserLoggedIn $event): string
                {
                    return {login};
                }

                public function onLogout(): void
                {
                }

                public function subscribe(Dispatcher $events): array
                {
                    $events->listen('user.logout', [self::class, 'onLogout']);

                    return [UserLoggedIn::class => 'onLogin'];
                }
            }

            PHP,
        'app/Providers/AppServiceProvider.php' => <<<'PHP'
            <?php

            namespace App\Providers;

            use App\Events\PaymentFailed;
            use App\Subscribers\UserEventSubscriber;
            use App\Support\Reports;
            use Illuminate\Support\Facades\Event;
            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    Event::subscribe(UserEventSubscriber::class);
                    Event::listen('App\Events\OrderShipped', 'App\Support\Reports@record');
                    Event::listen('orders.*', [Reports::class, 'orders']);
                    Event::listen(function (PaymentFailed $event) {
                        cache()->forget('payments');
                    });
                    {extra}
                }
            }

            PHP,
        'app/Http/Controllers/OrderController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Events\OrderShipped;
            use App\Events\PaymentFailed;
            use App\Events\UserLoggedIn;

            class OrderController
            {
                public function ship(): void
                {
                    OrderShipped::dispatch();
                    event('orders.shipped');
                }

                public function pay(): void
                {
                    event(new PaymentFailed());
                }

                public function login(): void
                {
                    event(new UserLoggedIn());
                }

                public function retry(object $event): void
                {
                    event($event);
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\OrderController;
            use Illuminate\Support\Facades\Route;

            Route::post('/ship', [OrderController::class, 'ship']);
            Route::post('/pay', [OrderController::class, 'pay']);
            Route::post('/login', [OrderController::class, 'login']);

            PHP,
    ];

    public function testListenersAndDispatchesAreEdges(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $edges = $service->reader()->derivedEdges($snapshot, ['listener', 'event_dispatch']);
        $closure = array_values(array_filter($edges, static fn(IndexedEdge $e): bool => str_starts_with($e->target->display, 'closure:')));
        $lines = array_map(static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . $e->target->display . ' ' . $e->strength->value . ' (' . $e->via . ')', array_values(array_filter($edges, static fn(IndexedEdge $e): bool => !str_starts_with($e->target->display, 'closure:'))));

        self::assertSame([
            "event_dispatch App\\Http\\Controllers\\OrderController::login() → event:App\\Events\\UserLoggedIn proven (event(new App\\Events\\UserLoggedIn))",
            "event_dispatch App\\Http\\Controllers\\OrderController::pay() → event:App\\Events\\PaymentFailed proven (event(new App\\Events\\PaymentFailed))",
            "event_dispatch App\\Http\\Controllers\\OrderController::ship() → event:App\\Events\\OrderShipped proven (App\\Events\\OrderShipped::dispatch())",
            "event_dispatch App\\Http\\Controllers\\OrderController::ship() → event:orders.shipped proven (event('orders.shipped'))",
            'listener event:App\Events\OrderShipped → App\Listeners\AuditTrail::handle() proven (discovered)',
            'listener event:App\Events\OrderShipped → App\Listeners\SendShipmentEmail::handle() proven (discovered)',
            'listener event:App\Events\OrderShipped → App\Support\Reports::record() proven (Event::listen)',
            'listener event:App\Events\PaymentFailed → App\Listeners\AuditTrail::handle() proven (discovered)',
            'listener event:App\Events\PaymentFailed → App\Listeners\NotifyFinance::handle() proven (discovered)',
            'listener event:App\Events\UserLoggedIn → App\Subscribers\UserEventSubscriber::onLogin() proven (subscriber App\Subscribers\UserEventSubscriber)',
            'listener event:orders.shipped → App\Support\Reports::orders() inferred (Event::listen (orders.*))',
            'listener event:user.logout → App\Subscribers\UserEventSubscriber::onLogout() proven (subscriber App\Subscribers\UserEventSubscriber)',
        ], $lines, 'not the abstract listener, nor Reports::handle() outside app/Listeners');
        self::assertCount(1, $closure);
        self::assertSame('event:App\Events\PaymentFailed', $closure[0]->source->display, 'a closure typed with its event');

        self::assertSame(['event_dispatch_dynamic App\Http\Controllers\OrderController::retry()'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $service->reader()->issues($snapshot, 'event_dispatch_dynamic')));
    }

    public function testAClassicApplicationDiscoversOnlyWhenItsProviderSaysSo(): void
    {
        $listeners = static function (string $discover): array {
            $repo = self::project(self::DEFAULTS, LaravelSkeleton::classic())->write('app/Providers/EventServiceProvider.php', <<<PHP
                <?php

                namespace App\\Providers;

                class EventServiceProvider extends \\Illuminate\\Foundation\\Support\\Providers\\EventServiceProvider
                {
                    protected \$listen = [
                        \\App\\Events\\PaymentFailed::class => [\\App\\Listeners\\NotifyFinance::class . '@handle'],
                    ];

                    public function shouldDiscoverEvents(): bool
                    {
                        return {$discover};
                    }
                }

                PHP);
            $repo->commit('v1');
            $service = self::service($repo);
            $snapshot = $service->snapshotFor($service->resolve('HEAD'));

            return array_values(array_filter(array_map(static fn(IndexedEdge $e): string => $e->target->display . ' (' . $e->via . ')', $service->reader()->derivedEdges($snapshot, ['listener'])), static fn(string $l): bool => str_starts_with($l, 'App\\Listeners\\')));
        };

        self::assertSame(['App\Listeners\NotifyFinance::handle() ($listen)'], $listeners('false'));
        self::assertSame([
            'App\Listeners\AuditTrail::handle() (discovered)',
            'App\Listeners\SendShipmentEmail::handle() (discovered)',
            'App\Listeners\AuditTrail::handle() (discovered)',
            'App\Listeners\NotifyFinance::handle() (discovered)',
        ], $listeners('true'), 'a listener both discovered and in $listen is one edge');
    }

    public function testAChangeInAListenerListsWhatDispatchesItsEvent(): void
    {
        self::assertSame(['ep:route:POST:/ship'], self::reached(['email' => "'sent'"]));
        self::assertSame(['ep:route:POST:/pay', 'ep:route:POST:/ship'], self::reached(['audit' => "'logged'"]), 'a listener of a union of events');
        self::assertSame(['ep:job:App\Listeners\NotifyFinance', 'ep:route:POST:/pay'], self::reached(['notify' => "'paged'"]), 'a queued listener');
        self::assertSame(['ep:route:POST:/login'], self::reached(['login' => "'hello'"]), 'a subscriber');
    }

    public function testAnAddedListenerIsAConfigurationChangeOfItsEvent(): void
    {
        $result = self::analyze(['extra' => 'Event::listen(PaymentFailed::class, Reports::class);']);

        self::assertSame(['cfg:listener:event:App\Events\PaymentFailed→App\Support\Reports::handle()@*:added listener_added'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::CONFIGURATION === $s->origin))));
        self::assertContains('ep:route:POST:/pay', self::ids($result));
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, ?TempGitRepo $repo = null): TempGitRepo
    {
        $repo ??= LaravelSkeleton::modern();
        $placeholders = array_combine(array_map(static fn(string $k): string => '{' . $k . '}', array_keys($values)), array_values($values));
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
     */
    private static function analyze(array $changes): AnalysisResult
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    /**
     * @param array<string, string> $changes
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        return self::ids(self::analyze($changes));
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
