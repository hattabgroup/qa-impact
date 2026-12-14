<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\PossibleCallers;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexedUnresolved;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Model events, mail and notifications, and local scopes (v0.2 stage L5.5).
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelModelImpactTest extends TestCase
{
    private const array DEFAULTS = ['created' => "'created'", 'updating' => "'updating'", 'deleted' => "'orders'", 'record' => "'recorded'", 'userDeleted' => "'gone'", 'mail' => "'shipped'", 'notice' => "'paid'", 'paid' => 'true', 'trait' => "'notes'"];

    private const array APP = [
        'app/Models/Order.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use App\Concerns\HasNotes;
            use App\Events\OrderSaved;
            use App\Observers\OrderObserver;
            use Illuminate\Database\Eloquent\Attributes\ObservedBy;
            use Illuminate\Database\Eloquent\Model;

            #[ObservedBy([OrderObserver::class])]
            class Order extends Model
            {
                use HasNotes;

                protected $dispatchesEvents = ['saved' => OrderSaved::class];

                protected static function booted(): void
                {
                    static::deleted(function (Order $order) {
                        cache()->forget({deleted});
                    });
                }

                public function scopePaid($query)
                {
                    return $query->where('paid', {paid});
                }
            }

            PHP,
        'app/Concerns/HasNotes.php' => <<<'PHP'
            <?php

            namespace App\Concerns;

            trait HasNotes
            {
                protected static function bootHasNotes(): void
                {
                    static::deleting(fn ($model) => cache()->forget({trait}));
                }
            }

            PHP,
        'app/Models/User.php' => <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Model;

            class User extends Model
            {
            }

            PHP,
        'app/Observers/OrderObserver.php' => <<<'PHP'
            <?php

            namespace App\Observers;

            use App\Models\Order;

            class OrderObserver
            {
                public function created(Order $order): string
                {
                    return {created};
                }

                public function updating(Order $order): string
                {
                    return {updating};
                }

                public function notAnEvent(): void
                {
                }
            }

            PHP,
        'app/Observers/UserObserver.php' => <<<'PHP'
            <?php

            namespace App\Observers;

            class UserObserver
            {
                public function deleted(): string
                {
                    return {userDeleted};
                }
            }

            PHP,
        'app/Events/OrderSaved.php' => <<<'PHP'
            <?php

            namespace App\Events;

            class OrderSaved
            {
            }

            PHP,
        'app/Listeners/RecordOrder.php' => <<<'PHP'
            <?php

            namespace App\Listeners;

            use App\Events\OrderSaved;

            class RecordOrder
            {
                public function handle(OrderSaved $event): string
                {
                    return {record};
                }
            }

            PHP,
        'app/Mail/OrderShipped.php' => <<<'PHP'
            <?php

            namespace App\Mail;

            use Illuminate\Mail\Mailable;

            class OrderShipped extends Mailable
            {
                public function content(): string
                {
                    return {mail};
                }

                public function helper(): void
                {
                }
            }

            PHP,
        'app/Notifications/BaseNotification.php' => <<<'PHP'
            <?php

            namespace App\Notifications;

            use Illuminate\Notifications\Notification;

            abstract class BaseNotification extends Notification
            {
                public function via(object $notifiable): array
                {
                    return ['mail'];
                }
            }

            PHP,
        'app/Notifications/OrderPaid.php' => <<<'PHP'
            <?php

            namespace App\Notifications;

            class OrderPaid extends BaseNotification
            {
                public function toMail(object $notifiable): string
                {
                    return {notice};
                }
            }

            PHP,
        'app/Providers/AppServiceProvider.php' => <<<'PHP'
            <?php

            namespace App\Providers;

            use App\Models\User;
            use App\Observers\UserObserver;
            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public function boot(): void
                {
                    User::observe(UserObserver::class);
                }
            }

            PHP,
        'app/Http/Controllers/OrderController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Mail\OrderShipped;
            use App\Models\Order;
            use App\Models\User;
            use App\Notifications\OrderPaid;
            use Illuminate\Support\Facades\Mail;

            class OrderController
            {
                public function store(): void
                {
                    Order::create(['total' => 10]);
                }

                public function update(Order $order): void
                {
                    $order->update(['total' => 20]);
                }

                public function destroy(Order $order, User $user): void
                {
                    $order->delete();
                }

                public function ship(Order $order): void
                {
                    Mail::to('buyer@example.com')->send(new OrderShipped($order));
                }

                public function pay(User $user): void
                {
                    $user->notify(new OrderPaid());
                }

                public function paid(): mixed
                {
                    return Order::paid()->get();
                }

                public function paidByName(): mixed
                {
                    return Order::query()->scopes(['paid'])->get();
                }

                public function paidOrder(Order $order): mixed
                {
                    return $order->scopes('paid')->first();
                }

                public function paidFrom($query): mixed
                {
                    return $query->scopes(['paid', 'recent' => [7]])->get();
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\OrderController;
            use Illuminate\Support\Facades\Route;

            Route::post('/orders', [OrderController::class, 'store']);
            Route::put('/orders/{order}', [OrderController::class, 'update']);
            Route::delete('/orders/{order}', [OrderController::class, 'destroy']);
            Route::post('/orders/{order}/ship', [OrderController::class, 'ship']);
            Route::post('/pay/{user}', [OrderController::class, 'pay']);
            Route::get('/orders/paid', [OrderController::class, 'paid']);
            Route::get('/orders/paid-by-name', [OrderController::class, 'paidByName']);
            Route::get('/orders/{order}/paid', [OrderController::class, 'paidOrder']);

            PHP,
    ];

    public function testModelEventsMailAndScopesAreEdges(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));
        $line = static fn(IndexedEdge $e): string => $e->kind . ' ' . $e->source->display . ' → ' . (str_starts_with($e->target->display, 'closure:') ? 'closure' : $e->target->display) . ' ' . $e->strength->value . ' (' . $e->via . ')';

        self::assertSame([
            'event_dispatch event:eloquent.saved: App\Models\Order → event:App\Events\OrderSaved proven ($dispatchesEvents)',
            'model_event event:eloquent.created: App\Models\Order → App\Observers\OrderObserver::created() proven (observer)',
            'model_event event:eloquent.deleted: App\Models\Order → closure proven (closure)',
            'model_event event:eloquent.deleted: App\Models\User → App\Observers\UserObserver::deleted() proven (observer)',
            'model_event event:eloquent.deleting: App\Models\Order → closure proven (closure)',
            'model_event event:eloquent.updating: App\Models\Order → App\Observers\OrderObserver::updating() proven (observer)',
        ], array_map($line, array_values(array_filter($service->reader()->derivedEdges($snapshot, ['model_event', 'event_dispatch']), static fn(IndexedEdge $e): bool => 'model_event' === $e->kind || str_starts_with($e->source->display, 'event:')))));
        self::assertSame([
            'eloquent_scope App\Models\Order::paid() → App\Models\Order::scopePaid() proven (scope)',
            'mail_notification App\Http\Controllers\OrderController::pay() → App\Notifications\OrderPaid::toMail() inferred (new App\Notifications\OrderPaid)',
            'mail_notification App\Http\Controllers\OrderController::pay() → App\Notifications\OrderPaid::via() inferred (new App\Notifications\OrderPaid)',
            'mail_notification App\Http\Controllers\OrderController::ship() → App\Mail\OrderShipped::content() inferred (new App\Mail\OrderShipped)',
        ], array_map($line, $service->reader()->derivedEdges($snapshot, ['mail_notification', 'eloquent_scope'])));
    }

    public function testAChangeInAnObserverListsWhatFiresItsEvent(): void
    {
        self::assertSame(['ep:route:POST:/orders'], self::reached(['created' => "'made'"]), 'create() fires created');
        self::assertSame(['ep:route:PUT:/orders/{order}'], self::reached(['updating' => "'changing'"]), 'update() fires updating, create() does not');
        self::assertSame(['ep:route:DELETE:/orders/{order}'], self::reached(['deleted' => "'all-orders'"]), 'a closure in booted()');
        self::assertSame(['ep:route:DELETE:/orders/{order}'], self::reached(['trait' => "'all-notes'"]), 'a closure in a trait the model uses');
        self::assertSame([], self::reached(['userDeleted' => "'removed'"]), 'nothing deletes a user');
    }

    public function testAListenerOfAnEventAModelDispatchesListsWhatSavesTheModel(): void
    {
        self::assertSame(['ep:route:POST:/orders', 'ep:route:PUT:/orders/{order}'], self::reached(['record' => "'logged'"]));
    }

    public function testAChangeInAMailOrNotificationListsWhatSendsIt(): void
    {
        self::assertSame(['ep:route:POST:/orders/{order}/ship'], self::reached(['mail' => "'sent'"]));
        self::assertSame(['ep:route:POST:/pay/{user}'], self::reached(['notice' => "'settled'"]));
    }

    public function testAChangeInAScopeListsWhatCallsIt(): void
    {
        self::assertSame(['ep:route:GET:/orders/paid', 'ep:route:GET:/orders/paid-by-name', 'ep:route:GET:/orders/{order}/paid'], self::reached(['paid' => 'false']), "Order::paid(), Order::query()->scopes(['paid']), and \$order->scopes('paid') on a typed model");
    }

    public function testAScopeAppliedByNameOnAnUntypedQueryIsAPossibleCaller(): void
    {
        $result = self::analysis(['paid' => 'false']);
        $possible = array_values(array_filter($result->possibleCallers, static fn(PossibleCallers $p): bool => 'paid' === $p->member));

        self::assertCount(1, $possible);
        self::assertSame(['App\Http\Controllers\OrderController::paidFrom()'], array_map(static fn(IndexedUnresolved $u): string => $u->source->display, $possible[0]->sample), "\$query->scopes(['paid', …]): the query's type is not known");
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
     *
     * @return list<string>
     */
    private static function reached(array $changes): array
    {
        $result = self::analysis($changes);
        $ids = array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached)));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, string> $changes values that differ in the head commit
     */
    private static function analysis(array $changes): AnalysisResult
    {
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');

        return (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }
}
