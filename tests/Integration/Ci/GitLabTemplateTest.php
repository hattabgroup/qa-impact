<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Ci;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the jobs of ci/gitlab/qa-impact.gitlab-ci.yml the way a shell runner does (variables, then
 * before_script and script in one bash) with `qa-impact` on the PATH, against clones of the fixture.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
#[RequiresOperatingSystemFamily('Linux')]
final class GitLabTemplateTest extends TestCase
{
    private const string TEMPLATE = __DIR__ . '/../../../ci/gitlab/qa-impact.gitlab-ci.yml';

    private static TempGitRepo $origin;

    private static string $bin;

    public static function setUpBeforeClass(): void
    {
        self::$origin = AcmeShopFixture::create();
        self::$bin = TempDirectory::create();
        file_put_contents(self::$bin . '/qa-impact', \sprintf("#!/bin/sh\nexec %s %s \"\$@\"\n", escapeshellarg(\PHP_BINARY), escapeshellarg((string) realpath(__DIR__ . '/../../../bin/qa-impact'))));
        chmod(self::$bin . '/qa-impact', 0o755);
    }

    public function testExitCodesDriveTheJobOutcome(): void
    {
        $base = self::job('.qa-impact');
        self::assertSame(['exit_codes' => [3]], $base['allow_failure'], 'partial: a warning, not a failure');
        self::assertSame(['max' => 2, 'exit_codes' => [5]], $base['retry'], 'index lock timeout: retried');
        self::assertSame('0', $base['variables']['GIT_DEPTH']);
        self::assertSame([['if' => '$CI_PIPELINE_SOURCE == "merge_request_event"']], self::job('.qa-impact-mr')['rules']);
        self::assertSame('QA Impact', self::job('.qa-impact-mr')['artifacts']['expose_as']);
    }

    public function testTheDeployedJobReportsTheRangeAndRecordsTheDeployment(): void
    {
        $clone = self::clone();
        $home = TempDirectory::create();
        $store = TempDirectory::create() . '/store';
        $env = ['HOME' => $home, 'CI_COMMIT_REF_SLUG' => 'main', 'CI_COMMIT_BEFORE_SHA' => self::sha('v1'), 'CI_COMMIT_SHA' => self::sha('v2'), 'QA_IMPACT_STORE' => $store];

        $first = self::runJob('.qa-impact-deployed', $clone, $env);

        self::assertSame(0, $first->getExitCode(), $first->getErrorOutput() . $first->getOutput());
        self::assertStringContainsString('Reproduce locally: qa-impact analyze --repo=' . $clone->path . ' --deployed --environment=dev', $first->getOutput());
        $state = $home . '/.qa-impact/state/acme-shop/main';
        self::assertSame(self::sha('v2') . "\n", file_get_contents($state));
        $doc = json_decode((string) file_get_contents($clone->path . '/qa-impact-out/qa-impact.json'), true);
        self::assertSame(['deploy', 'dev', 6], [$doc['input']['mode'], $doc['deployment']['environment'], \count($doc['entry_points'])]);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', (int) trim(self::$origin->git('log', '-1', '--format=%ct', 'v2'))), $doc['run']['generated_at'], 'dated by the deployed commit: a rerun gives the same report');
        self::assertStringContainsString('Stored the report as acme-shop/', $first->getErrorOutput(), 'QA_IMPACT_STORE keeps it for the dashboard');
        self::assertFileEquals($clone->path . '/qa-impact-out/qa-impact.json', (string) (glob($store . '/reports/acme-shop/*/qa-impact.json') ?: [''])[0]);

        // The next pipeline on the same commit: the state file wins over the pushed range.
        $second = self::runJob('.qa-impact-deployed', $clone, $env);
        self::assertSame(0, $second->getExitCode(), $second->getErrorOutput() . $second->getOutput());
        $doc = json_decode((string) file_get_contents($clone->path . '/qa-impact-out/qa-impact.json'), true);
        self::assertSame([[], []], [$doc['changes'], $doc['deployment']['deliveries']]);
    }

