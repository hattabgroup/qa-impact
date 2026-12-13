<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Impact\ReachedEntryPoint;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Jobs (v0.2 stage L5.3): `job_dispatch` edges from the code that dispatches a job, and `ep:job`
 * entry points for queued ones.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelJobImpactTest extends TestCase
{
    private const array DEFAULTS = ['mailer' => "'sent'", 'rebuild' => "'rebuilt'", 'sync' => "'synced'", 'lock' => 'true'];

    private const array APP = [
        'app/Jobs/SendInvoice.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            use App\Billing\InvoiceMailer;
            use Illuminate\Bus\Queueable;
            use Illuminate\Contracts\Queue\ShouldQueue;
            use Illuminate\Foundation\Bus\Dispatchable;

            class SendInvoice implements ShouldQueue
            {
                use Dispatchable, Queueable;

                public function __construct(public int $invoice)
                {
                }

                public function handle(InvoiceMailer $mailer): void
                {
                    $mailer->send();
                }
            }

            PHP,
        'app/Billing/InvoiceMailer.php' => <<<'PHP'
            <?php

            namespace App\Billing;

            class InvoiceMailer
            {
                public function send(): string
                {
                    return {mailer};
                }
            }

            PHP,
        'app/Jobs/IndexJob.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            use Illuminate\Contracts\Queue\ShouldQueue;

            abstract class IndexJob implements ShouldQueue
            {
                public function handle(): void
                {
                    $this->run();
                }

                abstract protected function run(): void;
            }

            PHP,
        'app/Jobs/RebuildIndex.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            class RebuildIndex extends IndexJob
            {
                protected function run(): void
                {
                    echo {rebuild};
                }
            }

            PHP,
        'app/Jobs/PruneIndex.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            class PruneIndex extends IndexJob
            {
                protected function run(): void
                {
                }
            }

            PHP,
        'app/Jobs/SyncProfile.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            use Illuminate\Foundation\Bus\Dispatchable;

            class SyncProfile
            {
                use Dispatchable;

                public function __invoke(): string
                {
                    return {sync};
                }
            }

            PHP,
        'app/Jobs/LockThread.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            final class LockThread
            {
                public function __construct(private int $thread)
                {
                }

                public static function fromRequest(int $thread): self
                {
                    return new self($thread);
                }

                public function handle(): bool
                {
                    return {lock};
                }
            }

            PHP,
        'app/Mail/InvoiceMail.php' => <<<'PHP'
            <?php

            namespace App\Mail;

            use Illuminate\Contracts\Queue\ShouldQueue;
            use Illuminate\Mail\Mailable;

            class InvoiceMail extends Mailable implements ShouldQueue
            {
            }

            PHP,
        'app/Http/Controllers/InvoiceController.php' => <<<'PHP'
            <?php

            namespace App\Http\Controllers;

            use App\Jobs\LockThread;
            use App\Jobs\PruneIndex;
            use App\Jobs\RebuildIndex;
            use App\Jobs\SendInvoice;
            use App\Jobs\SyncProfile;
            use Illuminate\Support\Facades\Bus;

            class InvoiceController
            {
                public function store(): void
                {
                    SendInvoice::dispatch(1);
                }

                public function reindex(): void
                {
                    Bus::chain([new RebuildIndex(), new PruneIndex()])->dispatch();
                }

                public function sync(): void
                {
                    SyncProfile::dispatchSync();
                }

                public function lock(int $thread): void
                {
                    $this->dispatchSync(LockThread::fromRequest($thread));
                    $this->dispatch('thread-locked');
                }

                public function retry(object $job): void
                {
                    dispatch($job);
                }
            }

            PHP,
        'app/Console/Commands/QueueInvoices.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use App\Jobs\SendInvoice;
            use Illuminate\Console\Command;

            class QueueInvoices extends Command
            {
                protected $signature = 'invoices:queue';

                public function handle(): void
                {
                    dispatch(new SendInvoice(2));
                }
            }

            PHP,
        'routes/web.php' => <<<'PHP'
            <?php

            use App\Http\Controllers\InvoiceController;
            use Illuminate\Support\Facades\Route;

            Route::post('/invoices', [InvoiceController::class, 'store']);
            Route::post('/reindex', [InvoiceController::class, 'reindex']);
            Route::post('/sync', [InvoiceController::class, 'sync']);
            Route::post('/lock/{thread}', [InvoiceController::class, 'lock']);

            PHP,
        'tests/Feature/InvoiceTest.php' => <<<'PHP'
            <?php

            namespace Tests\Feature;

            use App\Jobs\SendInvoice;

            class InvoiceTest
            {
                public function testQueues(): void
                {
                    SendInvoice::dispatch(3);
                }
            }

            PHP,
    ];

    public function testQueuedJobsAreEntryPointsAndDispatchesAreEdges(): void
    {
        $repo = self::project(self::DEFAULTS);
        $repo->commit('v1');
        $service = self::service($repo);
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        self::assertSame([
            'ep:job:App\Jobs\PruneIndex → App\Jobs\PruneIndex::handle()',
            'ep:job:App\Jobs\RebuildIndex → App\Jobs\RebuildIndex::handle()',
            'ep:job:App\Jobs\SendInvoice → App\Jobs\SendInvoice::handle()',
        ], array_map(static fn(EntryPoint $e): string => $e->id . ' → ' . $e->target->display, $service->reader()->entryPoints($snapshot, 'job')), 'not the abstract base job, the job that is not queued, or the queued mailable');

        self::assertSame([
            'App\Console\Commands\QueueInvoices::handle() → App\Jobs\SendInvoice::handle() proven (dispatch(new App\Jobs\SendInvoice))',
            'App\Http\Controllers\InvoiceController::lock() → App\Jobs\LockThread::handle() inferred ($this->dispatchSync(App\Jobs\LockThread::…))',
            'App\Http\Controllers\InvoiceController::reindex() → App\Jobs\PruneIndex::handle() proven (Bus::chain(new App\Jobs\PruneIndex))',
            'App\Http\Controllers\InvoiceController::reindex() → App\Jobs\RebuildIndex::handle() proven (Bus::chain(new App\Jobs\RebuildIndex))',
            'App\Http\Controllers\InvoiceController::store() → App\Jobs\SendInvoice::handle() proven (App\Jobs\SendInvoice::dispatch())',
            'App\Http\Controllers\InvoiceController::sync() → App\Jobs\SyncProfile::__invoke() proven (App\Jobs\SyncProfile::dispatchSync())',
        ], array_map(static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display . ' ' . $e->strength->value . ' (' . $e->via . ')', $service->reader()->derivedEdges($snapshot, ['job_dispatch'])), 'the dispatch in tests/ is left out; a dispatcher beats `new`');
        self::assertSame(['job_dispatch_dynamic App\Http\Controllers\InvoiceController::retry()'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $service->reader()->issues($snapshot, 'job_dispatch_dynamic')), "not \$this->dispatch('thread-locked'), a browser event");
    }

    public function testAChangeInAJobListsTheJobAndWhatDispatchesIt(): void
    {
        self::assertSame(['ep:command:invoices:queue', 'ep:job:App\Jobs\SendInvoice', 'ep:route:POST:/invoices'], self::reached(['mailer' => "'queued'"]));
        self::assertSame(['ep:route:POST:/sync'], self::reached(['sync' => "'later'"]), 'a job that is not queued runs where it is dispatched');
        self::assertSame(['ep:route:POST:/lock/{thread}'], self::reached(['lock' => 'false']), 'a plain command-bus job');
    }

    public function testAChangeInAHookListsOnlyTheJobThatOverridesIt(): void
    {
        self::assertSame(['ep:job:App\Jobs\RebuildIndex', 'ep:route:POST:/reindex'], self::reached(['rebuild' => "'reindexed'"]), 'not PruneIndex, which inherits the same handle()');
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
        $repo = self::project(self::DEFAULTS);
        $base = $repo->commit('v1');
        self::project([...self::DEFAULTS, ...$changes], $repo);
        $head = $repo->commit('v2');
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $ids = array_values(array_unique(array_map(static fn(ReachedEntryPoint $r): string => $r->entryPoint->id, $result->reached)));
        sort($ids);

        return $ids;
    }
}
