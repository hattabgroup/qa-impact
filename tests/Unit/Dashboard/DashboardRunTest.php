<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Dashboard;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Dashboard\Dashboard;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Store\ReportStore;
use QaImpact\Store\RunKind;
use QaImpact\Store\StoredReport;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use QaImpact\Tests\Unit\Store\ReportStoreTest;
use Symfony\Component\Process\Process;

/**
 * "Run a report": the form, the checks, the fetch from origin, the report that exists already,
 * and the run's page. The site folder is a clone of a local "origin" repository.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class DashboardRunTest extends TestCase
{
    private const array SAME_ORIGIN = ['host' => 'qa.local:5555', 'origin' => 'http://qa.local:5555'];

    private TempGitRepo $origin;
    private ReportStore $store;
    private Dashboard $dashboard;
    private string $site;
    private string $base;
    private string $head;

    /** @var list<array{string, string}> */
    private array $started = [];

    protected function setUp(): void
    {
        $origin = $this->origin = TempGitRepo::create();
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

    public function testEachChoiceHasItsOwnForm(): void
    {
        $branch = $this->dashboard->handle('GET', '/run')->body;
        self::assertStringContainsString('Compare: <strong>Branch</strong> · <a href="/run?project=shop&amp;compare=commit">One commit</a> · <a href="/run?project=shop&amp;compare=range">From … to …</a>', $branch);
        self::assertStringNotContainsString('name="commit"', $branch);

        $commit = $this->dashboard->handle('GET', '/run?project=shop&compare=commit')->body;
        self::assertStringContainsString('<input type="hidden" name="compare" value="commit">', $commit);
        self::assertStringContainsString('<label>Commit <input type="text" name="commit" value="" placeholder="e.g. c1bcf97" aria-label="Commit" required autofocus></label>', $commit);
        self::assertStringContainsString('<a href="/run?project=shop">Branch</a>', $commit);
        self::assertStringNotContainsString('name="branch"', $commit);

        $range = $this->dashboard->handle('GET', '/run?compare=range')->body;
        foreach (['name="from"', 'name="to"', '<input type="checkbox" name="include_from" value="1">'] as $field) {
            self::assertStringContainsString($field, $range);
        }
        self::assertStringContainsString('name="branch"', $this->dashboard->handle('GET', '/run?compare=nope')->body);

        $several = $this->dashboard(['shop' => $this->site, 'blog' => $this->site])->handle('GET', '/run?compare=range')->body;
        self::assertStringContainsString('<a href="/run?project=blog&amp;compare=range">blog</a>', $several, 'another project keeps the choice');
    }

    public function testOneCommitIsComparedWithItsFirstParent(): void
    {
        $parent = trim($this->origin->git('rev-parse', $this->head . '~1'));

        // The commit was pushed after the clone, so it has to be fetched.
        self::assertSame([RunKind::Commit, 'commit ' . substr($this->head, 0, 7), $parent, $this->head], $this->started(['compare' => 'commit', 'commit' => substr($this->head, 0, 8)]));
        self::assertSame([RunKind::Commit, 'commit ' . substr($this->head, 0, 7), $parent, $this->head], $this->started(['compare' => 'commit', 'commit' => strtoupper($this->head)]));

        $main = $this->origin->write('other.php', "<?php\n")->commit('main: another file');
        $merge = $this->origin->merge('ZNB-551', 'Merge ZNB-551');
        self::assertSame([RunKind::Commit, 'commit ' . substr($merge, 0, 7), $main, $merge], $this->started(['compare' => 'commit', 'commit' => $merge]), 'a merge: what it brought into main');
    }

    public function testARangeComparesCommitsBranchesAndTags(): void
    {
        $first = trim($this->origin->git('rev-parse', $this->head . '~1'));
        $this->origin->git('tag', 'v1.0.0', $this->base);
        $this->origin->git('tag', '--annotate', '--message=release', 'v1.1.0', $first);
        $this->origin->git('branch', 'release/1.1', $this->base);
        $range = fn(string $from, string $to, string $include = ''): array => $this->started(['compare' => 'range', 'from' => $from, 'to' => $to, 'include_from' => $include]);

        self::assertSame([RunKind::Range, substr($this->base, 0, 7) . '..' . substr($this->head, 0, 7), $this->base, $this->head], $range($this->base, $this->head), 'commit to commit');
        self::assertSame([RunKind::Range, 'v1.0.0..v1.1.0', $this->base, $first], $range('v1.0.0', 'v1.1.0'), 'tag to tag');
        self::assertSame([RunKind::Range, 'v1.1.0..ZNB-551', $first, $this->head], $range('v1.1.0', 'ZNB-551'), 'tag to branch');
        self::assertSame([RunKind::Range, 'release/1.1..v1.1.0', $this->base, $first], $range('release/1.1', 'v1.1.0'), 'branch to tag');
        self::assertSame([RunKind::Range, 'v1.1.0^..ZNB-551', $this->base, $this->head], $range('v1.1.0', 'ZNB-551', '1'), 'with the first commit');
        self::assertSame([RunKind::Range, 'v1.1.0^..v1.1.0', $this->base, $first], $range('v1.1.0', 'v1.1.0', '1'), 'only the first commit');
    }

    public function testARangeThatStartsOnAMergedBranchAsksFirst(): void
    {
        // Like a feature branch cut from main and merged into dev, which is ahead of main.
        $this->origin->checkout('dev');
        $this->origin->write('one.php', "<?php\n")->commit('dev: one');
        $before = $this->origin->write('two.php', "<?php\n")->commit('dev: two');
        $this->origin->git('checkout', '--quiet', '-b', 'ASB-827', 'main');
        $feature = $this->origin->write('rule.php', "<?php\n")->commit('ASB-827: the rule');
        $this->origin->checkout('dev');
        $merge = $this->origin->merge('ASB-827', 'Merge <ASB-827> into dev');
        $head = $this->origin->write('rule.php', "<?php // v2\n")->commit('ASB-827: v2');
        $this->origin->checkout('main');
        $form = ['compare' => 'range', 'from' => substr($feature, 0, 8), 'to' => 'dev'];

        $page = $this->post($form);
        self::assertSame(200, $page->status);
        self::assertStringContainsString(\sprintf('<strong>%s</strong> was made on another branch, and came in with the merge %s (Merge &lt;ASB-827&gt; into dev). This range therefore also has 2 commit(s) that were there before that merge: 4 in all.', substr($feature, 0, 7), substr($merge, 0, 7)), $page->body);
        self::assertStringContainsString(\sprintf('start at <strong>%s</strong>, the commit just before the merge: 3 commit(s).', substr($before, 0, 7)), $page->body);
        self::assertStringContainsString(\sprintf('<button type="submit" name="use_from" value="%s">', $before), $page->body);
        self::assertStringContainsString('<button type="submit" name="keep_from" value="1">Run it anyway</button>', $page->body);
        self::assertStringNotContainsString('secret', $page->body);
        self::assertSame([], $this->started);
        self::assertStringContainsString('<strong>ASB-827 (' . substr($feature, 0, 7) . ')</strong>', $this->post(['from' => 'ASB-827'] + $form)->body, 'a branch is named with its commit');
        self::assertStringContainsString('Check the starting point', $this->post($form + ['include_from' => '1'])->body);

        $short = substr($before, 0, 7);
        self::assertSame([RunKind::Range, $short . '..dev', $before, $head], $this->started($form + ['include_from' => '1', 'use_from' => $before]), 'before the merge, without its own changes');
        self::assertSame([RunKind::Range, substr($feature, 0, 8) . '..dev', $feature, $head], $this->started($form + ['keep_from' => '1']));

        // A start on dev itself, or on a branch that missed nothing, needs no question.
        self::assertSame($merge, $this->started(['from' => $merge] + $form)[2]);
        self::assertSame($before, $this->started(['from' => $before] + $form)[2]);
        $this->origin->git('checkout', '--quiet', '-b', 'ASB-828', 'dev');
        $late = $this->origin->write('late.php', "<?php\n")->commit('ASB-828');
        $this->origin->checkout('dev');
        $this->origin->merge('ASB-828', 'Merge ASB-828 into dev');
        $this->origin->checkout('main');
        self::assertSame($late, $this->started(['from' => $late] + $form)[2]);

        self::assertSame(403, $this->post($form + ['use_from' => $before, 'password' => 'guess'])->status);
        self::assertSame(400, $this->post($form + ['use_from' => '--all'])->status);
    }

    public function testARunAnywayAnswerIsKeptWhenTheReportExists(): void
    {
        $this->storeReport('explicit');
        $page = $this->post(['compare' => 'range', 'from' => $this->base, 'to' => 'ZNB-551', 'keep_from' => '1']);

        self::assertStringContainsString('<input type="hidden" name="keep_from" value="1">', $page->body, 're-generating does not ask again');
    }

    public function testADivergedRangeRunsWithANotice(): void
    {
        $main = $this->origin->write('hotfix.php', "<?php\n")->commit('main: a hotfix');

        self::assertSame([RunKind::Range, 'main..ZNB-551', $main, $this->head], $this->started(['compare' => 'range', 'from' => 'main', 'to' => 'ZNB-551'], finish: false));
        $id = (string) $this->store->currentRun('shop');
        self::assertStringContainsString('show up as undone', $this->dashboard->handle('GET', '/run/shop/' . $id)->body);

        $report = $this->storeReport('explicit');
        $this->store->finishRun('shop', $id, $report);
        $page = $this->dashboard->handle('GET', '/r/shop/' . $report->id)->body;
        self::assertStringContainsString('<dt>Compared</dt><dd>main..ZNB-551', $page);
        self::assertStringContainsString('show up as undone', $page);
        self::assertStringContainsString('<td>main..ZNB-551</td>', $this->dashboard->handle('GET', '/')->body);
    }

    public function testACommitOrRangeThatCannotBeComparedStartsNothing(): void
    {
        $this->origin->git('tag', 'v1.0.0', $this->base);
        $refused = [
            [['compare' => 'commit', 'commit' => 'HEAD~1'], 'Enter a commit hash'],
            [['compare' => 'commit', 'commit' => 'abc12'], 'at least its first 7 characters'],
            [['compare' => 'commit', 'commit' => 'main'], 'Enter a commit hash'],
            [['compare' => 'commit', 'commit' => '--all'], 'Enter a commit hash'],
            [['compare' => 'commit', 'commit' => '0123456789'], 'There is no commit 0123456789 on the branches of origin.'],
            [['compare' => 'commit', 'commit' => $this->base], substr($this->base, 0, 7) . ' is the first commit of the repository'],
            [['compare' => 'range', 'from' => 'v1.0.0', 'to' => ''], 'Enter a commit hash, a branch or a tag in To'],
            [['compare' => 'range', 'from' => 'main~1', 'to' => 'main'], 'Enter a commit hash, a branch or a tag in From'],
            [['compare' => 'range', 'from' => '--upload-pack=x', 'to' => 'main'], 'Enter a commit hash, a branch or a tag in From'],
            [['compare' => 'range', 'from' => 'v9.9.9', 'to' => 'main'], 'There is no branch or tag v9.9.9 on origin, and it is not a commit hash.'],
            [['compare' => 'range', 'from' => 'v1.0.0', 'to' => 'main'], 'v1.0.0 and main are the same commit'],
            [['compare' => 'range', 'from' => 'ZNB-551', 'to' => 'v1.0.0'], 'v1.0.0 is older than ZNB-551. Swap them'],
        ];
        foreach ($refused as [$form, $message]) {
            $page = $this->post($form);
            self::assertSame(400, $page->status, $message);
            self::assertStringContainsString($message, $page->body);
            self::assertStringContainsString('name="compare" value="' . $form['compare'] . '"', $page->body, 'the form keeps the choice');
        }
        self::assertStringContainsString('name="from" value="ZNB-551"', $this->post(['compare' => 'range', 'from' => 'ZNB-551', 'to' => 'v1.0.0'])->body, 'and what was typed');

        self::assertSame(403, $this->post(['compare' => 'commit', 'commit' => $this->head, 'password' => 'guess'])->status);
        self::assertSame(403, $this->post(['compare' => 'commit', 'commit' => $this->head], ['host' => 'qa.local:5555', 'origin' => 'https://evil.example'])->status);
        self::assertSame([], $this->started);
        self::assertNull($this->store->currentRun('shop'));
    }

    public function testAShallowFolderSaysThatTheParentIsMissing(): void
    {
        $clone = $this->origin->shallowClone(1, 'ZNB-551');
        $page = $this->dashboard(['shop' => $clone->path])->handle('POST', '/run', ['project' => 'shop', 'password' => 'secret', 'compare' => 'commit', 'commit' => $this->head], self::SAME_ORIGIN);

        self::assertSame(400, $page->status);
        self::assertStringContainsString('which is a shallow clone', $page->body);
    }

    public function testAnExplicitReportOfTheSameCommitsIsOfferedAndCanBeRegenerated(): void
    {
        $this->storeReport();
        $existing = $this->storeReport('explicit');
        $form = ['compare' => 'range', 'from' => $this->base, 'to' => 'ZNB-551'];

        $page = $this->post($form);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('already exists: <a href="/r/shop/' . $existing->id . '">open it</a>', $page->body, 'not the merge request report');
        self::assertStringContainsString('<input type="hidden" name="compare" value="range">', $page->body);
        self::assertStringContainsString('<input type="hidden" name="to" value="ZNB-551">', $page->body);
        self::assertSame([], $this->started);

        self::assertSame(303, $this->post($form + ['regenerate' => '1'])->status);
        $id = (string) $this->store->currentRun('shop');
        $this->store->failRun('shop', $id, 'no');
        self::assertStringContainsString('<a href="/run?project=shop&amp;compare=range">Try again</a>', $this->dashboard->handle('GET', '/run/shop/' . $id)->body);
    }

    public function testFetchingLeavesTheFolderAsItIs(): void
    {
        $git = fn(string ...$args): string => (new Process(['git', ...$args], $this->site))->mustRun()->getOutput();
        $before = [$git('rev-parse', 'HEAD'), $git('branch', '--list'), $git('tag', '--list'), $git('status', '--porcelain')];
        $this->origin->git('tag', 'v1.0.0', $this->base);

        $this->started(['compare' => 'range', 'from' => 'v1.0.0', 'to' => 'ZNB-551']);
        $this->started(['compare' => 'commit', 'commit' => $this->head]);

        self::assertSame($before, [$git('rev-parse', 'HEAD'), $git('branch', '--list'), $git('tag', '--list'), $git('status', '--porcelain')]);
    }

    /**
     * Sends the form, which must start a run, and ends that run so that the next one can start.
     *
     * @param array<string, string> $form
     *
     * @return array{RunKind, string, string, string} kind, label, base, head
     */
    private function started(array $form, bool $finish = true): array
    {
        $response = $this->post($form);
        self::assertSame(303, $response->status, $response->body);
        $id = (string) $this->store->currentRun('shop');
        $run = $this->store->runStatus('shop', $id);
        self::assertNotNull($run);
        if ($finish) {
            $this->store->failRun('shop', $id, 'ended by the test');
        }

        return [$run['kind'], $run['label'], $run['base'], $run['head']];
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

    /** A report of the branch's commits, as a run (or CI, or the command line) stores it. */
    private function storeReport(string $mode = 'merge-request'): StoredReport
    {
        $document = json_decode(ReportStoreTest::json(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document) && \is_array($document['input']));
        $input = ['mode' => $mode, 'base' => ['ref' => $this->base, 'commit' => $this->base], 'head' => ['ref' => $this->head, 'commit' => $this->head]] + $document['input'];

        return $this->store->add('shop', ReportStoreTest::json(['input' => $input]), "# report\n");
    }
}