    public function testTheMergeRequestJobDeepensAShallowCloneOnceAndRunsAgain(): void
    {
        $clone = self::$origin->shallowClone(1, branch: 'main');

        $process = self::runJob('.qa-impact-mr', $clone, ['HOME' => TempDirectory::create(), 'CI_COMMIT_REF_SLUG' => 'feature', 'CI_PIPELINE_SOURCE' => 'merge_request_event', 'CI_MERGE_REQUEST_DIFF_BASE_SHA' => self::sha('v1'), 'CI_COMMIT_SHA' => self::sha('v2')]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertStringContainsString('not available in this shallow clone', $process->getErrorOutput(), 'the first attempt exits 4');
        self::assertStringContainsString('Git history is missing; fetching all of it and running again.', $process->getOutput());
        self::assertStringContainsString(': complete, 6 entry point(s)', $process->getOutput());
        self::assertFileExists($clone->path . '/qa-impact-out/qa-impact.md');
    }

    public function testAPartialResultExits3SoTheJobIsAWarning(): void
    {
        $clone = self::clone();

        $process = self::runJob('.qa-impact-mr', $clone, ['HOME' => TempDirectory::create(), 'CI_COMMIT_REF_SLUG' => 'feature', 'QA_IMPACT_ANALYSIS_MAX_DEPTH' => '1', 'CI_MERGE_REQUEST_DIFF_BASE_SHA' => self::sha('v1'), 'CI_COMMIT_SHA' => self::sha('v2')]);

        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());
        self::assertFileExists($clone->path . '/qa-impact-out/qa-impact.json', 'the artifacts are still written');
    }

    /**
     * @param array<string, string> $env CI variables of the pipeline
     */
    private static function runJob(string $name, TempGitRepo $clone, array $env): Process
    {
        $template = Yaml::parseFile(self::TEMPLATE);
        \assert(\is_array($template));
        $job = self::job($name);
        $variables = [
            'PATH' => self::$bin . ':' . getenv('PATH'),
            'CI_PROJECT_DIR' => $clone->path,
            'CI_PROJECT_PATH_SLUG' => 'acme-shop',
            'CI_DEFAULT_BRANCH' => 'main',
            ...$env,
        ];
        // Template variables, unless the project or pipeline sets them (GitLab's precedence).
        foreach ([...$template['variables'], ...($job['variables'] ?? [])] as $key => $value) {
            $variables[$key] ??= (string) preg_replace_callback('/\$(\w+)/', static fn(array $m): string => (string) ($variables[$m[1]] ?? ''), (string) $value);
        }
        $script = implode("\n", ['set -eo pipefail', ...$job['before_script'], ...$job['script']]);
        $process = new Process(['bash', '-c', $script], $clone->path, $variables);
        $process->setTimeout(300);
        $process->run();

        return $process;
    }

    /**
     * A job with its `extends` chain merged (hashes deeply, as GitLab does).
     *
     * @return array<string, mixed>
     */
    private static function job(string $name): array
    {
        $template = Yaml::parseFile(self::TEMPLATE);
        \assert(\is_array($template) && \is_array($template[$name]));
        $job = $template[$name];
        $merged = [];
        foreach ((array) ($job['extends'] ?? []) as $parent) {
            $merged = self::merge($merged, self::job((string) $parent));
        }
        unset($job['extends']);

        return self::merge($merged, $job);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    private static function merge(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            $a[$key] = \is_array($value) && !array_is_list($value) && \is_array($a[$key] ?? null) && !array_is_list($a[$key]) ? self::merge($a[$key], $value) : $value;
        }

        return $a;
    }

    private static function clone(): TempGitRepo
    {
        return self::$origin->shallowClone(1000, branch: 'main');
    }

    private static function sha(string $ref): string
    {
        return trim(self::$origin->git('rev-parse', $ref));
    }
}
