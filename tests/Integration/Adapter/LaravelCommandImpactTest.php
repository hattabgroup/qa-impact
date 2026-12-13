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
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Artisan commands and scheduled tasks as entry points (v0.2 stages L4.1 and L4.2), on both
 * skeletons.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelCommandImpactTest extends TestCase
{
    private const array DEFAULTS = ['signature' => '{--dry-run}', 'mailer' => "'sent'", 'base' => '$this->report()', 'frequency' => "dailyAt('08:00')", 'hook' => ''];

    private const string CONSOLE = <<<'PHP'
        <?php

        use App\Console\Commands\SendInvoices;
        use App\Jobs\Heartbeat;
        use App\Support\Cleanup;
        use Illuminate\Support\Facades\Artisan;
        use Illuminate\Support\Facades\Schedule;

        Artisan::command('shop:about', function () {
            $this->info('A test shop.');
        })->purpose('About the shop')->schedule()->weekly();

        Schedule::command('invoices:send --force')->%s->withoutOverlapping();
        Schedule::command(SendInvoices::class)->hourly();
        Schedule::job(new Heartbeat('ping'))->everyFiveMinutes();
        Schedule::call(new Cleanup)->daily();
        Schedule::call(function () {
            cache()->flush();
        })->sundays();
        Schedule::exec('node /srv/report.js')->daily();
        Schedule::command('model:prune')->daily();
        Schedule::command($command)->daily();

        PHP;

    private const array APP = [
        'app/Console/Commands/SendInvoices.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use App\Billing\InvoiceMailer;
            use Illuminate\Console\Command;

            class SendInvoices extends Command
            {
                protected $signature = 'invoices:send %s';

                protected $description = 'Send the open invoices';

                public function handle(InvoiceMailer $mailer): int
                {
                    $mailer->send();

                    return self::SUCCESS;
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
                    return %s;
                }
            }

            PHP,
        'app/Console/Commands/ReportCommand.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use Illuminate\Console\Command;

            abstract class ReportCommand extends Command
            {
                public function handle(): void
                {
                    %s;
                }

                abstract protected function report(): void;
            }

            PHP,
        'app/Console/Commands/SalesReport.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            class SalesReport extends ReportCommand
            {
                protected $name = 'reports:sales';

                protected function report(): void
                {
                    %s
                }
            }

            PHP,
        'app/Console/Commands/Prune.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use Illuminate\Console\Command;
            use Symfony\Component\Console\Attribute\AsCommand;

            #[AsCommand(name: 'app:prune|prune')]
            class Prune extends Command
            {
                public function __invoke(): void
                {
                }
            }

            PHP,
        'app/Console/Commands/Computed.php' => <<<'PHP'
            <?php

            namespace App\Console\Commands;

            use Illuminate\Console\Command;

            class Computed extends Command
            {
                protected $signature = self::PREFIX . ':run';

                public function handle(): void
                {
                }
            }

            PHP,
        'tests/Feature/CommandTest.php' => <<<'PHP'
            <?php

            namespace Tests\Feature;

            use Illuminate\Console\Command;

            class FakeCommand extends Command
            {
                protected $signature = 'test:fake';

                public function handle(): void
                {
                }
            }

            PHP,
        'app/Jobs/Heartbeat.php' => <<<'PHP'
            <?php

            namespace App\Jobs;

            class Heartbeat
            {
                public function __construct(private string $message)
                {
                }

                public function handle(): void
                {
                }
            }

            PHP,
        'app/Support/Cleanup.php' => <<<'PHP'
            <?php

            namespace App\Support;

            class Cleanup
            {
                public function __invoke(): void
                {
                }
            }

            PHP,
        'app/Models/Product.php' => <<<'PHP'
            <?php

            namespace App\Models;

            class Product
            {
                protected $name = 'not a command';
            }

            PHP,
    ];

    public function testCommandsOfEverySourceAreEntryPoints(): void
    {
        [$entryPoints, $issues] = self::index(self::project(self::DEFAULTS, LaravelSkeleton::modern()));

        $lines = array_map(static fn(EntryPoint $e): string => $e->id . ' → ' . $e->target->display . ' ' . $e->strength->value . ' (' . $e->via . ')', $entryPoints);
        self::assertSame([
            'ep:command:app:prune → App\Console\Commands\Prune::__invoke() proven (name app:prune)',
            'ep:command:invoices:send → App\Console\Commands\SendInvoices::handle() proven (signature invoices:send {--dry-run})',
            'ep:command:reports:sales → App\Console\Commands\SalesReport::handle() proven (name reports:sales)',
        ], array_values(array_filter($lines, static fn(string $l): bool => !str_starts_with($l, 'ep:command:shop:about'))), 'the abstract base command, the model and the command in tests/ are not commands');
        $closure = array_values(array_filter($entryPoints, static fn(EntryPoint $e): bool => 'ep:command:shop:about' === $e->id));
        self::assertCount(1, $closure);
        self::assertStringStartsWith('closure:', $closure[0]->target->display, 'the Artisan::command() closure in routes/console.php');
        self::assertSame(['routes/console.php', 'signature shop:about'], [$closure[0]->location->path, $closure[0]->via]);

        self::assertSame(['command_name_dynamic App\Console\Commands\Computed'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $issues));
    }

    public function testScheduledTasksTargetWhatTheyRun(): void
    {
        [$entryPoints, $issues] = self::index(self::project(self::DEFAULTS, LaravelSkeleton::modern()), 'schedule');

        $lines = array_map(static fn(EntryPoint $e): string => $e->id . ' → ' . $e->target->display . ' (' . $e->via . ')', $entryPoints);
        $closures = array_values(array_filter($lines, static fn(string $l): bool => str_starts_with($l, 'ep:schedule:call:closure:') || str_starts_with($l, 'ep:schedule:command:shop:about')));
        self::assertSame([
            'ep:schedule:call:App\Support\Cleanup::__invoke → App\Support\Cleanup::__invoke() (daily())',
            "ep:schedule:command:invoices:send → App\\Console\\Commands\\SendInvoices::handle() (arguments --force; dailyAt('08:00')->withoutOverlapping() | hourly())",
            'ep:schedule:job:App\Jobs\Heartbeat → App\Jobs\Heartbeat::handle() (everyFiveMinutes())',
        ], array_values(array_diff($lines, $closures)), 'the command by name and by class is one task; exec and model:prune run no indexed code');
        self::assertCount(2, $closures);
        self::assertStringEndsWith('(sundays())', $closures[0]);
        self::assertMatchesRegularExpression('/^ep:schedule:command:shop:about → closure:\S+ \(weekly\(\)\)$/', $closures[1], 'Artisan::command()->schedule() runs the closure command');

        self::assertSame(['schedule_target_dynamic routes/console.php:22'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $issues));
    }

    public function testTheConsoleKernelSchedule(): void
    {
        $repo = self::project(self::DEFAULTS, LaravelSkeleton::classic())
            ->write('routes/console.php', "<?php\n")
            ->write('app/Console/Kernel.php', <<<'PHP'
                <?php

                namespace App\Console;

                use App\Jobs\Heartbeat;
                use Illuminate\Console\Scheduling\Schedule;
                use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

                class Kernel extends ConsoleKernel
                {
                    protected function schedule(Schedule $schedule): void
                    {
                        $schedule->command('invoices:send')->weekdays()->at('07:00');
                        $schedule->job(Heartbeat::class)->hourly();
                        $this->other()->command('not:scheduled');
                    }
                }

                PHP);
        [$entryPoints] = self::index($repo, 'schedule');

        self::assertSame([
            "ep:schedule:command:invoices:send weekdays()->at('07:00')",
            'ep:schedule:job:App\Jobs\Heartbeat hourly()',
        ], array_map(static fn(EntryPoint $e): string => $e->id . ' ' . $e->via, $entryPoints));
    }

    public function testAChangeInHandleListsTheCommandAndEveryTaskThatRunsIt(): void
    {
        self::assertSame(['ep:command:invoices:send', 'ep:schedule:command:invoices:send'], self::reached(['mailer' => "'queued'"]));
    }

    public function testAFrequencyChangeMakesTheTaskChanged(): void
    {
        $result = self::analyze(['frequency' => "dailyAt('09:00')"]);

        self::assertSame(['ep:ep:schedule:command:invoices:send@head entry_point_changed'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::ENTRY_POINT === $s->origin))));
        self::assertSame(['ep:schedule:command:invoices:send'], self::ids($result));
    }

    public function testAClassicApplicationHasTheSameCommands(): void
    {
        [$entryPoints] = self::index(self::project(self::DEFAULTS, LaravelSkeleton::classic()));

        self::assertContains('ep:command:invoices:send', array_map(static fn(EntryPoint $e): string => $e->id, $entryPoints));
        self::assertContains('ep:command:reports:sales', array_map(static fn(EntryPoint $e): string => $e->id, $entryPoints));
    }

    public function testAChangeReachedFromHandleListsTheCommand(): void
    {
        self::assertSame(['ep:command:invoices:send', 'ep:schedule:command:invoices:send'], self::reached(['mailer' => "'queued'"]));
        self::assertSame(['ep:command:reports:sales'], self::reached(['base' => '$this->report(); $this->info(\'done\')']), 'the inherited handle()');
        self::assertSame(['ep:command:reports:sales'], self::reached(['hook' => '$this->info(\'sales\');']), 'a hook the inherited handle() calls');
    }

    public function testASignatureChangeMakesTheCommandChanged(): void
    {
        $result = self::analyze(['signature' => '{--dry-run} {--limit=100}']);

        self::assertSame(['ep:ep:command:invoices:send@head entry_point_changed'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::ENTRY_POINT === $s->origin))));
        // The task that runs it too: it calls the command with arguments the signature must accept.
        self::assertSame(['ep:command:invoices:send', 'ep:schedule:command:invoices:send'], self::ids($result));
    }

    /**
     * @param array<string, string> $values
     */
    private static function project(array $values, TempGitRepo $repo): TempGitRepo
    {
        foreach (self::APP as $path => $code) {
            $repo->write($path, match ($path) {
                'app/Console/Commands/SendInvoices.php' => \sprintf($code, $values['signature']),
                'app/Billing/InvoiceMailer.php' => \sprintf($code, $values['mailer']),
                'app/Console/Commands/ReportCommand.php' => \sprintf($code, $values['base']),
                'app/Console/Commands/SalesReport.php' => \sprintf($code, $values['hook']),
                default => $code,
            });
        }

        return $repo->write('routes/console.php', \sprintf(self::CONSOLE, $values['frequency']));
    }

    /**
     * @return array{list<EntryPoint>, list<Issue>}
     */
    private static function index(TempGitRepo $repo, string $kind = 'command'): array
    {
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        return [$service->reader()->entryPoints($snapshot, $kind), array_values(array_filter($service->reader()->issues($snapshot), static fn(Issue $i): bool => str_starts_with($i->code, $kind . '_')))];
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
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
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
