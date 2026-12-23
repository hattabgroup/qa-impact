<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\PhpunitXmlCoverageFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class AnalyzeCommandTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    /** @var list<string> */
    private static array $common = [];

    public static function setUpBeforeClass(): void
    {
        $repo = AcmeShopFixture::create();
        self::$common = ['--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2'];
    }

    public function testWritesJsonAndMarkdownIntoTheOutputDirectory(): void
    {
        $out = TempDirectory::create() . '/report';
        $process = $this->cli(['analyze', ...self::$common, '--out=' . $out]);

        self::assertMatchesRegularExpression('/^QA Impact [0-9a-f]{7}\.\.[0-9a-f]{7}: complete, 6 entry point\(s\), 1 changed symbol\(s\), 0 scenario\(s\) to run, 6 entry point\(s\) without a scenario\nWrote .*qa-impact\.json\nWrote .*qa-impact\.md\n$/', $process->getOutput());
        $doc = json_decode((string) file_get_contents($out . '/qa-impact.json'), true);
        self::assertSame('complete', $doc['status']);
        self::assertCount(6, $doc['entry_points']);

        $markdown = (string) file_get_contents($out . '/qa-impact.md');
        self::assertStringContainsString('**Status: COMPLETE** · 0 scenario(s) to run · 6 entry point(s) without a scenario · 6 entry point(s) reached · 1 changed symbol(s)', $markdown);
        self::assertStringContainsString('<a id="ep:cron:acme_checkout_reminder"></a>', $markdown);
        // Every finding id in the JSON has an anchor in the Markdown.
        foreach ([...array_column($doc['entry_points'], 'id'), ...array_column($doc['changed_symbols'], 'id')] as $id) {
            self::assertStringContainsString('<a id="' . htmlspecialchars($id, \ENT_QUOTES) . '"></a>', $markdown);
        }
    }

    public function testPrintsTheReportAndIsReproducible(): void
    {
        $env = ['SOURCE_DATE_EPOCH' => '1767225600'];
        $first = $this->cli(['analyze', ...self::$common, '--format=json'], env: $env)->getOutput();
        $second = $this->cli(['analyze', ...self::$common, '--format=json'], env: $env)->getOutput();

        self::assertSame($first, $second);
        self::assertStringContainsString('"generated_at": "2026-01-01T00:00:00Z"', $first);
        self::assertStringStartsWith('# QA Impact — ', $this->cli(['analyze', ...self::$common])->getOutput());
    }

    public function testPartialResultExits3AndStillWritesTheFiles(): void
    {
        $out = TempDirectory::create();
        $process = $this->cli(['analyze', ...self::$common, '--set', 'analysis.max_depth=1', '--out=' . $out], ExitCode::Partial->value);

        self::assertStringContainsString(': PARTIAL,', $process->getOutput());
        self::assertFileExists($out . '/qa-impact.json');
        self::assertStringContainsString('> **Partial result.**', (string) file_get_contents($out . '/qa-impact.md'));
    }

    public function testInvalidInputExits2(): void
    {
        self::assertStringContainsString('Unsupported --format "text"', $this->cli(['analyze', ...self::$common, '--format=text'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('Pass --base', $this->cli(['analyze', '--repo=' . substr(self::$common[0], 7)], ExitCode::InvalidInput->value)->getErrorOutput());
    }

    public function testTestCoverageLinksTheTestsThatRanTheChange(): void
    {
        $repo = substr(self::$common[0], 7);
        $head = (string) file_get_contents($repo . '/' . AcmeShopFixture::DEFAULT_GREETER);
        $lines = array_fill_keys(range(1, substr_count($head, "\n") + 1), ['Acme\Greeting\Test\Api\GreetingApiTest::testGreets']);
        $coverage = PhpunitXmlCoverageFixture::write(TempDirectory::create() . '/coverage-xml', '/ci/app/code', [
            substr(AcmeShopFixture::DEFAULT_GREETER, \strlen('app/code/')) => ['sha1' => sha1($head), 'lines' => $lines],
        ]);

        $json = $this->cli(['analyze', ...self::$common, '--set', 'tests.coverage_xml=' . $coverage, '--format=json'])->getOutput();
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $doc = json_decode($json, true);
        self::assertSame('1.3', $doc['schema_version']);
        self::assertSame(['test:phpunit:Acme\Greeting\Test\Api\GreetingApiTest'], array_column($doc['tests'], 'id'));

        $error = $this->cli(['analyze', ...self::$common, '--set', 'tests.coverage_xml=' . TempDirectory::create()], ExitCode::InvalidInput->value)->getErrorOutput();
        self::assertStringContainsString('Test coverage', $error);
    }

    public function testAMergeRequestResultMatchesTheSchema(): void
    {
        $json = $this->cli(['analyze', ...\array_slice(self::$common, 0, 2), '--mr', '--target=v1', '--head=v2', '--format=json'])->getOutput();

        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        self::assertStringContainsString('"mode": "merge-request"', $json, 'the schema once said merge_request');
    }

    /** Exit codes CI acts on (ci/gitlab/qa-impact.gitlab-ci.yml): 4 deepens the clone, 5 retries. */
    public function testMissingHistoryExits4(): void
    {
        $clone = AcmeShopFixture::create()->shallowClone(1, branch: 'main');

        $process = $this->cli(['analyze', '--repo=' . $clone->path, '--cache-dir=' . TempDirectory::create(), '--base=HEAD~1', '--head=HEAD'], ExitCode::HistoryUnavailable->value);

        self::assertStringContainsString('is not available in this shallow clone', $process->getErrorOutput());
    }

    public function testIndexLockTimeoutExits5(): void
    {
        $cache = TempDirectory::create();
        $lock = fopen($cache . '/index.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, \LOCK_EX), 'another job is writing the index');

        $process = $this->cli(['analyze', ...\array_slice(self::$common, 0, 1), '--cache-dir=' . $cache, '--base=v1', '--head=v2', '--lock-timeout=1'], ExitCode::Transient->value);
        flock($lock, \LOCK_UN);
        fclose($lock);

        self::assertStringContainsString('Another QA Impact process is writing the index', $process->getErrorOutput());
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     */
    private function cli(array $args, int $expectedExit = 0, array $env = []): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args], null, $env);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
