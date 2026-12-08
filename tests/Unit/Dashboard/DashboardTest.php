<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Dashboard;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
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
        self::assertSame(200, $this->dashboard->handle('GET', '/style.css')->status);
    }

    public function testAnEmptyStoreSaysHowToAddReports(): void
    {
        $body = (new Dashboard(ReportStore::create(TempDirectory::create())))->handle('GET', '/')->body;

        self::assertStringContainsString('No reports yet.', $body);
        self::assertStringContainsString('--store=', $body);
    }
}
