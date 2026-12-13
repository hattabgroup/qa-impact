<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Ci;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Ci\MrAttribution;
use QaImpact\Cli\ExitCode;
use QaImpact\Git\ChangeDetector;
use QaImpact\Git\GitRunner;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

/**
 * A deployed branch between two deployments, as GitLab leaves it:
 *
 *   !12 TICKET-1   merged twice (a follow-up), changes DefaultGreeter::greet() → 6 entry points
 *   TICKET-2       merged locally without a merge request, changes Report::build() → cron acme_reports_daily
 *   direct push    a README fix
 *   !14            a squashed merge request: a style sheet, which no trace reaches
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class DeployedRangeTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';
    private const string LESS = AcmeShopFixture::CART . '/view/frontend/web/css/cart.less';

    private static TempGitRepo $repo;

    private static string $cache;

    public static function setUpBeforeClass(): void
    {
        $repo = TempGitRepo::create();
        AcmeShopFixture::writeTo($repo);
        $repo->write(self::LESS, ".cart { color: red; }\n")->write('README.md', "Acme shop\n");
        $repo->commit('v1');
        $repo->tag('deployed-1');

        $repo->branch('TICKET-1')->checkout('TICKET-1');
        $repo->write(AcmeShopFixture::DEFAULT_GREETER, str_replace("return 'Hello ' . \$name;", "return 'Hello, ' . \$name . '.';", $repo->read(AcmeShopFixture::DEFAULT_GREETER)));
        $repo->commit('friendlier greeting');
        $repo->checkout('main')->merge('TICKET-1', "Merge branch 'TICKET-1' into 'main'\n\nFriendlier greeting\n\nSee merge request acme/shop!12");

        $repo->branch('TICKET-2')->checkout('TICKET-2');
        $repo->write(AcmeShopFixture::REPORTS . '/Model/Report.php', str_replace("return ['rows' => 0];", "return ['rows' => 1];", $repo->read(AcmeShopFixture::REPORTS . '/Model/Report.php')));
        $repo->commit('one row');
        $repo->checkout('main')->merge('TICKET-2', "Merge branch 'TICKET-2' into main");

        $repo->write('README.md', "Acme shop.\n");
        $repo->commit('Fix typo');
        $repo->write(self::LESS, ".cart { color: blue; }\n");
        $repo->commit("Cart styles\n\nSee merge request acme/shop!14");

        $repo->checkout('TICKET-1')->write('CHANGELOG.md', "Greeting\n");
        $repo->commit('changelog');
        $repo->checkout('main')->merge('TICKET-1', "Merge branch 'TICKET-1' into 'main'\n\nFriendlier greeting\n\nSee merge request acme/shop!12");
        $repo->tag('deployed-2');

        self::$repo = $repo;
        self::$cache = TempDirectory::create();
    }

    public function testCommitsAreAttributedToMergeRequestsBranchesAndDirectPushes(): void
    {
        $changes = ChangeDetector::forRepository(self::$repo->path)->deployment('deployed-1', 'deployed-2');
        $deliveries = (new MrAttribution(new GitRunner(self::$repo->path)))->attribute($changes);

        self::assertSame('deploy', $changes->mode->value);
        self::assertSame([
            ['mr:acme/shop!12', 'acme/shop!12', 'TICKET-1', 'Friendlier greeting', 2, ['CHANGELOG.md', AcmeShopFixture::DEFAULT_GREETER]],
            ['branch:TICKET-2', null, 'TICKET-2', "Merge branch 'TICKET-2' into main", 1, [AcmeShopFixture::REPORTS . '/Model/Report.php']],
            ['direct-push', null, null, 'Commits pushed without a merge request', 1, ['README.md']],
            ['mr:acme/shop!14', 'acme/shop!14', null, 'Cart styles', 1, [self::LESS]],
        ], array_map(static fn($d): array => [$d->id, $d->mergeRequest, $d->branch, $d->title, \count($d->commits), $d->files], $deliveries), 'in the order they reached the branch; the merge request merged twice is one delivery');
    }

    /**
     * The same kinds of delivery as GitHub leaves them (v0.2 stage L9.4): a merge commit, a squash
     * merge, and a rebase merge, which looks like a direct push.
     */
    public function testGitHubPullRequestsAreAttributedByTheirMergeAndSquashMessages(): void
    {
        $repo = TempGitRepo::create();
        AcmeShopFixture::writeTo($repo);
        $repo->write(self::LESS, ".cart { color: red; }\n")->write('README.md', "Acme shop\n");
        $repo->commit('v1');
        $repo->tag('deployed-1');
        $repo->branch('TICKET-1')->checkout('TICKET-1');
        $repo->write(AcmeShopFixture::DEFAULT_GREETER, str_replace("return 'Hello ' . \$name;", "return 'Hello, ' . \$name . '.';", $repo->read(AcmeShopFixture::DEFAULT_GREETER)));
        $repo->commit('friendlier greeting');
        $repo->checkout('main')->merge('TICKET-1', "Merge pull request #21 from acme/feature/TICKET-1\n\nFriendlier greeting");
        $repo->write(self::LESS, ".cart { color: blue; }\n");
        $repo->commit("Cart styles (#22)\n\n* blue\n* review fixes");
        $repo->write('README.md', "Acme shop.\n");
        $repo->commit('Fix typo');
        $repo->tag('deployed-2');

        $changes = ChangeDetector::forRepository($repo->path)->deployment('deployed-1', 'deployed-2');
        $deliveries = (new MrAttribution(new GitRunner($repo->path)))->attribute($changes);

        self::assertSame([
            ['mr:#21', '#21', 'feature/TICKET-1', 'Friendlier greeting', [AcmeShopFixture::DEFAULT_GREETER]],
            ['mr:#22', '#22', null, 'Cart styles', [self::LESS]],
            ['direct-push', null, null, 'Commits pushed without a merge request', ['README.md']],
        ], array_map(static fn($d): array => [$d->id, $d->mergeRequest, $d->branch, $d->title, $d->files], $deliveries));

        $out = TempDirectory::create();
        $analyze = new Process([\PHP_BINARY, self::BIN, 'analyze', '--deployed', '--environment=dev', '--state-file=' . TempDirectory::create() . '/main', '--base=deployed-1', '--head=deployed-2', '--out=' . $out, '--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create()], null, ['SOURCE_DATE_EPOCH' => '0']);
        $analyze->setTimeout(300);
        $analyze->run();
        self::assertSame(ExitCode::Partial->value, $analyze->getExitCode(), $analyze->getErrorOutput());
        $markdown = (string) file_get_contents($out . '/qa-impact.md');
        self::assertStringContainsString("### #21 Friendlier greeting (branch `feature/TICKET-1`)\n\n1 commit(s) · 1 file(s) · `#21`", $markdown);
        self::assertStringContainsString("### #22 Cart styles\n", $markdown);
    }

    public function testTheDeployedReportIsSplitByMergeRequestAndRecordsTheDeployment(): void
    {
        $out = TempDirectory::create();
        $state = TempDirectory::create() . '/state/main';

        $first = $this->cli(['analyze', '--deployed', '--environment=dev', '--state-file=' . $state, '--base=deployed-1', '--head=deployed-2', '--out=' . $out], ExitCode::Partial->value);

        self::assertStringStartsWith('QA Impact dev deploy ', $first->getOutput());
        self::assertStringContainsString(' (4 merge request(s) or push(es)): PARTIAL, 7 entry point(s)', $first->getOutput());
        self::assertSame(trim(self::$repo->git('rev-parse', 'deployed-2')) . "\n", file_get_contents($state));
        $doc = json_decode((string) file_get_contents($out . '/qa-impact.json'), true);
        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame('1.1', $doc['schema_version']);
        self::assertSame('deploy', $doc['input']['mode']);
        $rows = array_column($doc['deployment']['deliveries'], null, 'id');
        self::assertCount(6, $rows['mr:acme/shop!12']['entry_points']);
        self::assertSame(['ep:cron:acme_reports_daily'], $rows['branch:TICKET-2']['entry_points']);
        self::assertSame([], $rows['direct-push']['entry_points']);
        self::assertSame([[], [self::LESS]], [$rows['mr:acme/shop!14']['entry_points'], $rows['mr:acme/shop!14']['untraced_view_files']], 'a style sheet is listed to check by hand under its merge request');

        $markdown = (string) file_get_contents($out . '/qa-impact.md');
        self::assertStringContainsString('# QA Impact — dev deploy ', $markdown);
        self::assertStringContainsString('## Merge requests in this deployment (4)', $markdown);
        self::assertStringContainsString("### !12 Friendlier greeting (branch `TICKET-1`)\n\n2 commit(s) · 2 file(s) · `acme/shop!12`", $markdown);
        self::assertStringContainsString('### Branch TICKET-2', $markdown);
        self::assertStringContainsString('- **Entry points without a scenario:** cron `acme_reports_daily` ([question](#q:ep:cron:acme_reports_daily))', $markdown);
        self::assertStringContainsString('- **Not traced to a page, check by hand:** `' . self::LESS . '`', $markdown);
        self::assertStringContainsString('- No entry point is reached from its files: `README.md`.', $markdown);

        // The next deployment starts from the recorded one: --base is only the first run's fallback.
        $second = $this->cli(['analyze', '--deployed', '--state-file=' . $state, '--base=deployed-1', '--head=deployed-2', '--format=json']);
        $doc = json_decode($second->getOutput(), true);
        self::assertIsArray($doc, 'stdout stays a JSON document: the state message goes to stderr');
        self::assertSame([], $doc['deployment']['deliveries']);
        self::assertSame([], $doc['changes']);
        self::assertStringContainsString('Recorded deployed commit', $second->getErrorOutput());
    }

    public function testARollbackAndAForcePushAreLabelled(): void
    {
        $rollback = json_decode($this->cli(['analyze', '--deployed', '--base=deployed-2', '--head=deployed-1', '--format=json'], ExitCode::Partial->value)->getOutput(), true);
        self::assertSame('rollback', $rollback['input']['mode']);
        self::assertSame(['mr:acme/shop!12', 'branch:TICKET-2', 'direct-push', 'mr:acme/shop!14'], array_column($rollback['deployment']['deliveries'], 'id'), 'the merge requests taken away');
        $markdown = $this->cli(['analyze', '--deployed', '--base=deployed-2', '--head=deployed-1'], ExitCode::Partial->value)->getOutput();
        self::assertStringContainsString('## Merge requests taken away (4)', $markdown);
        self::assertStringContainsString('> **Rollback.**', $markdown);

        $repo = self::$repo;
        $repo->branch('rewritten', 'deployed-1')->checkout('rewritten');
        $repo->write('README.md', "Acme shop, rewritten\n");
        $repo->commit('rewritten history');
        $repo->checkout('main');
        $forced = json_decode($this->cli(['analyze', '--deployed', '--base=deployed-2', '--head=rewritten', '--format=json'], ExitCode::Partial->value)->getOutput(), true);
        self::assertSame('deploy', $forced['input']['mode']);
        self::assertCount(1, $forced['input']['warnings']);
        self::assertStringContainsString('does not descend from the previously deployed', $forced['input']['warnings'][0]);
        self::assertSame(['direct-push'], array_column($forced['deployment']['deliveries'], 'id'), 'the new commits only');
    }

    public function testInvalidDeploymentInputExits2(): void
    {
        $missing = TempDirectory::create() . '/none';
        self::assertStringContainsString('No deployment is recorded in ' . $missing . ' yet; pass --base', $this->cli(['analyze', '--deployed', '--state-file=' . $missing, '--head=deployed-2'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('pass --state-file=<file> or --base=<commit>', $this->cli(['analyze', '--deployed', '--base=' . str_repeat('0', 40), '--head=deployed-2'], ExitCode::InvalidInput->value)->getErrorOutput(), 'an all-zero "before" commit means none');
        self::assertStringContainsString('only used with --deployed', $this->cli(['analyze', '--state-file=' . $missing, '--base=deployed-1', '--head=deployed-2'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('cannot be combined with --mr', $this->cli(['analyze', '--deployed', '--mr', '--target=main', '--head=deployed-2'], ExitCode::InvalidInput->value)->getErrorOutput());
        $broken = TempDirectory::create() . '/broken';
        file_put_contents($broken, "not a commit\n");
        self::assertStringContainsString('does not hold a commit SHA', $this->cli(['analyze', '--deployed', '--state-file=' . $broken, '--head=deployed-2'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertSame("not a commit\n", file_get_contents($broken), 'a failed run leaves the state file alone');
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, int $expectedExit = 0): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args, '--repo=' . self::$repo->path, '--cache-dir=' . self::$cache], null, ['SOURCE_DATE_EPOCH' => '0']);
        $process->setTimeout(300);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
