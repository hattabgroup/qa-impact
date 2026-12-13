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
 * Container bindings and facades (v0.2 stages L5.1 and L5.2): a change in a bound class reaches
 * the code that calls it through its abstract type or a facade, and a changed binding is a
 * configuration change.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelContainerImpactTest extends TestCase
{
    private const array DEFAULTS = ['lifetime' => 'singleton', 'stripe' => "'stripe'", 'fake' => "'fake'", 'csv' => "'csv'", 'pdf' => "'pdf'", 'clock' => "'now'"];

    private const array APP = [
        'app/Contracts/PaymentGateway.php' => <<<'PHP'
            <?php

            namespace App\Contracts;

            interface PaymentGateway
            {
                public function charge(): string;
            }

            PHP,
        'app/Services/StripeGateway.php' => <<<'PHP'
            <?php

            namespace App\Services;

            use App\Contracts\PaymentGateway;

            class StripeGateway implements PaymentGateway
            {
                public function charge(): string
                {
                    return {stripe};
                }
            }

            PHP,
        'app/Services/FakeGateway.php' => <<<'PHP'
            <?php

            namespace App\Services;

            use App\Contracts\PaymentGateway;

            class FakeGateway implements PaymentGateway
            {
                public function charge(): string
                {
                    return {fake};
                }
            }

            PHP,
        'app/Contracts/Exporter.php' => <<<'PHP'
            <?php

            namespace App\Contracts;

            interface Exporter
            {
                public function export(): string;
            }

            PHP,
        'app/Exports/CsvExporter.php' => <<<'PHP'
            <?php

            namespace App\Exports;

            use App\Contracts\Exporter;

            class CsvExporter implements Exporter
            {
                public function export(): string
                {
                    return {csv};
                }
            }

            PHP,
        'app/Providers/AppServiceProvider.php' => <<<'PHP'
            <?php

            namespace App\Providers;

            use App\Contracts\Exporter;
            use App\Contracts\PaymentGateway;
            use App\Exports\CsvExporter;
            use App\Http\Controllers\ReportController;
            use App\Services\StripeGateway;
            use Illuminate\Support\ServiceProvider;

            class AppServiceProvider extends ServiceProvider
            {
                public function register(): void
                {
                    $this->app->{lifetime}(PaymentGateway::class, StripeGateway::class);
                    $this->app->when(ReportController::class)->needs(Exporter::class)->give(CsvExporter::class);
                    $this->app->bind(\App\Contracts\Clock::class, fn () => $this->clock());
                    $this->app->singleton('pdf', \App\Support\PdfRenderer::class);
                }
            }

            PHP,
        'app/Http/Controllers/CheckoutController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Contracts\PaymentGateway;

            class CheckoutController
            {
                public function store(PaymentGateway $gateway): string
                {
                    return $gateway->charge();
                }
            }

            PHP,
        'app/Http/Controllers/ReportController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Contracts\Exporter;

            class ReportController
            {
                public function __construct(private Exporter $exporter)
                {
                }

                public function show(): string
                {
                    return $this->exporter->export();
                }
            }

            PHP,
        'app/Console/Commands/ChargeCommand.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use App\Contracts\PaymentGateway;
            use Illuminate\Console\Command;

            class ChargeCommand extends Command
            {
                protected $signature = 'payments:charge';

                public function handle(): void
                {
                    app(PaymentGateway::class)->charge();
                }
            }

            PHP,
        'app/Facades/Payment.php' => <<<'PHP'
            <?php

            namespace App\Facades;

            use App\Contracts\PaymentGateway;
            use Illuminate\Support\Facades\Facade;

            class Payment extends Facade
            {
                protected static function getFacadeAccessor(): string
                {
                    return PaymentGateway::class;
                }
            }

            PHP,
        'app/Facades/BaseFacade.php' => <<<'PHP'
            <?php

            namespace App\Facades;

            abstract class BaseFacade extends \Illuminate\Support\Facades\Facade
            {
            }

            PHP,
        'app/Facades/Pdf.php' => <<<'PHP'
            <?php

            namespace App\Facades;

            class Pdf extends BaseFacade
            {
                protected static function getFacadeAccessor()
                {
                    return 'pdf';
                }
            }

            PHP,
        'app/Facades/Unbound.php' => <<<'PHP'
            <?php

            namespace App\Facades;

            class Unbound extends BaseFacade
            {
                protected static function getFacadeAccessor()
                {
                    return 'unbound';
                }
            }

            PHP,
        'app/Support/PdfRenderer.php' => <<<'PHP'
            <?php

            namespace App\Support;

            class PdfRenderer
            {
                public function render(): string
                {
                    return {pdf};
                }
            }

            PHP,
        'app/Support/Clock.php' => <<<'PHP'
            <?php

            namespace App\Support;

            class Clock
            {
                public function now(): string
                {
                    return {clock};
                }
            }

            PHP,
        'app/Http/Controllers/InvoiceController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Facades\Payment;
            use App\Facades\Pdf;
            use Facades\App\Support\Clock;

            class InvoiceController
            {
                public function show(): string
                {
                    return Payment::charge() . Pdf::render() . Clock::now();
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\CheckoutController;
            use App\Http\Controllers\ReportController;
            use Illuminate\Support\Facades\Route;

            Route::post('/checkout', [CheckoutController::class, 'store']);
            Route::get('/report', [ReportController::class, 'show']);
            Route::get('/invoice', [\App\Http\Controllers\InvoiceController::class, 'show']);

            PHP,
        'tests/TestCase.php' => <<<'PHP'
            <?php

            namespace Tests;

            abstract class TestCase
            {
                protected function setUp(): void
                {
                    $this->app->bind(\App\Contracts\PaymentGateway::class, \App\Services\FakeGateway::class);
                }
            }

            PHP,
    ];

    public function testBindingsAreEdgesFromTheTypeToTheClass(): void
    {
        $repo = self::project(self::DEFAULTS, LaravelSkeleton::modern());
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        self::assertSame([
            'App\Contracts\Exporter → App\Exports\CsvExporter inferred (contextual when App\Http\Controllers\ReportController)',
            'App\Contracts\PaymentGateway → App\Services\StripeGateway proven (singleton)',
        ], array_map(static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display . ' ' . $e->strength->value . ' (' . $e->via . ')', $service->reader()->derivedEdges($snapshot, ['container_binding'])), 'the binding in tests/ is a test double');
        self::assertSame(['container_binding_unresolved App\Contracts\Clock'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, array_values(array_filter($service->reader()->issues($snapshot), static fn(Issue $i): bool => str_starts_with($i->code, 'container_')))));
    }

    public function testFacadesAreEdgesFromTheFacadeToTheClass(): void
    {
        $repo = self::project(self::DEFAULTS, LaravelSkeleton::modern());
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        self::assertSame([
            'App\Facades\Payment → App\Contracts\PaymentGateway (accessor)',
            "App\\Facades\\Pdf → App\\Support\\PdfRenderer (accessor 'pdf')",
            'Facades\App\Support\Clock → App\Support\Clock (real-time facade)',
        ], array_map(static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display . ' (' . $e->via . ')', $service->reader()->derivedEdges($snapshot, ['facade'])), 'the abstract base facade has no accessor');
        self::assertSame(['facade_accessor_unresolved App\Facades\Unbound'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $service->reader()->issues($snapshot, 'facade_accessor_unresolved')));
    }

    public function testAChangeInABoundClassReachesTheCallersOfItsType(): void
    {
        self::assertSame(['ep:command:payments:charge', 'ep:route:GET:/invoice', 'ep:route:POST:/checkout'], self::reached(['stripe' => "'stripe-v2'"]), 'a typed parameter, app(PaymentGateway::class) and the Payment facade');
        self::assertSame(['ep:route:GET:/report'], self::reached(['csv' => "'tsv'"]), 'a contextual binding, through a constructor dependency');
    }

    public function testAChangeReachesTheCallersOfAFacade(): void
    {
        self::assertSame(['ep:route:GET:/invoice'], self::reached(['pdf' => "'pdf-v2'"]), 'a facade whose accessor is a container alias');
        self::assertSame(['ep:route:GET:/invoice'], self::reached(['clock' => "'later'"]), 'a real-time facade');
    }

    public function testAClassTheContainerDoesNotBindIsNotReachedThroughTheType(): void
    {
        self::assertSame([], self::reached(['fake' => "'fake-v2'"]));
    }

    public function testAChangedBindingReachesTheCallersOfTheType(): void
    {
        $result = self::analyze(['lifetime' => 'bind']);

        self::assertSame(['cfg:container_binding:App\Contracts\PaymentGateway→App\Services\StripeGateway@*:changed container_binding_changed'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::CONFIGURATION === $s->origin))));
        self::assertSame(['ep:command:payments:charge', 'ep:route:GET:/invoice', 'ep:route:POST:/checkout'], self::ids($result));
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, TempGitRepo $repo): TempGitRepo
    {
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
        $repo = self::project(self::DEFAULTS, LaravelSkeleton::modern());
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
