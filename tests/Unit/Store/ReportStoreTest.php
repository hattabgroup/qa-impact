<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Store;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\Tests\Support\TempDirectory;

#[RequiresPhpExtension('pdo_sqlite')]
final class ReportStoreTest extends TestCase
{
    public const string HEAD = '44b6088ba0da659487c2b6c01e35d2c98304cf4d';
    public const string BASE = '0c8df1108e487b8ec035324358d06b3c926abc50';
    private const string EXAMPLE = __DIR__ . '/../../../examples/acme-shop/expected/qa-impact.json';

    public function testAReportIsFiledWithItsFilesAndFacts(): void
    {
        $store = ReportStore::create(TempDirectory::create() . '/store');
        $json = self::json();
        $report = $store->add('shop', $json, "# report\n", [['sha' => self::HEAD, 'subject' => 'v2: 10% discount from 10 items']]);

        self::assertSame('20260112T090000Z-44b6088ba0da', $report->id);
        self::assertSame($json, file_get_contents($store->file($report, 'qa-impact.json')));
        self::assertSame("# report\n", file_get_contents($store->file($report, 'qa-impact.md')));

        $found = $store->find('shop', $report->id);
        self::assertNotNull($found);
        self::assertSame(['complete', 'explicit', null, self::BASE, self::HEAD, 4, 1, 3, false], [$found->status, $found->mode, $found->environment, $found->base, $found->head, $found->entryPoints, $found->scenarios, $found->uncovered, $found->hasTestCases]);
        self::assertSame([['sha' => self::HEAD, 'subject' => 'v2: 10% discount from 10 items', 'merge_request' => null, 'title' => null]], $found->commits);
        self::assertNull($store->find('shop', '../../etc'));
        self::assertNull($store->find('other', $report->id));
    }

    public function testAddingTheSameReportAgainChangesNothingButAnotherReportOfTheSameMomentIsKeptToo(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $first = $store->add('shop', self::json(), '');
        self::assertSame($first->id, $store->add('shop', self::json(), '')->id);

        $other = $store->add('shop', self::json(['status' => 'partial']), '');
        self::assertSame($first->id . '-2', $other->id);
        self::assertSame(2, $store->search(new ReportQuery())['total']);
    }

    public function testSearchFindsAReportByAnyCommitHashMessageOrMergeRequest(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $deployed = $store->add('shop', self::json([
            'input' => ['mode' => 'deployed', 'base' => ['ref' => null, 'commit' => str_repeat('a', 40)], 'head' => ['ref' => null, 'commit' => str_repeat('b', 40)]],
            'run' => ['generated_at' => '2026-12-01T10:00:00Z'],
            'deployment' => ['environment' => 'dev', 'deliveries' => [
                ['id' => 'mr:42', 'merge_request' => 'shop/web!42', 'branch' => 'feature/cart', 'title' => 'Faster cart totals', 'commits' => [str_repeat('c', 40), str_repeat('b', 40)]],
            ]],
        ]), '', [['sha' => str_repeat('b', 40), 'subject' => "Merge branch 'feature/cart' into 'dev'"], ['sha' => str_repeat('c', 40), 'subject' => 'Cache the cart totals']]);
        $explicit = $store->add('blog', self::json(), '', [['sha' => self::HEAD, 'subject' => 'v2: 10% discount from 10 items']]);

        $ids = static fn(string $search, ?string $project = null, ?string $environment = null): array => array_map(
            static fn(StoredReport $r): string => $r->project,
            $store->search(new ReportQuery($search, $project, $environment))['reports'],
        );
        self::assertSame(['shop', 'blog'], $ids(''), 'newest first');
        self::assertSame(['shop'], $ids('cccc'), 'a commit inside the range');
        self::assertSame(['shop'], $ids('BBBBBBB'), 'the head, any case');
        self::assertSame(['shop'], $ids('aaaa'), 'the base');
        self::assertSame(['blog'], $ids('44b6088'));
        self::assertSame(['shop'], $ids('cache totals'), 'every word matches, in any order');
        self::assertSame([], $ids('cache discount'));
        self::assertSame(['shop'], $ids('FASTER cart'), 'merge request title');
        self::assertSame(['shop'], $ids('!42'), 'merge request number');
        self::assertSame(['blog'], $ids('10%'));
        self::assertSame(['blog'], $ids('%'), 'LIKE wildcards are text: only the report with a "%" in a message');
        self::assertSame([], $ids('_'));
        self::assertSame(['shop'], $ids('', environment: 'dev'));
        self::assertSame(['blog'], $ids('', project: 'blog'));
        self::assertSame(['projects' => ['blog', 'shop'], 'environments' => ['dev']], $store->facets());

        $found = $store->find('shop', $deployed->id);
        self::assertNotNull($found);
        self::assertSame('dev', $found->environment);
        self::assertSame(
            [[str_repeat('b', 40), 'shop/web!42', 'Faster cart totals'], [str_repeat('c', 40), 'shop/web!42', 'Faster cart totals']],
            array_map(static fn(array $c): array => [$c['sha'], $c['merge_request'], $c['title']], $found->commits),
        );
        $secondPage = $store->search(new ReportQuery(limit: 1, offset: 1));
        self::assertSame(2, $secondPage['total'], 'the total counts every match, not only the page');
        self::assertSame([$explicit->id], array_map(static fn(StoredReport $r): string => $r->id, $secondPage['reports']));
    }

