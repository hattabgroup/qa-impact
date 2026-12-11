<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Dashboard;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\TestCases\Generator;
use QaImpact\TestCases\Renderer;
use QaImpact\TestCases\Settings;
use QaImpact\Tests\Support\FakeWriter;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Unit\Store\ReportStoreTest;

#[RequiresPhpExtension('pdo_sqlite')]
final class DashboardTest extends TestCase
{
    private const string HOSTILE = '<script>alert(1)</script> "quoted" & more';

    private ReportStore $store;
    private StoredReport $report;
    private Dashboard $dashboard;

    protected function setUp(): void
    {
        $this->store = ReportStore::create(TempDirectory::create());
        $json = ReportStoreTest::json(['deployment' => ['environment' => 'dev', 'deliveries' => [
            ['id' => 'mr:7', 'merge_request' => 'shop/web!7', 'branch' => 'x', 'title' => self::HOSTILE, 'commits' => [ReportStoreTest::HEAD]],
        ]]]);
        $document = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document));
        $markdown = (new MarkdownRenderer())->render($document);
        $this->report = $this->store->add('shop', $json, $markdown, [['sha' => ReportStoreTest::HEAD, 'subject' => 'Discount <b>now</b>']]);
        $this->dashboard = new Dashboard($this->store);
    }

    public function testTheListLinksEveryReport(): void
    {
        $response = $this->dashboard->handle('GET', '/');

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<a href="/r/shop/' . $this->report->id . '">2026-01-12 09:00</a>', $response->body);
        self::assertStringContainsString('<td class="mono">0c8df11..44b6088</td>', $response->body);
        self::assertStringContainsString('<option value="dev">dev</option>', $response->body);
        self::assertStringContainsString('1 report(s)', $response->body);
    }

    public function testSearchKeepsTheTermsAndSaysWhenNothingMatches(): void
    {
        self::assertStringContainsString('/r/shop/', $this->dashboard->handle('GET', '/?q=discount')->body);
        self::assertStringContainsString('/r/shop/', $this->dashboard->handle('GET', '/?q=%217')->body, '!7');

        $none = $this->dashboard->handle('GET', '/?q=%22%3E%3Cscript%3E&status=partial')->body;
        self::assertStringContainsString('No report matches.', $none);
        self::assertStringContainsString('value="&quot;&gt;&lt;script&gt;"', $none, 'the search term is escaped');
        self::assertStringContainsString('<option value="partial" selected>', $none);
    }

    public function testTheReportPageShowsItsCommitsAndTheReportWithProjectTextEscaped(): void
    {
        $response = $this->dashboard->handle('GET', '/r/shop/' . $this->report->id);

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<td>Discount &lt;b&gt;now&lt;/b&gt;</td>', $response->body);
        self::assertStringContainsString('shop/web!7 &lt;script&gt;alert(1)&lt;/script&gt;', $response->body);
        self::assertStringNotContainsString('<script>', $response->body);
        self::assertStringContainsString('<a id="ep:cron:acme_sales_reprice"></a>', $response->body, 'the report itself, as HTML');
        self::assertStringContainsString('href="/r/shop/' . $this->report->id . '/qa-impact.json"', $response->body);
        $policy = $response->allHeaders()['Content-Security-Policy'];
        self::assertStringContainsString("default-src 'none'", $policy);
        self::assertStringNotContainsString('script-src', $policy, 'no script may run, whatever a report contains');
    }

    public function testTheFilesDownload(): void
    {
        $json = $this->dashboard->handle('GET', '/r/shop/' . $this->report->id . '/qa-impact.json');
        self::assertSame([200, 'application/json'], [$json->status, $json->contentType]);
        self::assertSame(file_get_contents($this->store->file($this->report, 'qa-impact.json')), $json->body);

        $markdown = $this->dashboard->handle('GET', '/r/shop/' . $this->report->id . '/qa-impact.md');
        self::assertStringStartsWith('text/markdown', $markdown->contentType);

        $html = $this->dashboard->handle('GET', '/r/shop/' . $this->report->id . '/qa-impact.html');
        self::assertStringStartsWith('<!DOCTYPE html>', $html->body);
        self::assertStringContainsString('<style>', $html->body, 'one page that opens offline');
        self::assertStringContainsString("style-src 'unsafe-inline'", $html->allHeaders()['Content-Security-Policy']);
    }

    public function testEverythingElseIsNotFoundOrNotAllowed(): void
    {
        foreach (['/r/shop/nope', '/r/other/' . $this->report->id, '/r/shop/' . $this->report->id . '/index.sqlite', '/r/..%2F..%2Fetc/passwd', '/index.sqlite', '/reports/shop'] as $path) {
            self::assertSame(404, $this->dashboard->handle('GET', $path)->status, $path);
        }
        self::assertSame(405, $this->dashboard->handle('POST', '/')->status);
        self::assertSame(405, $this->dashboard->handle('POST', '/r/shop/' . $this->report->id)->status);
        self::assertSame(405, $this->dashboard->handle('GET', '/r/shop/' . $this->report->id . '/test-cases')->status);
        self::assertSame(404, $this->dashboard->handle('GET', '/r/shop/' . $this->report->id . '/test-cases.json')->status, 'none yet');
        self::assertSame(200, $this->dashboard->handle('GET', '/style.css')->status);
    }

    public function testAnEmptyStoreSaysHowToAddReports(): void
    {
        $body = (new Dashboard(ReportStore::create(TempDirectory::create())))->handle('GET', '/')->body;

        self::assertStringContainsString('No reports yet.', $body);
        self::assertStringContainsString('--store=', $body);
    }

    public function testWithoutAPasswordThereIsNoButtonAndNothingStarts(): void
    {
        $launched = [];
        $dashboard = new Dashboard($this->store, Settings::fromEnvironment(['ANTHROPIC_API_KEY' => 'sk']), static function (StoredReport $r) use (&$launched): void {
            $launched[] = $r;
        });

        self::assertStringNotContainsString('Test cases', $dashboard->handle('GET', '/r/shop/' . $this->report->id)->body);
        $response = $dashboard->handle('POST', '/r/shop/' . $this->report->id . '/test-cases', ['password' => '']);
        self::assertSame(403, $response->status);
        self::assertStringContainsString('not enabled on this dashboard', $response->body);
        self::assertSame([], $launched);
    }

    public function testTheRightPasswordStartsOneGeneration(): void
    {
        $launched = [];
        $dashboard = $this->generating($launched);
        $url = '/r/shop/' . $this->report->id;

        $page = $dashboard->handle('GET', $url)->body;
        self::assertStringContainsString('<form class="generate" method="post" action="' . $url . '/test-cases">', $page);
        self::assertStringContainsString('<button type="submit">Generate test cases</button>', $page);
        self::assertStringContainsString('to Anthropic (model claude-opus-5-5)', $page);

        $response = $dashboard->handle('POST', $url . '/test-cases', ['password' => 'secret'], ['host' => 'qa.local:5555', 'origin' => 'http://qa.local:5555']);
        self::assertSame(303, $response->status);
        self::assertSame($url . '#test-cases', $response->headers['Location']);
        self::assertCount(1, $launched);
        self::assertSame('generating', $this->store->testCaseStatus($this->report)['state'] ?? null);

        $page = $dashboard->handle('GET', $url)->body;
        self::assertStringContainsString('<meta http-equiv="refresh" content="10">', $page, 'the page follows the generation without script');
        self::assertStringContainsString('Writing the test cases since', $page);
        self::assertStringNotContainsString('<form class="generate"', $page);

        $again = $dashboard->handle('POST', $url . '/test-cases', ['password' => 'secret'], ['sec-fetch-site' => 'same-origin']);
        self::assertSame(409, $again->status);
        self::assertStringContainsString('being written already', $again->body);
        self::assertCount(1, $launched);
    }

    public function testAWrongPasswordOrAnotherSiteStartsNothing(): void
    {
        $launched = [];
        $dashboard = $this->generating($launched);
        $url = '/r/shop/' . $this->report->id . '/test-cases';

        $wrong = $dashboard->handle('POST', $url, ['password' => 'guess'], ['sec-fetch-site' => 'same-origin']);
        self::assertSame(403, $wrong->status);
        self::assertStringContainsString('Wrong password.', $wrong->body);
        foreach ([['sec-fetch-site' => 'cross-site'], ['host' => 'qa.local:5555', 'origin' => 'https://evil.example'], ['host' => 'qa.local', 'origin' => 'null']] as $headers) {
            $response = $dashboard->handle('POST', $url, ['password' => 'secret'], $headers);
            self::assertSame(403, $response->status, (string) json_encode($headers));
            self::assertStringContainsString('must be sent from this dashboard', $response->body);
        }
        self::assertSame([], $launched);
        self::assertNull($this->store->testCaseStatus($this->report));
    }

    public function testSavedTestCasesAreShownDownloadedAndReplacedOnlyWhenTicked(): void
    {
        $document = (new Generator(new FakeWriter([FakeWriter::answer(['ep:cron:acme_sales_reprice'], 'Watch <b>prices</b>.')])))->generate($this->report, json_decode((string) file_get_contents($this->store->file($this->report, 'qa-impact.json')), true, flags: \JSON_THROW_ON_ERROR));
        $this->store->saveTestCases($this->report, (string) json_encode($document), Renderer::markdown($document), Renderer::csv($document));
        $launched = [];
        $dashboard = $this->generating($launched);
        $url = '/r/shop/' . $this->report->id;

        $page = $dashboard->handle('GET', $url)->body;
        self::assertStringContainsString('3 test case(s), written by claude-opus-5-5', $page);
        self::assertStringContainsString('happy check of ep:cron:acme_sales_reprice', $page);
        self::assertStringContainsString('Watch &lt;b&gt;prices&lt;/b&gt;.', $page);
        self::assertStringContainsString('href="' . $url . '/test-cases.csv"', $page);
        self::assertStringContainsString('<input type="checkbox" name="replace" value="1" required> Replace the 3 saved test case(s)', $page);
        self::assertStringContainsString('<a href="' . $url . '#test-cases">Yes</a>', $dashboard->handle('GET', '/')->body, 'the list shows which reports have test cases');

        $csv = $dashboard->handle('GET', $url . '/test-cases.csv');
        self::assertSame(200, $csv->status);
        self::assertSame('text/csv; charset=utf-8', $csv->contentType);
        self::assertStringStartsWith('attachment;', $csv->headers['Content-Disposition']);
        self::assertSame('application/json', $dashboard->handle('GET', $url . '/test-cases.json')->contentType);
        self::assertStringStartsWith('text/markdown', $dashboard->handle('GET', $url . '/test-cases.md')->contentType);

        $unticked = $dashboard->handle('POST', $url . '/test-cases', ['password' => 'secret']);
        self::assertSame(409, $unticked->status);
        self::assertStringContainsString('Tick &quot;Replace&quot;', $unticked->body);
        self::assertSame([], $launched);

        self::assertSame(303, $dashboard->handle('POST', $url . '/test-cases', ['password' => 'secret', 'replace' => '1'])->status);
        self::assertCount(1, $launched);
    }

    public function testAFailedGenerationIsShownWithTheButtonToRetry(): void
    {
        $launched = [];
        $dashboard = $this->generating($launched);
        $this->store->startTestCases($this->report);
        $this->store->failTestCases($this->report, 'The API request failed: HTTP 401: invalid <key>');

        $page = $dashboard->handle('GET', '/r/shop/' . $this->report->id)->body;

        self::assertStringContainsString('The last attempt to write test cases failed: The API request failed: HTTP 401: invalid &lt;key&gt;', $page);
        self::assertStringContainsString('<button type="submit">Generate test cases</button>', $page);
        self::assertStringNotContainsString('http-equiv="refresh"', $page);
    }

    /**
     * @param list<StoredReport> $launched
     */
    private function generating(array &$launched): Dashboard
    {
        return new Dashboard($this->store, Settings::fromEnvironment(['QA_IMPACT_GENERATE_PASSWORD' => 'secret']), static function (StoredReport $r) use (&$launched): void {
            $launched[] = $r;
        });
    }
}
