<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * A trace stopped at analysis.max_depth makes the result partial only when the callers beyond the
 * cut reach an entry point the report does not list. Above an entry point there is often only the
 * framework's own dispatch (a queue worker, a front controller, the application): a cut there loses
 * nothing.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class DepthProbeTest extends TestCase
{
    /** SmtpMailer::send() ←binding Mailer::send() ←call SendWelcome::handle() (the entry point) ← Worker::run() ← Kernel::boot() */
    private const int DEPTH_AT_THE_ENTRY_POINT = 2;

    public function testACutAboveAReachedEntryPointLosesNothing(): void
    {
        $doc = $this->analyze(self::project(nightlyCalls: null), self::DEPTH_AT_THE_ENTRY_POINT);

        self::assertSame(['ep:task:SendWelcome'], array_column($doc['entry_points'], 'id'));
        self::assertSame('complete', $doc['status'], 'Worker::run() and Kernel::boot() are no entry points: nothing was cut off');
        self::assertSame([], $doc['truncated']);
    }

    public function testACutThatHidesAnEntryPointNamesIt(): void
    {
        // Nightly::handle() → Worker::run(): two calls beyond the cut, within twice max_depth.
        $doc = $this->analyze(self::project(nightlyCalls: 'Worker'), self::DEPTH_AT_THE_ENTRY_POINT);

        self::assertSame(['ep:task:SendWelcome'], array_column($doc['entry_points'], 'id'), 'Nightly is beyond max_depth');
        self::assertSame('partial', $doc['status']);
        self::assertSame(['truncated'], array_column($doc['partial_reasons'], 'code'));
        self::assertStringContainsString('they reach 1 entry point(s) this report does not list: ep:task:Nightly. Raise analysis.max_depth', $doc['partial_reasons'][0]['message']);
        self::assertSame(['App\Jobs\SendWelcome::handle()'], array_values(array_unique(array_column($doc['truncated'], 'symbol'))));

        $deep = $this->analyze(self::project(nightlyCalls: 'Worker'), 8);
        self::assertSame('complete', $deep['status']);
        self::assertSame(['ep:task:Nightly', 'ep:task:SendWelcome'], array_column($deep['entry_points'], 'id'));
    }

    public function testTheProbeLooksNoFurtherThanTwiceMaxDepth(): void
    {
        // Nightly::handle() → Kernel::boot() → Worker::run(): depth 5, beyond 2 × max_depth.
        $doc = $this->analyze(self::project(nightlyCalls: 'Kernel'), self::DEPTH_AT_THE_ENTRY_POINT);

        self::assertSame('complete', $doc['status']);
        self::assertSame([], $doc['truncated']);
        self::assertSame(['ep:task:Nightly', 'ep:task:SendWelcome'], array_column($this->analyze(self::project(nightlyCalls: 'Kernel'), 8)['entry_points'], 'id'));
    }

    public function testTheProbeDoesNotClimbThroughTestCode(): void
    {
        // Nightly::handle() → tests/Support/Harness::run() → Worker::run(): only test code calls the worker.
        $doc = $this->analyze(self::project(nightlyCalls: 'Harness'), self::DEPTH_AT_THE_ENTRY_POINT);

        self::assertSame('complete', $doc['status'], 'what calls test code is no production entry point');
        self::assertSame([], $doc['truncated']);
    }

    /**
     * @param 'Worker'|'Kernel'|'Harness'|null $nightlyCalls what the Nightly job calls, if there is one
     *
     * @return array{TempGitRepo, string, string}
     */
    private static function project(?string $nightlyCalls): array
    {
        $repo = FakeAdapter::writeProject(TempGitRepo::create())
            ->write('app/Queue/Worker.php', "<?php\nnamespace App\\Queue;\n\nuse App\\Jobs\\SendWelcome;\n\nclass Worker\n{\n    public function __construct(private SendWelcome \$job)\n    {\n    }\n\n    public function run(): string\n    {\n        return \$this->job->handle();\n    }\n}\n")
            ->write('app/Kernel.php', "<?php\nnamespace App;\n\nuse App\\Queue\\Worker;\n\nclass Kernel\n{\n    public function __construct(private Worker \$worker)\n    {\n    }\n\n    public function boot(): string\n    {\n        return \$this->worker->run();\n    }\n}\n");
        if ('Harness' === $nightlyCalls) {
            $repo->write('tests/Support/Harness.php', "<?php\nnamespace Tests\\Support;\n\nuse App\\Queue\\Worker;\n\nclass Harness\n{\n    public function __construct(private Worker \$worker)\n    {\n    }\n\n    public function run(): string\n    {\n        return \$this->worker->run();\n    }\n}\n");
        }
        $callee = ['Worker' => ['App\\Queue\\Worker', 'run'], 'Kernel' => ['App\\Kernel', 'boot'], 'Harness' => ['Tests\\Support\\Harness', 'run']][$nightlyCalls ?? ''] ?? null;
        if (null !== $callee) {
            [$class, $method] = $callee;
            $repo->write('app/Jobs/Nightly.php', "<?php\nnamespace App\\Jobs;\n\nclass Nightly\n{\n    public function __construct(private \\{$class} \$callee)\n    {\n    }\n\n    public function handle(): string\n    {\n        return \$this->callee->{$method}();\n    }\n}\n");
        }
        $base = $repo->commit('v1');
        $head = $repo->write('app/SmtpMailer.php', FakeAdapter::smtpMailer('Welcome'))->commit('v2');

        return [$repo, $base, $head];
    }

    /**
     * @param array{TempGitRepo, string, string} $project
     *
     * @return array<string, mixed>
     */
    private function analyze(array $project, int $maxDepth): array
    {
        [$repo, $base, $head] = $project;
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [FakeAdapter::reference()]));
        $json = JsonWriter::encode((new ImpactAnalyzer($service, $maxDepth, 200))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0));
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $doc = json_decode($json, true);
        \assert(\is_array($doc));

        return $doc;
    }
}
