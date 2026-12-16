<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Ci;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * The GitHub Action (action.yml, v0.2 stage L9.1): its script, ci/github/analyze.sh, run the way the
 * composite step runs it (the inputs as QA_IMPACT_ACTION_* variables, GitHub's GITHUB_* variables),
 * with `qa-impact` on the PATH, against clones of the laravel-shop example.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresOperatingSystemFamily('Linux')]
final class GitHubActionTest extends TestCase
{
    private const string ACTION = __DIR__ . '/../../../action.yml';
    private const string SCRIPT = __DIR__ . '/../../../ci/github/analyze.sh';
    private const string COMMENT = __DIR__ . '/../../../ci/github/comment.sh';
    private const string ZERO = '0000000000000000000000000000000000000000';

    private static string $origin;

    private static string $bin;

    public static function setUpBeforeClass(): void
    {
        self::$origin = TempDirectory::create() . '/shop';
        (new Process(['bash', __DIR__ . '/../../../examples/laravel-shop/build.sh', self::$origin]))->mustRun();
        // The branch pull requests target: the shop before v2.
        self::git(self::$origin, 'branch', 'release', 'v1');
        self::$bin = TempDirectory::create();
        file_put_contents(self::$bin . '/qa-impact', \sprintf("#!/bin/sh\nexec %s %s \"\$@\"\n", escapeshellarg(\PHP_BINARY), escapeshellarg((string) realpath(__DIR__ . '/../../../bin/qa-impact'))));
        chmod(self::$bin . '/qa-impact', 0o755);
    }

    public function testTheActionRunsTheScriptAndKeepsTheDeployedCommitInTheCache(): void
    {
        $action = Yaml::parseFile(self::ACTION);
        \assert(\is_array($action));
        self::assertSame('composite', $action['runs']['using']);
        self::assertSame('ghcr.io/hattabgroup/qa-impact:0.2', $action['inputs']['image']['default']);
        [$index, $restore, $analyze, $upload, $comment, $save, $saveIndex] = $action['runs']['steps'];
        self::assertSame(['actions/cache/restore@v6', "inputs.mode == 'deployed'"], [$restore['uses'], $restore['if']]);
        self::assertSame('"$GITHUB_ACTION_PATH/ci/github/analyze.sh"', $analyze['run']);
        self::assertSame('${{ github.event.pull_request.head.sha }}', $analyze['env']['QA_IMPACT_ACTION_PR_HEAD']);
        self::assertSame('actions/cache/save@v6', $save['uses']);
        self::assertStringEndsWith("(steps.analyze.outputs.exit-code == '0' || steps.analyze.outputs.exit-code == '3')", $save['if'], 'saved when the report was written, partial included');
        self::assertSame($restore['with']['key'], $save['with']['key']);
        self::assertStringStartsWith($restore['with']['restore-keys'], $restore['with']['key'], 'the next run restores the latest entry by its prefix');

        // The index: keyed on composer.lock, restored on every run, saved on the default branch only.
        $default = "github.ref == format('refs/heads/{0}', github.event.repository.default_branch)";
        self::assertSame(['actions/cache/restore@v6', 'actions/cache/save@v6'], [$index['uses'], $saveIndex['uses']]);
        self::assertArrayNotHasKey('if', $index);
        self::assertSame($index['with']['path'], $analyze['env']['QA_IMPACT_CACHE_DIR']);
        self::assertSame($index['with']['path'], $saveIndex['with']['path']);
        self::assertSame("qa-impact-index-\${{ runner.os }}-\${{ hashFiles(format('{0}/composer.lock', inputs.working-directory)) }}-\${{ github.sha }}", $index['with']['key']);
        self::assertSame($index['with']['key'], $saveIndex['with']['key']);
        self::assertSame(["qa-impact-index-\${{ runner.os }}-\${{ hashFiles(format('{0}/composer.lock', inputs.working-directory)) }}-", 'qa-impact-index-${{ runner.os }}-'], explode("\n", trim($index['with']['restore-keys'])));
        self::assertStringStartsWith($default . ' && ', $saveIndex['if']);
        self::assertSame('${{ ' . $default . ' }}', $analyze['env']['QA_IMPACT_ACTION_SAVE_INDEX']);

        // The report: the artifact, and the pull request comment that analyze.sh renders and comment.sh posts.
        $written = "(steps.analyze.outputs.exit-code == '0' || steps.analyze.outputs.exit-code == '3')";
        self::assertSame(['actions/upload-artifact@v7', '${{ inputs.artifact-name }}', '${{ steps.analyze.outputs.report-dir }}'], [$upload['uses'], $upload['with']['name'], $upload['with']['path']]);
        self::assertSame("inputs.artifact-name != '' && " . $written, $upload['if']);
        self::assertSame(['qa-impact', 'false', '${{ github.token }}'], [$action['inputs']['artifact-name']['default'], $action['inputs']['comment']['default'], $action['inputs']['github-token']['default']]);
        self::assertSame("inputs.comment == 'true' && github.event.pull_request.number && " . $written, $comment['if']);
        self::assertSame('"$GITHUB_ACTION_PATH/ci/github/comment.sh"', $comment['run']);
        self::assertSame('${{ inputs.github-token }}', $comment['env']['GH_TOKEN']);
        self::assertSame('${{ github.event.pull_request.head.repo.full_name }}', $comment['env']['QA_IMPACT_ACTION_PR_HEAD_REPO']);
        self::assertSame($analyze['env']['QA_IMPACT_ACTION_COMMENT_FILE'], $comment['env']['QA_IMPACT_ACTION_COMMENT_FILE']);
        self::assertSame(['${{ inputs.comment }}', '${{ inputs.working-directory }}'], [$analyze['env']['QA_IMPACT_ACTION_COMMENT'], $analyze['env']['QA_IMPACT_ACTION_COMMENT_KEY']]);
        foreach (['exit-code', 'status', 'report-dir'] as $output) {
            self::assertSame('${{ steps.analyze.outputs.' . $output . ' }}', $action['outputs'][$output]['value']);
        }
    }

