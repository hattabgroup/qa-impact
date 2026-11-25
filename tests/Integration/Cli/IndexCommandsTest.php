<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmePricingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

/**
 * End-to-end tests of the index:* commands, run as subprocesses.
 */
#[CoversNothing]
#[RequiresPhpExtension('pdo_sqlite')]
final class IndexCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';
    private const int SIGKILL = 9;

    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testBuildThenWarmBuildThenCallersAndVerify(): void
    {
        $repo = AcmePricingFixture::create();
        $cache = TempDirectory::create();
        $common = ['--repo=' . $repo->path, '--cache-dir=' . $cache];

        $cold = $this->cli(['index:build', '--rev=v2', ...$common]);
        $warm = $this->cli(['index:build', '--rev=v2', ...$common]);
        $callers = $this->cli(['index:callers', 'Acme\Pricing\Calculator::total()', '--rev=v2', ...$common]);
        $verify = $this->cli(['index:verify', '--rev=v2', ...$common]);

        self::assertSame(ExitCode::Complete->value, $cold->getExitCode(), $cold->getErrorOutput());
        self::assertMatchesRegularExpression('/^Snapshot 1 of v2 \([0-9a-f]{7}\) complete: 2 files, 2 PHP \(2 parsed, 0 reused\), \d+ symbols, 4 edges, 0 unresolved, vendor: none, [\d.]+ s$/m', $cold->getOutput());
        self::assertMatchesRegularExpression('/\(0 parsed, 2 reused\)/', $warm->getOutput());
        self::assertStringContainsString('An identical snapshot was already indexed; nothing was parsed.', $warm->getOutput());
        self::assertSame(ExitCode::Complete->value, $callers->getExitCode(), $callers->getErrorOutput());
        self::assertStringContainsString("Declared: src/Pricing/Calculator.php:11-19\n1 direct caller(s)/reference(s):\n  call          inferred Acme\\Pricing\\Cart::checkout()  src/Pricing/Cart.php:16  (via property \$calculator)", $callers->getOutput());
        self::assertSame(ExitCode::Complete->value, $verify->getExitCode(), $verify->getErrorOutput());
        self::assertMatchesRegularExpression('/^Snapshot 1 of v2 \([0-9a-f]{7}\) equals a clean rebuild/', $verify->getOutput());
    }

    public function testVerifyDetectsACorruptedSnapshot(): void
    {
        $repo = AcmePricingFixture::create();
        $cache = TempDirectory::create();
        $common = ['--repo=' . $repo->path, '--cache-dir=' . $cache];
        $this->cli(['index:build', ...$common]);
        $pdo = new \PDO('sqlite:' . $cache . '/index.sqlite');
        $pdo->exec("UPDATE edge SET line = line + 100 WHERE dst_key = 'acme\\pricing\\calculator::total()'");

        $process = $this->cli(['index:verify', ...$common]);

        self::assertSame(ExitCode::InternalError->value, $process->getExitCode());
        self::assertStringContainsString('differs from a clean rebuild (18 dump lines cached, 18 rebuilt)', $process->getErrorOutput());
        self::assertStringContainsString("cached: edge\tsrc/Pricing/Cart.php\t116\t", $process->getErrorOutput(), 'the corrupted edge is shown');
    }

    public function testVerifyWithoutSnapshotIsAnInputError(): void
    {
        $repo = AcmePricingFixture::create();

        $process = $this->cli(['index:verify', '--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create()]);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertStringContainsString('The index has no snapshot of HEAD', $process->getErrorOutput());
    }

    public function testSecondWriterTimesOutWithExitCodeFive(): void
    {
        $repo = AcmePricingFixture::create();
        $cache = TempDirectory::create();
        $lock = fopen($cache . '/index.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, \LOCK_EX), 'the test holds the writer lock');

        $started = microtime(true);
        $process = $this->cli(['index:build', '--repo=' . $repo->path, '--cache-dir=' . $cache, '--lock-timeout=1']);
        $elapsed = microtime(true) - $started;
        flock($lock, \LOCK_UN);
        fclose($lock);

        self::assertSame(ExitCode::Transient->value, $process->getExitCode());
        self::assertStringContainsString('Another QA Impact process is writing the index', $process->getErrorOutput());
        self::assertStringContainsString('(waited 1 s)', $process->getErrorOutput());
        self::assertGreaterThanOrEqual(1.0, $elapsed);
    }

    public function testKilledBuildLeavesNoCompleteSnapshotAndTheNextBuildRecovers(): void
    {
        $repo = TempGitRepo::create();
        for ($i = 1; $i <= 40; ++$i) {
            $repo->write(\sprintf('src/Class%02d.php', $i), "<?php\nnamespace Acme;\nclass Class{$i} { public function run(): void {} }\n");
        }
        $repo->commit('forty classes');
        $cache = TempDirectory::create();
        $args = [\PHP_BINARY, self::BIN, '--no-ansi', 'index:build', '--repo=' . $repo->path, '--cache-dir=' . $cache];

        $build = new Process($args, null, ['QA_IMPACT_TEST_THROTTLE_MS' => '100']);
        $build->start();
        $deadline = microtime(true) + 20;
        while (microtime(true) < $deadline && $this->queryCount($cache, "SELECT count(*) FROM snapshot WHERE status = 'building'") < 1) {
            usleep(50_000);
        }
        usleep(300_000); // let it extract a few files
        $build->signal(self::SIGKILL);
        $build->wait();

        self::assertSame(1, $this->queryCount($cache, "SELECT count(*) FROM snapshot WHERE status = 'building'"), 'killed mid-build');
        self::assertSame(0, $this->queryCount($cache, "SELECT count(*) FROM snapshot WHERE status = 'complete'"));

        $retry = new Process($args);
        $retry->setTimeout(60);
        $retry->run();

        self::assertSame(ExitCode::Complete->value, $retry->getExitCode(), $retry->getErrorOutput());
        self::assertSame(0, $this->queryCount($cache, "SELECT count(*) FROM snapshot WHERE status = 'building'"), 'interrupted snapshot removed');
        self::assertSame(1, $this->queryCount($cache, "SELECT count(*) FROM snapshot WHERE status = 'complete'"));
        // Fact sets are committed in batches of 200 files; a killed batch is rolled back as a whole.
        self::assertMatchesRegularExpression('/: 40 files, 40 PHP \(\d+ parsed, \d+ reused\)/', $retry->getOutput());
    }

    public function testStatusAndGc(): void
    {
        $repo = AcmePricingFixture::create();
        $cache = TempDirectory::create();
        $common = ['--repo=' . $repo->path, '--cache-dir=' . $cache];
        $this->cli(['index:build', '--rev=v1', ...$common]);
        $this->cli(['index:build', '--rev=v2', ...$common]);

        $status = $this->cli(['index:status', ...$common]);
        $gc = $this->cli(['index:gc', '--keep=1', ...$common]);

        self::assertMatchesRegularExpression('/2 snapshot\(s\)\n  #2 .*complete .*\n  #1 .*complete/', $status->getOutput());
        // v1's Calculator.php facts, plus v1's (empty) Magento derived set: derived facts are keyed by snapshot content.
        self::assertSame("Kept 1 snapshot(s); deleted 1 snapshot(s) and 2 unused fact set(s).\n", $gc->getOutput());
    }

    private function queryCount(string $cache, string $sql): int
    {
        if (!is_file($cache . '/index.sqlite')) {
            return 0;
        }
        try {
            $pdo = new \PDO('sqlite:' . $cache . '/index.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);

            $statement = $pdo->query($sql);

            return false === $statement ? 0 : (int) $statement->fetchColumn();
        } catch (\PDOException) {
            return 0; // schema not created yet
        }
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, '--no-ansi', ...$args], null, ['COLUMNS' => '200']);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }
}