    public function testACommitOnlyTheDeploymentListsIsKeptWithoutAMessage(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $report = $store->add('shop', self::json(['deployment' => ['environment' => 'dev', 'deliveries' => [
            ['id' => 'push', 'merge_request' => null, 'branch' => null, 'title' => 'Direct pushes', 'commits' => [self::HEAD]],
        ]]]), '');

        self::assertSame([['sha' => self::HEAD, 'subject' => '', 'merge_request' => null, 'title' => 'Direct pushes']], $store->find('shop', $report->id)?->commits);
    }

    public function testInvalidInputIsRefused(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        foreach (['../x', '', 'a b', str_repeat('a', 101)] as $project) {
            try {
                $store->add($project, self::json(), '');
                self::fail('project ' . $project);
            } catch (InvalidInputException $e) {
                self::assertStringContainsString('Invalid project name', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('Not a QA Impact result of schema version 1.x');
        $store->add('shop', '{"schema_version": "2.0"}', '');
    }

    public function testOpeningSomethingThatIsNotAStoreOrANewerOneFails(): void
    {
        $directory = TempDirectory::create();
        try {
            ReportStore::open($directory);
            self::fail('not a store');
        } catch (InvalidInputException $e) {
            self::assertStringContainsString('is not a report store', $e->getMessage());
        }
        ReportStore::create($directory);
        (new \PDO('sqlite:' . $directory . '/index.sqlite'))->exec("UPDATE meta SET value = '99' WHERE key = 'schema_version'");
        $this->expectExceptionMessage('written by a newer QA Impact');
        ReportStore::open($directory);
    }

    public function testOneTestCaseGenerationRunsAtATimeAndItsEndIsRecorded(): void
    {
        $store = ReportStore::create(TempDirectory::create());
        $report = $store->add('shop', self::json(), "# report\n");
        $start = strtotime('2026-12-11T10:00:00Z');

        self::assertNull($store->testCaseStatus($report));
        self::assertTrue($store->startTestCases($report, $start));
        self::assertFalse($store->startTestCases($report, $start + 60), 'a second click while it runs');
        self::assertSame(['state' => 'generating', 'started_at' => '2026-12-11T10:00:00Z', 'error' => null], $store->testCaseStatus($report, $start + 60));

        $store->failTestCases($report, 'The API request failed: HTTP 429');
        self::assertSame(['state' => 'failed', 'started_at' => '2026-12-11T10:00:00Z', 'error' => 'The API request failed: HTTP 429'], $store->testCaseStatus($report));
        self::assertTrue($store->startTestCases($report, $start + 120), 'a failed generation can be retried');

        $stale = $store->testCaseStatus($report, $start + 120 + ReportStore::GENERATION_TIMEOUT + 1);
        self::assertSame('failed', $stale['state'] ?? null, 'a generation whose process died');
        self::assertStringContainsString('stopped without finishing', (string) ($stale['error'] ?? ''));
        self::assertTrue($store->startTestCases($report, $start + 120 + ReportStore::GENERATION_TIMEOUT + 1));

        $store->saveTestCases($report, "{}\n", "# cases\n", "ID\n");
        self::assertNull($store->testCaseStatus($report));
        self::assertTrue($store->find('shop', $report->id)?->hasTestCases);
        self::assertSame("# cases\n", file_get_contents($store->file($report, ReportStore::TEST_CASES_MARKDOWN)));
        self::assertSame("ID\n", file_get_contents($store->file($report, ReportStore::TEST_CASES_CSV)));
        self::assertSame(self::json(), file_get_contents($store->file($report, 'qa-impact.json')), 'the report itself is untouched');
    }

    public function testProjectNamesComeFromDirectoryNames(): void
    {
        self::assertSame('shop', ReportStore::projectName('/var/www/shop/'));
        self::assertSame('my-shop.com', ReportStore::projectName('/srv/my shop.com'));
        self::assertSame('project', ReportStore::projectName('/'));
    }

    /**
     * The acme-shop example's result, with $changes merged in.
     *
     * @param array<string, mixed> $changes
     */
    public static function json(array $changes = []): string
    {
        $document = json_decode((string) file_get_contents(self::EXAMPLE), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document));

        return json_encode(array_replace($document, $changes), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . "\n";
    }
}