    public function testAPullRequestIsComparedWithItsBaseBranch(): void
    {
        $clone = self::clone();
        $run = self::action($clone, ['GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_BASE_REF' => 'release', 'GITHUB_SHA' => self::sha('main'), 'QA_IMPACT_ACTION_PR_HEAD' => self::sha('v2')]);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('Reproduce locally: qa-impact analyze --repo=. --mr --target=origin/release --head=' . self::sha('v2') . ' --out=qa-impact-out', $run['output']);
        self::assertSame(['exit-code' => '0', 'status' => 'complete', 'report-dir' => $clone . '/qa-impact-out'], $run['outputs']);
        $json = self::report($clone);
        self::assertSame(['merge-request', 'origin/release', 10, 2], [$json['input']['mode'], $json['input']['target']['ref'] ?? null, \count($json['entry_points']), \count($json['scenarios'])], 'the example: v1..v2, with its catalog');
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', (int) trim(self::git(self::$origin, 'log', '-1', '--format=%ct', 'v2'))), $json['run']['generated_at'], 'dated by the PR head commit');
    }

    public function testTheBaseAndHeadInputsReplaceTheEventsCommits(): void
    {
        // As action-selftest.yml runs it: mode pr outside a pull request, on another repository's tags.
        $clone = self::clone();
        $run = self::action($clone, ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::ZERO, 'QA_IMPACT_ACTION_MODE' => 'pr', 'QA_IMPACT_ACTION_BASE' => 'v1', 'QA_IMPACT_ACTION_HEAD' => 'v2']);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('--mr --target=v1 --head=v2', $run['output']);
        self::assertSame(['v1', 10], [self::report($clone)['input']['target']['ref'] ?? null, \count(self::report($clone)['entry_points'])]);

