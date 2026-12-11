<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\Command\ReportsTestCasesCommand;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\TransientException;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\Tests\Support\FakeWriter;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Unit\Store\ReportStoreTest;
use QaImpact\Tests\Unit\TestCases\GeneratorTest;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
final class ReportsTestCasesCommandTest extends TestCase
{
    private ReportStore $store;
    private StoredReport $report;

    protected function setUp(): void
    {
        $this->store = ReportStore::create(TempDirectory::create());
        $this->report = $this->store->add('shop', ReportStoreTest::json(), "# report\n");
    }

    public function testTheTestCasesAreSavedInTheReport(): void
    {
        $tester = $this->generate(new FakeWriter([FakeWriter::answer(GeneratorTest::ENTRY_POINTS)]));

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Saved 12 test case(s) from claude-opus-5-5 in ', $tester->getDisplay());
        $json = (string) file_get_contents($this->store->file($this->report, ReportStore::TEST_CASES_JSON));
        SchemaAssert::valid(SchemaAssert::TEST_CASES, $json);
        self::assertSame(hash('sha256', ReportStoreTest::json()), json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['report']['result_sha256']);
        self::assertStringContainsString('### TC-001 · Happy path', (string) file_get_contents($this->store->file($this->report, ReportStore::TEST_CASES_MARKDOWN)));
        self::assertTrue($this->store->find('shop', $this->report->id)?->hasTestCases);

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('already has test cases. Pass --replace');
        $this->generate(new FakeWriter([]));
    }

    public function testReplaceWritesNewOnes(): void
    {
        $this->generate(new FakeWriter([FakeWriter::answer(GeneratorTest::ENTRY_POINTS)]));
        $this->generate(new FakeWriter([FakeWriter::answer(['ep:cron:acme_sales_reprice'])]), ['--replace' => true]);

        self::assertCount(3, json_decode((string) file_get_contents($this->store->file($this->report, ReportStore::TEST_CASES_JSON)), true, flags: \JSON_THROW_ON_ERROR)['test_cases']);
    }

    public function testAFailureIsRecordedForTheDashboard(): void
    {
        $this->store->startTestCases($this->report);
        try {
            $this->generate(new FakeWriter([new TransientException('The API request failed: HTTP 529')]), ['--claimed' => true]);
            self::fail('No exception');
        } catch (TransientException) {
        }

        self::assertSame(['failed', 'The API request failed: HTTP 529'], [$this->store->testCaseStatus($this->report)['state'] ?? null, $this->store->testCaseStatus($this->report)['error'] ?? null]);
        self::assertFalse($this->store->find('shop', $this->report->id)?->hasTestCases);
    }

    public function testWithoutAProviderTheCommandSaysWhatIsMissing(): void
    {
        $process = new Process([\PHP_BINARY, __DIR__ . '/../../../bin/qa-impact', 'reports:test-cases', '--store=' . $this->store->directory, '--report=shop/' . $this->report->id], env: ['QA_IMPACT_AI_PROVIDER' => 'openai-compatible', 'QA_IMPACT_AI_BASE_URL' => '', 'QA_IMPACT_AI_MODEL' => '']);
        $process->run();

        self::assertSame(2, $process->getExitCode());
        self::assertStringContainsString('QA_IMPACT_AI_BASE_URL is required', $process->getErrorOutput() . $process->getOutput());
        self::assertSame('failed', $this->store->testCaseStatus($this->report)['state'] ?? null);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generate(FakeWriter $writer, array $options = []): CommandTester
    {
        $tester = new CommandTester(new ReportsTestCasesCommand($writer));
        $tester->execute(['--store' => $this->store->directory, '--report' => 'shop/' . $this->report->id] + $options);

        return $tester;
    }
}
