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
 * Artisan commands as entry points (v0.2 stage L4.1), on both skeletons.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelCommandImpactTest extends TestCase
{
    private const array DEFAULTS = ['signature' => '{--dry-run}', 'mailer' => "'sent'", 'base' => '$this->report()'];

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
            'ep:command:reports:sales → App\Console\Commands\ReportCommand::handle() proven (name reports:sales)',
        ], array_values(array_filter($lines, static fn(string $l): bool => !str_starts_with($l, 'ep:command:shop:about'))), 'the abstract base command, the model and the command in tests/ are not commands');
        $closure = array_values(array_filter($entryPoints, static fn(EntryPoint $e): bool => 'ep:command:shop:about' === $e->id));
        self::assertCount(1, $closure);
        self::assertStringStartsWith('closure:', $closure[0]->target->display, 'the Artisan::command() closure in routes/console.php');
        self::assertSame(['routes/console.php', 'signature shop:about'], [$closure[0]->location->path, $closure[0]->via]);

        self::assertSame(['command_name_dynamic App\Console\Commands\Computed'], array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject, $issues));
    }

    public function testAClassicApplicationHasTheSameCommands(): void
    {
        [$entryPoints] = self::index(self::project(self::DEFAULTS, LaravelSkeleton::classic()));

        self::assertContains('ep:command:invoices:send', array_map(static fn(EntryPoint $e): string => $e->id, $entryPoints));
        self::assertContains('ep:command:reports:sales', array_map(static fn(EntryPoint $e): string => $e->id, $entryPoints));
    }

    public function testAChangeReachedFromHandleListsTheCommand(): void
    {
        self::assertSame(['ep:command:invoices:send'], self::reached(['mailer' => "'queued'"]));
        self::assertSame(['ep:command:reports:sales'], self::reached(['base' => '$this->report(); $this->info(\'done\')']), 'the inherited handle()');
    }

    public function testASignatureChangeMakesTheCommandChanged(): void
    {
        $result = self::analyze(['signature' => '{--dry-run} {--limit=100}']);

        self::assertSame(['ep:ep:command:invoices:send@head entry_point_changed'], array_map(static fn(Seed $s): string => $s->id . ' ' . $s->change, array_values(array_filter($result->seeds, static fn(Seed $s): bool => Seed::ENTRY_POINT === $s->origin))));
        self::assertSame(['ep:command:invoices:send'], self::ids($result));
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
                default => $code,
            });
        }

        return $repo;
    }

    /**
     * @return array{list<EntryPoint>, list<Issue>}
     */
    private static function index(TempGitRepo $repo): array
    {
        $repo->commit('v1');
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $snapshot = $service->snapshotFor($service->resolve('HEAD'));

        return [$service->reader()->entryPoints($snapshot, 'command'), array_values(array_filter($service->reader()->issues($snapshot), static fn(Issue $i): bool => str_starts_with($i->code, 'command_')))];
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
