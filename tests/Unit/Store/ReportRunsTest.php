<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Store;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Store\ReportStore;
use QaImpact\Tests\Support\TempDirectory;

#[RequiresPhpExtension('pdo_sqlite')]
final class ReportRunsTest extends TestCase
{
    private const int NOW = 1765880520; // 2025-12-16T10:22:00Z

    /** @var array{repository: string, branch: string, target: string, head: string, base: string, target_head: string} */
    private const array REQUEST = [
        'repository' => '/srv/shop', 'branch' => 'ZNB-551', 'target' => 'main',
        'head' => ReportStoreTest::HEAD, 'base' => ReportStoreTest::BASE, 'target_head' => ReportStoreTest::BASE,
    ];

    public function testFindRangeFindsTheNewestReportOfTheSameCommitsAndMode(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $input = ['mode' => 'merge-request', 'base' => ['ref' => 'b', 'commit' => ReportStoreTest::BASE], 'head' => ['ref' => 'h', 'commit' => ReportStoreTest::HEAD], 'target' => null];
        $older = $store->add('shop', self::json($input, '2026-01-12T09:00:00Z'), '');
        $newer = $store->add('shop', self::json($input, '2026-01-13T09:00:00Z'), '');
        $explicit = $store->add('shop', ReportStoreTest::json(), '');

        self::assertSame($newer->id, $store->findRange('shop', 'merge-request', ReportStoreTest::BASE, ReportStoreTest::HEAD)?->id);
        self::assertNotSame($older->id, $newer->id);
        self::assertSame($explicit->id, $store->findRange('shop', 'explicit', ReportStoreTest::BASE, ReportStoreTest::HEAD)?->id);
        self::assertNull($store->findRange('shop', 'merge-request', ReportStoreTest::HEAD, ReportStoreTest::BASE), 'base and head swapped');
        self::assertNull($store->findRange('blog', 'merge-request', ReportStoreTest::BASE, ReportStoreTest::HEAD), 'another project');
    }

    public function testOneRunAtATimePerProjectUntilItEndsOrTimesOut(): void
    {
        $store = ReportStore::create(TempDirectory::create());

        $id = $store->startRun('shop', self::REQUEST, self::NOW);
        self::assertSame('20251216T102200Z-44b6088ba0da', $id);
        self::assertSame(['state' => 'running', 'started_at' => '2025-12-16T10:22:00Z', 'finished_at' => null, 'report' => null, 'error' => null] + self::REQUEST, $store->runStatus('shop', $id, self::NOW + 60));
        self::assertSame($id, $store->currentRun('shop', self::NOW + 60));
        self::assertNull($store->startRun('shop', self::REQUEST, self::NOW + 60), 'one runs already');
        self::assertNotNull($store->startRun('blog', self::REQUEST, self::NOW + 60), 'another project may run');

        $late = self::NOW + ReportStore::RUN_TIMEOUT + 1;
        self::assertSame('failed', $store->runStatus('shop', $id, $late)['state'] ?? null);
        self::assertStringContainsString('ran for more than 60 minutes', (string) $store->runStatus('shop', $id, $late)['error']);
        self::assertNull($store->currentRun('shop', $late));
        self::assertNotNull($store->startRun('shop', self::REQUEST, $late), 'a run that hangs does not block the next one');
    }

    public function testAFinishedRunPointsAtItsReportAndTheReportKnowsItsBranches(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $report = $store->add('shop', ReportStoreTest::json(), '');
        self::assertNull($store->runInfo($report));

        $id = (string) $store->startRun('shop', self::REQUEST, self::NOW);
        $store->finishRun('shop', $id, $report, self::NOW + 90);

        $status = $store->runStatus('shop', $id, self::NOW + 90);
        self::assertSame(['done', '2025-12-16T10:23:30Z', $report->id, null], [$status['state'] ?? null, $status['finished_at'] ?? null, $status['report'] ?? null, $status['error'] ?? null]);
        self::assertSame(['branch' => 'ZNB-551', 'target' => 'main'], $store->runInfo($report));
        self::assertNull($store->currentRun('shop', self::NOW + 90));
    }

    public function testARunThatTookLongerThanTheTimeoutStillEndsAsDone(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $report = $store->add('shop', ReportStoreTest::json(), '');
        $id = (string) $store->startRun('shop', self::REQUEST, self::NOW);
        $late = self::NOW + ReportStore::RUN_TIMEOUT + 100;
        $store->finishRun('shop', $id, $report, $late);

        $status = $store->runStatus('shop', $id, $late);
        self::assertNotNull($status);
        self::assertSame(['done', null], [$status['state'], $status['error']]);
    }

    public function testAFailedRunKeepsItsError(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $id = (string) $store->startRun('shop', self::REQUEST, self::NOW);
        $store->failRun('shop', $id, 'analyze exited with 2: Unknown revision', self::NOW + 5);

        $status = $store->runStatus('shop', $id);
        self::assertSame(['failed', 'analyze exited with 2: Unknown revision', 'ZNB-551'], [$status['state'] ?? null, $status['error'] ?? null, $status['branch'] ?? null]);
        self::assertSame($store->directory . '/runs/shop/' . $id . '/run.log', $store->runFile('shop', $id, 'run.log'));
    }

    public function testUnknownOrInvalidRunsAreNotFound(): void
    {
        $store = ReportStore::create(TempDirectory::create());

        foreach ([['shop', '20251216T102200Z-44b6088ba0da'], ['../x', '20251216T102200Z-44b6088ba0da'], ['shop', '../../index.sqlite']] as [$project, $id]) {
            self::assertNull($store->runStatus($project, $id), $project . '/' . $id);
        }
        self::assertNull($store->currentRun('../x'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function json(array $input, string $generatedAt): string
    {
        $document = json_decode(ReportStoreTest::json(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document) && \is_array($document['run']) && \is_array($document['input']));

        return ReportStoreTest::json(['input' => $input + $document['input'], 'run' => ['generated_at' => $generatedAt] + $document['run']]);
    }
}
