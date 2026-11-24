<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\Application;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

/**
 * Runs bin/qa-impact as a real subprocess, exactly as a user or CI job would.
 */
#[CoversNothing]
final class CliSmokeTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testVersion(): void
    {
        $process = $this->run_(['--version']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('QA Impact ' . Application::VERSION . "\n", $process->getOutput());
    }

    public function testListShowsConfigDump(): void
    {
        $process = $this->run_(['list']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringStartsWith('QA Impact ' . Application::VERSION, $process->getOutput());
        self::assertMatchesRegularExpression('/^\s+config:dump\s+Show the resolved configuration for a target repository$/m', $process->getOutput());
    }

    public function testHelpForConfigDump(): void
    {
        $process = $this->run_(['help', 'config:dump']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode());
        self::assertStringContainsString('--repo', $process->getOutput());
        self::assertStringContainsString('--cache-dir', $process->getOutput());
    }

    public function testConfigDumpRunsFromAnyWorkingDirectory(): void
    {
        $repo = TempDirectory::createGitRepository();
        $elsewhere = TempDirectory::create();

        $process = $this->run_(['config:dump', '--repo=' . $repo, '--format=json'], cwd: $elsewhere, env: ['QA_IMPACT_ANALYSIS_MAX_DEPTH' => '5']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame($repo, $json['repo']);
        self::assertSame(realpath(__DIR__ . '/../../..'), $json['tool_dir']);
        self::assertSame(['value' => 5, 'source' => 'env QA_IMPACT_ANALYSIS_MAX_DEPTH'], $json['settings']['analysis.max_depth']);
    }

    public function testConfigDumpTextOutput(): void
    {
        $repo = TempDirectory::createGitRepository();

        $process = $this->run_(['config:dump', '--repo=' . $repo, '--set', 'analysis.max_depth=6']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        self::assertMatchesRegularExpression('/^repo:\s+' . preg_quote($repo, '/') . '\s+\(flag --repo or current directory\)$/m', $process->getOutput());
        self::assertMatchesRegularExpression('/^analysis\.max_depth:\s+6\s+\(flag --set analysis\.max_depth\)$/m', $process->getOutput());
    }

    public function testMissingRepositoryExitsWithInputError(): void
    {
        $process = $this->run_(['config:dump', '--repo=/nonexistent']);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertSame("[ERROR] Target repository not found or not a Git repository: /nonexistent\n", $process->getErrorOutput());
    }

    public function testUnknownCommandIsAUsageError(): void
    {
        $process = $this->run_(['analyse-everything']);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertStringContainsString('Command "analyse-everything" is not defined', $process->getErrorOutput());
    }

    public function testUnknownOptionIsAUsageError(): void
    {
        $process = $this->run_(['config:dump', '--no-such-option']);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertStringContainsString('The "--no-such-option" option does not exist.', $process->getErrorOutput());
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     */
    private function run_(array $args, ?string $cwd = null, array $env = []): Process
    {
        $process = new Process(
            [\PHP_BINARY, self::BIN, '--no-ansi', ...$args],
            $cwd,
            ['COLUMNS' => '200', 'SHELL_VERBOSITY' => '0'] + $env,
        );
        $process->setTimeout(60);
        $process->run();

        return $process;
    }
}
