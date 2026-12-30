<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Branches;
use QaImpact\Dashboard\Dashboard;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Store\ReportStore;
use QaImpact\Store\RunKind;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

/**
 * "Run a report" end to end: the branch ZNB-1 (v2 of the acme shop) against main (v1), fetched
 * into a clone, analysed by reports:run and kept in the store with its branches.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ReportsRunCommandTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    private static TempGitRepo $origin;
    private static string $site;
    private static string $cache;

    public static function setUpBeforeClass(): void
    {
        self::$origin = AcmeShopFixture::create();
        self::$origin->branch('ZNB-1', 'v2')->checkout('ZNB-1');
        self::$origin->git('branch', '--force', 'main', 'v1');
        self::$site = TempDirectory::create();
        self::$origin->git('clone', '--quiet', '--branch=main', self::$origin->path, self::$site);
        self::$cache = TempDirectory::create();
    }

    public function testTheRunAnalysesTheBranchAgainstItsTargetAndKeepsTheReportWithItsBranches(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $commits = (new Branches(self::$site))->fetch('ZNB-1', 'main');
        self::assertSame([trim(self::$origin->git('rev-parse', 'v2')), trim(self::$origin->git('rev-parse', 'v1'))], [$commits['head'], $commits['base']]);
        $id = (string) $store->startRun('acme', ['repository' => self::$site, 'branch' => 'ZNB-1', 'target' => 'main', 'head' => $commits['head'], 'base' => $commits['base'], 'target_head' => $commits['target']]);

        $run = $this->cli(['reports:run', '--store=' . $store->directory, '--run=acme/' . $id]);
        self::assertStringContainsString('Running the report for ZNB-1 → main', $run->getOutput());
        self::assertMatchesRegularExpression('#Stored as acme/\d{8}T\d{6}Z-[0-9a-f]{12}\.#', $run->getOutput());

        $status = $store->runStatus('acme', $id);
        self::assertNotNull($status);
        self::assertSame(['done', null], [$status['state'], $status['error']]);
        $report = $store->find('acme', (string) $status['report']);
        self::assertNotNull($report);
        self::assertSame(['merge-request', $commits['base'], $commits['head']], [$report->mode, $report->base, $report->head]);
        self::assertGreaterThan(0, $report->entryPoints);
        self::assertSame(['kind' => RunKind::Branch, 'label' => 'ZNB-1 → main', 'diverged' => false], $store->runInfo($report));
        self::assertFileExists($store->runFile('acme', $id, 'out/qa-impact.json'));
        self::assertSame($report->id, $store->findRange('acme', 'merge-request', $commits['base'], $commits['head'])?->id, 'the next request finds it');
    }

    public function testACommitAndARangeAreComparedAsAnExplicitPair(): void
    {
        $branches = new Branches(self::$site);
        $head = trim(self::$origin->git('rev-parse', 'v2'));
        $requests = [
            ['kind' => RunKind::Commit, 'label' => 'commit ' . substr($head, 0, 7)] + $branches->fetchCommit($head),
            ['kind' => RunKind::Range, 'label' => 'v1..ZNB-1'] + $branches->fetchRange('v1', 'ZNB-1'),
        ];
        foreach ($requests as $request) {
            $store = ReportStore::create(TempDirectory::create());
            $id = (string) $store->startRun('acme', ['repository' => self::$site] + $request);

            $run = $this->cli(['reports:run', '--store=' . $store->directory, '--run=acme/' . $id]);
            self::assertStringContainsString('Running the report for ' . $request['label'], $run->getOutput());
            $report = $store->find('acme', (string) ($store->runStatus('acme', $id)['report'] ?? null));
            self::assertNotNull($report);
            self::assertSame(['explicit', $request['base'], $head], [$report->mode, $report->base, $report->head]);
            self::assertGreaterThan(0, $report->entryPoints);
            self::assertSame(['kind' => $request['kind'], 'label' => $request['label'], 'diverged' => false], $store->runInfo($report));
        }
    }

    public function testAFailedAnalysisFailsTheRunWithItsReason(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $missing = str_repeat('1', 40);
        $id = (string) $store->startRun('acme', ['repository' => self::$site, 'branch' => 'gone', 'target' => 'main', 'head' => $missing, 'base' => $missing, 'target_head' => $missing]);

        $this->cli(['reports:run', '--store=' . $store->directory, '--run=acme/' . $id], expectSuccess: false);

        $status = $store->runStatus('acme', $id);
        self::assertSame('failed', $status['state'] ?? null);
        self::assertStringContainsString('analyze exited with 2', (string) ($status['error'] ?? ''));
    }

    public function testTheDashboardStartsTheRunInTheBackground(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        putenv('QA_IMPACT_CACHE_DIR=' . self::$cache);
        try {
            $dashboard = new Dashboard($store, runs: new RunSettings('secret', ['acme' => self::$site]));
            $response = $dashboard->handle('POST', '/run', ['project' => 'acme', 'branch' => 'ZNB-1', 'target' => 'main', 'password' => 'secret']);
            self::assertSame(303, $response->status, $response->body);
            $location = $response->allHeaders()['Location'];
            self::assertStringStartsWith('/run/acme/', $location);
            $id = substr($location, \strlen('/run/acme/'));

            for ($waited = 0; $waited < 120 && 'running' === ($store->runStatus('acme', $id)['state'] ?? null); ++$waited) {
                sleep(1);
            }
            self::assertSame('done', $store->runStatus('acme', $id)['state'] ?? null, (string) @file_get_contents($store->runFile('acme', $id, 'run.log')));
            self::assertStringStartsWith('/r/acme/', $dashboard->handle('GET', '/run/acme/' . $id)->allHeaders()['Location']);
        } finally {
            putenv('QA_IMPACT_CACHE_DIR');
        }
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, bool $expectSuccess = true): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args], env: ['QA_IMPACT_CACHE_DIR' => self::$cache]);
        $process->setTimeout(300);
        $process->run();
        if ($expectSuccess) {
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        } else {
            self::assertNotSame(0, $process->getExitCode());
        }

        return $process;
    }
}