        $push = self::action($clone, ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::ZERO, 'QA_IMPACT_ACTION_BASE' => 'v1', 'QA_IMPACT_ACTION_HEAD' => 'v2']);
        self::assertSame(0, $push['exit'], $push['output']);
        self::assertSame(self::sha('v2'), self::report($clone)['input']['head']['commit']);
    }

    /**
     * The example workflows (ci/github/examples), the self-test and the release: the action's inputs
     * only, and the permission a comment needs.
     */
    public function testTheWorkflowsUseTheActionsInputs(): void
    {
        $inputs = array_keys(Yaml::parseFile(self::ACTION)['inputs']);
        $root = __DIR__ . '/../../..';
        $workflows = [...(glob($root . '/ci/github/examples/*.yml') ?: []), $root . '/.github/workflows/action-selftest.yml'];
        self::assertCount(4, $workflows);
        foreach ($workflows as $path) {
            $workflow = Yaml::parseFile($path);
            $uses = 0;
            foreach ($workflow['jobs'] as $job) {
                foreach ($job['steps'] as $step) {
                    if (\in_array($step['uses'] ?? null, ['hattabgroup/qa-impact@v0.2', './'], true)) {
                        ++$uses;
                        self::assertSame([], array_diff(array_keys($step['with'] ?? []), $inputs), basename($path) . ': unknown inputs');
                        if ('false' !== (string) ($step['with']['comment'] ?? 'false')) {
                            self::assertSame('write', $workflow['permissions']['pull-requests'] ?? null, basename($path) . ': a comment needs pull-requests: write');
                        }
                    }
                }
            }
            self::assertGreaterThan(0, $uses, basename($path));
        }

        // A stable release moves v<major>.<minor>; a pre-release does not.
        $release = Yaml::parseFile($root . '/.github/workflows/release.yml')['jobs']['action-tag'];
        self::assertSame(["needs.verify.outputs.prerelease == 'false'", 'write'], [$release['if'], $release['permissions']['contents']]);
        self::assertStringContainsString('git push -f origin "refs/tags/$minor"', $release['steps'][1]['run']);
    }

    public function testAShallowPullRequestCheckoutFetchesTheBaseBranchAndTheHistory(): void
    {
        $clone = TempDirectory::create() . '/shallow';
        self::git(\dirname($clone), 'clone', '--quiet', '--depth=1', '--single-branch', '--branch=main', 'file://' . self::$origin, $clone);

        $run = self::action($clone, ['GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_BASE_REF' => 'release', 'QA_IMPACT_ACTION_PR_HEAD' => self::sha('v2')]);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('Fetching origin/release, which the checkout doesn\'t have', $run['output']);
        self::assertStringContainsString('Git history is missing; fetching all of it and running again.', $run['output'], 'the first run exits 4');
        self::assertSame(['exit-code' => '0', 'status' => 'complete', 'report-dir' => $clone . '/qa-impact-out'], $run['outputs']);
        self::assertCount(10, self::report($clone)['entry_points']);
    }

    public function testAPartialResultIsAWarningAndTheStepPasses(): void
    {
        $clone = self::clone();
        $run = self::action($clone, ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_ANALYSIS_MAX_DEPTH' => '1']);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(['exit-code' => '3', 'status' => 'partial', 'report-dir' => $clone . '/qa-impact-out'], $run['outputs']);
        self::assertStringContainsString('::warning title=QA Impact::The result is partial', $run['output']);
        self::assertFileExists($clone . '/qa-impact-out/qa-impact.md');
    }

    public function testAnIndexLockTimeoutRunsAgain(): void
    {
        // A qa-impact whose first run finds the index locked (exit code 5).
        $bin = TempDirectory::create();
        file_put_contents($bin . '/qa-impact', \sprintf("#!/bin/sh\nif [ ! -e %1\$s ]; then touch %1\$s; echo 'locked' >&2; exit 5; fi\nexec %2\$s \"\$@\"\n", escapeshellarg($bin . '/locked-once'), escapeshellarg(self::$bin . '/qa-impact')));
        chmod($bin . '/qa-impact', 0o755);
        $clone = self::clone();

        $run = self::action($clone, ['PATH' => $bin . ':' . getenv('PATH'), 'QA_IMPACT_ACTION_RETRY_DELAY' => '0', 'GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1')]);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('Another process was writing the index; running again in 0s (retry 1 of 2).', $run['output']);
        self::assertSame('complete', $run['outputs']['status']);
    }

    public function testBadInputFailsTheStep(): void
    {
        $run = self::action(self::clone(), ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_ACTION_CATALOGS' => 'qa/missing.yml']);

        self::assertSame(2, $run['exit'], $run['output']);
        self::assertStringContainsString('::error title=QA Impact::Bad input (exit code 2)', $run['output']);
        self::assertSame(['exit-code' => '2', 'status' => 'failed'], array_intersect_key($run['outputs'], ['exit-code' => 0, 'status' => 0]));
        self::assertSame("## QA Impact failed\n\nBad input (exit code 2): see the message above. The step log has the details.\n", $run['summary']);
    }

    public function testTheShortReportGoesToTheJobSummary(): void
    {
        $clone = self::clone();
        $temp = TempDirectory::create();
        $run = self::action($clone, ['RUNNER_TEMP' => $temp, 'GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_ACTION_COMMENT' => 'true']);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringStartsWith('## QA Impact — ' . substr(self::sha('v1'), 0, 7) . '..' . substr(self::sha('v2'), 0, 7), $run['summary']);
        self::assertStringContainsString('### Scenarios to run (2)', $run['summary']);
        self::assertStringContainsString('### Entry points without a scenario (8)', $run['summary']);
        self::assertFileDoesNotExist($temp . '/qa-impact-comment.md', 'a comment in mode pr only');
    }

    public function testThePullRequestCommentIsCreatedOnceAndUpdatedInPlace(): void
    {
        $clone = self::clone();
        [$gh, $comments] = self::gh();
        file_put_contents($comments . '/1', "Looks good to me.\n");
        $env = ['RUNNER_TEMP' => TempDirectory::create(), 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_BASE_REF' => 'release', 'QA_IMPACT_ACTION_PR_HEAD' => self::sha('v2'), 'QA_IMPACT_ACTION_COMMENT' => 'true', 'QA_IMPACT_ACTION_COMMENT_KEY' => 'apps/shop', 'QA_IMPACT_ACTION_PR_NUMBER' => '7', 'QA_IMPACT_ACTION_PR_HEAD_REPO' => 'acme/shop', 'GITHUB_REPOSITORY' => 'acme/shop', 'GITHUB_RUN_ID' => '99', 'QA_IMPACT_ACTION_ARTIFACT' => 'qa-impact', 'PATH' => $gh . ':' . self::$bin . ':' . getenv('PATH')];

        $first = self::action($clone, $env);
        self::assertSame(0, $first['exit'], $first['output']);
        $posted = self::comment($clone, $env);
        self::assertStringContainsString('Commented on pull request #7.', $posted);
        self::assertSame(['1', '2'], self::ids($comments), "another comment is left alone");
        $body = (string) file_get_contents($comments . '/2');
        self::assertMatchesRegularExpression('/^<!-- qa-impact:apps\/shop result:[0-9a-f]{64} -->\n## QA Impact — /', $body);
        self::assertStringContainsString('### Scenarios to run (2)', $body);
        self::assertStringEndsWith("Full report: the `qa-impact` artifact of [this workflow run](https://github.com/acme/shop/actions/runs/99).\n", $body);

        // A rerun with the same result changes nothing.
        self::action($clone, $env);
        self::assertStringContainsString('The pull request comment is up to date: the result is the same.', self::comment($clone, $env));
        self::assertSame($body, file_get_contents($comments . '/2'));

        // A different result updates the same comment.
        $partial = self::action($clone, [...$env, 'QA_IMPACT_ANALYSIS_MAX_DEPTH' => '1']);
        self::assertSame('3', $partial['outputs']['exit-code'], $partial['output']);
        self::assertStringContainsString('Updated the pull request comment (2).', self::comment($clone, $env));
        self::assertSame(['1', '2'], self::ids($comments), 'still one comment');
        self::assertStringContainsString('**Status: PARTIAL**', (string) file_get_contents($comments . '/2'));
    }

    public function testAPullRequestFromAForkGetsNoComment(): void
    {
        [$gh, $comments] = self::gh();
        $env = ['RUNNER_TEMP' => TempDirectory::create(), 'QA_IMPACT_ACTION_PR_NUMBER' => '8', 'QA_IMPACT_ACTION_PR_HEAD_REPO' => 'someone/shop', 'GITHUB_REPOSITORY' => 'acme/shop', 'PATH' => $gh . ':' . getenv('PATH')];

        self::assertStringContainsString('No pull request comment: the pull request comes from a fork (someone/shop)', self::comment(self::clone(), $env));
        self::assertSame([], self::ids($comments));
        self::assertFileDoesNotExist($gh . '/calls', 'no API call');
    }

    public function testTheDefaultBranchTrimsTheIndexBeforeItIsSaved(): void
    {
        $clone = self::clone();
        $cache = TempDirectory::create();
        $env = ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_CACHE_DIR' => $cache];

        self::assertStringNotContainsString('Kept ', self::action($clone, $env)['output'], 'another branch does not trim it');
        $run = self::action($clone, [...$env, 'QA_IMPACT_ACTION_SAVE_INDEX' => 'true']);
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertMatchesRegularExpression('/^Kept 2 snapshot\(s\); deleted 0 snapshot\(s\)/m', $run['output'], 'index:gc --keep=10: the base and the head');
    }

    public function testAPushComparesThePushedRange(): void
    {
        $clone = self::clone();
        $run = self::action($clone, ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1')]);
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(['explicit', self::sha('v1'), 10], [self::report($clone)['input']['mode'], self::report($clone)['input']['base']['commit'], \count(self::report($clone)['entry_points'])]);

        $newBranch = self::action(self::clone(), ['GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::ZERO]);
        self::assertSame(0, $newBranch['exit'], $newBranch['output']);
        self::assertStringContainsString('--base=' . self::sha('v1') . ' --head=' . self::sha('v2'), $newBranch['output'], "a new branch: the pushed commit's parent");
    }

    public function testADeploymentIsComparedWithTheLastDeployedCommit(): void
    {
        $clone = self::clone();
        $temp = TempDirectory::create();
        $env = ['GITHUB_EVENT_NAME' => 'push', 'RUNNER_TEMP' => $temp, 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_ACTION_MODE' => 'deployed', 'QA_IMPACT_ACTION_ENVIRONMENT' => 'staging', 'QA_IMPACT_ACTION_STATE_FILE' => $temp . '/qa-impact-state/staging'];

        $first = self::action($clone, $env);
        self::assertSame(0, $first['exit'], $first['output']);
        self::assertSame(['deploy', 'staging', 10], [self::report($clone)['input']['mode'], self::report($clone)['deployment']['environment'], \count(self::report($clone)['entry_points'])]);
        self::assertSame(self::sha('v2') . "\n", file_get_contents($temp . '/qa-impact-state/staging'), 'the file action.yml saves in the cache');

        $second = self::action($clone, $env);
        self::assertSame(0, $second['exit'], $second['output']);
        self::assertSame([], self::report($clone)['changes'], 'the recorded deployment wins over the pushed range');
    }

    public function testTheImageRunsWithTheRepositoryCacheAndSettingsWhenTheToolIsNotInstalled(): void
    {
        $clone = self::clone();
        $docker = TempDirectory::create();
        // The first call's arguments (analyze); the job summary's report:render follows.
        file_put_contents($docker . '/docker', \sprintf("#!/bin/sh\n[ -e %1\$s ] || printf '%%s\\n' \"\$@\" > %1\$s\n", escapeshellarg($docker . '/args')));
        chmod($docker . '/docker', 0o755);
        $cache = TempDirectory::create();

        $run = self::action($clone, ['PATH' => $docker . ':/usr/bin:/bin', 'GITHUB_EVENT_NAME' => 'push', 'GITHUB_SHA' => self::sha('v2'), 'QA_IMPACT_ACTION_BEFORE' => self::sha('v1'), 'QA_IMPACT_ACTION_IMAGE' => 'registry.example.com/qa-impact:test', 'QA_IMPACT_CACHE_DIR' => $cache, 'QA_IMPACT_INDEX_VENDOR' => 'xml-only']);

        self::assertSame(0, $run['exit'], $run['output']);
        $args = explode("\n", trim((string) file_get_contents($docker . '/args')));
        $image = array_search('registry.example.com/qa-impact:test', $args, true);
        self::assertIsInt($image);
        self::assertSame(['qa-impact', 'analyze', '--repo=' . $clone], \array_slice($args, $image + 1, 3));
        self::assertContains($clone . ':' . $clone, $args);
        self::assertContains($cache . ':' . $cache, $args);
        foreach (['QA_IMPACT_CACHE_DIR', 'QA_IMPACT_INDEX_VENDOR', 'SOURCE_DATE_EPOCH'] as $name) {
            self::assertContains($name, $args, 'passed to the container: ' . $name);
        }
        self::assertSame([], preg_grep('/^QA_IMPACT_ACTION_/', $args), "the action's own inputs stay outside");
    }

    public function testAnUnknownModeIsBadInput(): void
    {
        $run = self::action(self::clone(), ['QA_IMPACT_ACTION_MODE' => 'nightly']);

        self::assertSame(2, $run['exit'], $run['output']);
        self::assertStringContainsString('mode must be pr, push or deployed, not "nightly".', $run['output']);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{exit: ?int, output: string, outputs: array<string, string>, summary: string}
     */
    private static function action(string $clone, array $env): array
    {
        $outputs = TempDirectory::create() . '/github_output';
        touch($outputs);
        $summary = TempDirectory::create() . '/step_summary';
        touch($summary);
        $process = new Process(['bash', (string) realpath(self::SCRIPT)], $clone, [
            'PATH' => self::$bin . ':' . getenv('PATH'),
            'HOME' => TempDirectory::create(),
            'RUNNER_TEMP' => TempDirectory::create(),
            'GITHUB_OUTPUT' => $outputs,
            'GITHUB_STEP_SUMMARY' => $summary,
            'QA_IMPACT_CACHE_DIR' => TempDirectory::create(),
            ...$env,
        ]);
        $process->setTimeout(300);
        $process->run();
        $values = [];
        foreach (file($outputs, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$key, $value] = explode('=', $line, 2);
            $values[$key] = $value;
        }

        return ['exit' => $process->getExitCode(), 'output' => $process->getOutput() . $process->getErrorOutput(), 'outputs' => $values, 'summary' => (string) file_get_contents($summary)];
    }

    /**
     * comment.sh, the step after analyze.sh: it always passes, so this returns its output.
     *
     * @param array<string, string> $env
     */
    private static function comment(string $clone, array $env): string
    {
        $process = new Process(['bash', (string) realpath(self::COMMENT)], $clone, ['HOME' => TempDirectory::create(), 'GH_TOKEN' => 'test-token', ...$env]);
        $process->mustRun();

        return $process->getOutput() . $process->getErrorOutput();
    }

    /**
     * A stand-in `gh` for the three API calls comment.sh makes, keeping the pull request's comments as
     * files named by their id.
     *
     * @return array{string, string} the directory to put on the PATH, and the comments directory
     */
    private static function gh(): array
    {
        $bin = TempDirectory::create();
        $comments = TempDirectory::create();
        file_put_contents($bin . '/gh', \sprintf(<<<'SH'
            #!/usr/bin/env bash
            comments=%s
            echo "$*" >> %s
            method=GET; path=''; body=''
            while [ $# -gt 0 ]; do
              case "$1" in
                api|--paginate) ;;
                -X) method=$2; shift ;;
                -F) body=${2#body=@}; shift ;;
                --jq) shift ;;
                *) path=$1 ;;
              esac
              shift
            done
            case "$method $path" in
              "GET repos/acme/shop/issues/"*/comments)
                for f in $(ls "$comments" | sort -n); do printf '%%s %%s\n' "$f" "$(head -n 1 "$comments/$f")"; done ;;
              "POST repos/acme/shop/issues/"*/comments) cp "$body" "$comments/$(( $(ls "$comments" | wc -l) + 1 ))" ;;
              "PATCH repos/acme/shop/issues/comments/"*) cp "$body" "$comments/${path##*/}" ;;
              *) echo "unexpected: $method $path" >&2; exit 1 ;;
            esac
            SH, escapeshellarg($comments), escapeshellarg($bin . '/calls')));
        chmod($bin . '/gh', 0o755);

        return [$bin, $comments];
    }

    /**
     * @return list<string>
     */
    private static function ids(string $comments): array
    {
        $ids = array_values(array_diff(scandir($comments) ?: [], ['.', '..']));
        sort($ids, \SORT_NUMERIC);

        return $ids;
    }

    /** A full clone, as actions/checkout makes with fetch-depth: 0 (every branch as origin/<branch>). */
    private static function clone(): string
    {
        $clone = TempDirectory::create() . '/clone';
        self::git(\dirname($clone), 'clone', '--quiet', '--no-single-branch', 'file://' . self::$origin, $clone);

        return $clone;
    }

    /**
     * @return array<string, mixed>
     */
    private static function report(string $clone): array
    {
        $json = json_decode((string) file_get_contents($clone . '/qa-impact-out/qa-impact.json'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($json));

        /** @var array<string, mixed> $json */
        return $json;
    }

    private static function sha(string $ref): string
    {
        return trim(self::git(self::$origin, 'rev-parse', $ref));
    }

    private static function git(string $cwd, string ...$args): string
    {
        return (new Process(['git', ...$args], $cwd))->mustRun()->getOutput();
    }
}
