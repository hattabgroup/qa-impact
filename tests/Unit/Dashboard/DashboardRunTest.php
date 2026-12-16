<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Dashboard;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use QaImpact\Tests\Unit\Store\ReportStoreTest;

/**
 * "Run a report": the form, the checks, the fetch from origin, the report that exists already,
 * and the run's page. The site folder is a clone of a local "origin" repository.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class DashboardRunTest extends TestCase
{
    private const array SAME_ORIGIN = ['host' => 'qa.local:5555', 'origin' => 'http://qa.local:5555'];

    private ReportStore $store;
    private Dashboard $dashboard;
    private string $site;
    private string $base;
    private string $head;

    /** @var list<array{string, string}> */
    private array $started = [];

    protected function setUp(): void
    {
        $origin = TempGitRepo::create();
        $this->base = $origin->write('cart.php', "<?php\n")->commit('main: the cart');
        $origin->branch('dev')->branch('ZNB-551')->checkout('ZNB-551');
        $origin->write('look.php', "<?php\n")->commit('ZNB-551: the look');
        $origin->checkout('main');
        $this->site = TempDirectory::create();
        $origin->git('clone', '--quiet', $origin->path, $this->site);
        // Pushed after the site was cloned: only a fetch brings it.
        $origin->checkout('ZNB-551');
        $this->head = $origin->write('look.php', "<?php // v2\n")->commit('ZNB-551: the look, v2');
        $origin->checkout('main');

        $this->store = ReportStore::create(TempDirectory::create());
        $this->dashboard = $this->dashboard();
    }

    public function testTheHomePageLinksTheFormOnlyWhenRunningIsOn(): void
    {
        self::assertStringContainsString('<a class="button" href="/run">Run a report</a>', $this->dashboard->handle('GET', '/')->body);
        self::assertStringNotContainsString('Run a report', (new Dashboard($this->store))->handle('GET', '/')->body);

        $off = (new Dashboard($this->store))->handle('GET', '/run');
        self::assertSame(403, $off->status);
        self::assertStringContainsString('Running reports is not enabled on this dashboard.', $off->body);
        self::assertSame(403, (new Dashboard($this->store))->handle('POST', '/run', ['project' => 'shop', 'branch' => 'ZNB-551', 'target' => 'main', 'password' => 'secret'])->status);
    }

    public function testTheFormOffersTheTargetBranchesOriginHasWithMainFirst(): void
    {
        $page = $this->dashboard->handle('GET', '/run')->body;

        self::assertStringContainsString('<form class="run" method="post" action="/run">', $page);
        self::assertStringContainsString('<input type="hidden" name="project" value="shop">', $page);
        self::assertStringContainsString('<select name="target" aria-label="Target branch"><option value="main" selected>main</option><option value="dev">dev</option></select>', $page);
        self::assertStringContainsString('name="branch"', $page);
        self::assertStringContainsString('type="password"', $page);
        self::assertStringNotContainsString('Project:', $page, 'no choice with one project');
    }

    public function testSeveralProjectsAreLinksAndAnUnknownOneFallsBackToTheFirst(): void
    {
        $dashboard = $this->dashboard(['shop' => $this->site, 'blog' => $this->site]);

        self::assertStringContainsString('Project: <strong>shop</strong> · <a href="/run?project=blog">blog</a>', $dashboard->handle('GET', '/run')->body);
        self::assertStringContainsString('<input type="hidden" name="project" value="blog">', $dashboard->handle('GET', '/run?project=blog')->body);
        self::assertStringContainsString('<input type="hidden" name="project" value="shop">', $dashboard->handle('GET', '/run?project=nope')->body);
    }

    public function testTheRightPasswordFetchesTheBranchAndStartsOneRun(): void
    {
        $response = $this->post(['branch' => 'ZNB-551', 'target' => 'main']);

        self::assertSame(303, $response->status);
        self::assertCount(1, $this->started);
        [$project, $id] = $this->started[0];
        self::assertSame(['shop', '/run/shop/' . $id], [$project, $response->allHeaders()['Location']]);
        $run = $this->store->runStatus('shop', $id);
        self::assertNotNull($run);
        self::assertSame(
            ['running', $this->site, 'ZNB-551', 'main', $this->head, $this->base, $this->base],
            [$run['state'], $run['repository'], $run['branch'], $run['target'], $run['head'], $run['base'], $run['target_head']],
            'the head is the commit pushed after the clone: the branch was fetched',
        );

        $again = $this->post(['branch' => 'ZNB-551', 'target' => 'dev']);
        self::assertSame(409, $again->status);
        self::assertStringContainsString('A report is running for shop already: <a href="/run/shop/' . $id . '">follow it</a>', $again->body);
        self::assertCount(1, $this->started, 'one run per project at a time');
    }

    public function testAWrongPasswordAnotherSiteOrABadBranchStartNothing(): void
    {
        $wrong = $this->post(['branch' => 'ZNB-551', 'target' => 'main', 'password' => 'guess']);
        self::assertSame(403, $wrong->status);
        self::assertStringContainsString('Wrong password.', $wrong->body);
        self::assertStringContainsString('name="branch" value="ZNB-551"', $wrong->body, 'the form keeps what was typed');
        self::assertStringNotContainsString('guess', $wrong->body);

        $elsewhere = $this->post(['branch' => 'ZNB-551', 'target' => 'main'], ['host' => 'qa.local:5555', 'origin' => 'https://evil.example']);
        self::assertSame(403, $elsewhere->status);
        self::assertStringContainsString('The form must be sent from this dashboard.', $elsewhere->body);

        foreach (['-x', '../main', 'a b', ''] as $branch) {
            $bad = $this->post(['branch' => $branch, 'target' => 'main']);
            self::assertSame(400, $bad->status, $branch);
            self::assertStringContainsString('Enter a branch', $bad->body);
        }
        self::assertSame(400, $this->post(['branch' => 'ZNB-551', 'target' => '--upload-pack=x'])->status);
        self::assertStringContainsString('Choose one of the projects below.', $this->post(['project' => '../etc', 'branch' => 'ZNB-551', 'target' => 'main'])->body);

        $missing = $this->post(['branch' => 'ZNB-999', 'target' => 'main']);
        self::assertSame(400, $missing->status);
        self::assertStringContainsString('There is no branch ZNB-999 on origin.', $missing->body);

        self::assertSame([], $this->started);
        self::assertNull($this->store->currentRun('shop'));
    }

    public function testAReportOfTheSameCommitsIsOfferedFirstAndCanBeRegenerated(): void
    {
        $existing = $this->storeReport();

        $page = $this->post(['branch' => 'ZNB-551', 'target' => 'main']);
        self::assertSame(200, $page->status);
        self::assertStringContainsString(\sprintf('A report for <strong>ZNB-551 → main</strong> (%s..%s) already exists: <a href="/r/shop/%s">open it</a>', substr($this->base, 0, 7), substr($this->head, 0, 7), $existing->id), $page->body);
        self::assertStringContainsString('Do you want to re-generate it?', $page->body);
        self::assertStringContainsString('<input type="hidden" name="regenerate" value="1">', $page->body);
        self::assertStringContainsString('<button type="submit">Re-generate</button>', $page->body);
        self::assertStringNotContainsString('secret', $page->body, 'the password is asked again, never echoed');
        self::assertSame([], $this->started);

        $regenerate = $this->post(['branch' => 'ZNB-551', 'target' => 'main', 'regenerate' => '1']);
        self::assertSame(303, $regenerate->status);
        self::assertCount(1, $this->started);
    }

    public function testTheRunPageReloadsWhileRunningShowsAFailureAndOpensTheReportWhenDone(): void
    {
        $this->post(['branch' => 'ZNB-551', 'target' => 'main']);
        [, $id] = $this->started[0];
        $url = '/run/shop/' . $id;

        $running = $this->dashboard->handle('GET', $url);
        self::assertSame(200, $running->status);
        self::assertStringContainsString('<meta http-equiv="refresh" content="10">', $running->body);
        self::assertStringContainsString('shop · ZNB-551 → main', $running->body);

        file_put_contents($this->store->runFile('shop', $id, 'run.log'), "Indexing…\nanalyze: <b>out of memory</b>\n");
        $this->store->failRun('shop', $id, 'analyze exited with 1: out of memory');
        $failed = $this->dashboard->handle('GET', $url)->body;
        self::assertStringContainsString('The report could not be made: analyze exited with 1: out of memory', $failed);
        self::assertStringContainsString('analyze: &lt;b&gt;out of memory&lt;/b&gt;', $failed, 'the log, escaped');
        self::assertStringContainsString('<a href="/run?project=shop">Try again</a>', $failed);
        self::assertStringNotContainsString('http-equiv="refresh"', $failed);

        $report = $this->storeReport();
        $retry = (string) $this->store->startRun('shop', ['repository' => $this->site, 'branch' => 'ZNB-551', 'target' => 'main', 'head' => $this->head, 'base' => $this->base, 'target_head' => $this->base], time() + 1);
        $this->store->finishRun('shop', $retry, $report);
        $done = $this->dashboard->handle('GET', '/run/shop/' . $retry);
        self::assertSame([303, '/r/shop/' . $report->id], [$done->status, $done->allHeaders()['Location']]);

        self::assertStringContainsString('<dt>Branches</dt><dd>ZNB-551 → main', $this->dashboard->handle('GET', '/r/shop/' . $report->id)->body);
        self::assertStringContainsString('<td>ZNB-551 → main</td>', $this->dashboard->handle('GET', '/')->body, 'the list shows the branches');

        self::assertSame(404, $this->dashboard->handle('GET', '/run/shop/20991231T000000Z-000000000000')->status);
        self::assertSame(405, $this->dashboard->handle('POST', $url)->status);
    }

    /**
     * @param array<string, string> $repositories
     */
    private function dashboard(?array $repositories = null): Dashboard
    {
        return new Dashboard(
            $this->store,
            runs: new RunSettings('secret', $repositories ?? ['shop' => $this->site]),
            startRun: function (string $project, string $id): void {
                $this->started[] = [$project, $id];
            },
        );
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $headers
     */
    private function post(array $form, array $headers = self::SAME_ORIGIN): \QaImpact\Dashboard\Response
    {
        return $this->dashboard->handle('POST', '/run', $form + ['project' => 'shop', 'password' => 'secret'], $headers);
    }

    /** A merge request report of the branch's commits, as a run (or CI) stores it. */
    private function storeReport(): StoredReport
    {
        $document = json_decode(ReportStoreTest::json(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document) && \is_array($document['input']));
        $input = ['mode' => 'merge-request', 'base' => ['ref' => $this->base, 'commit' => $this->base], 'head' => ['ref' => $this->head, 'commit' => $this->head]] + $document['input'];

        return $this->store->add('shop', ReportStoreTest::json(['input' => $input]), "# report\n");
    }
}
