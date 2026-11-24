<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

/**
 * End-to-end tests of `qa-impact changes`, run as a subprocess.
 *
 * The golden file is regenerated with: QA_IMPACT_UPDATE_GOLDEN=1 vendor/bin/phpunit --filter Golden
 * Review the diff before committing a regenerated golden file.
 */
#[CoversNothing]
final class ChangesCommandTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';
    private const string GOLDEN = __DIR__ . '/../../Fixtures/changes/explicit-v1-v2.json';

    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testJsonMatchesGoldenFileAndIsStableAcrossRuns(): void
    {
        $repo = self::fixtureRepository();
        $args = ['changes', '--repo=' . $repo->path, '--base=v1', '--head=v2', '--format=json'];

        $outputs = [];
        for ($run = 0; $run < 3; ++$run) {
            $process = $this->cli($args);
            self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
            $outputs[] = $process->getOutput();
        }

        self::assertSame($outputs[0], $outputs[1], 'run 1 and 2 must be byte-identical');
        self::assertSame($outputs[0], $outputs[2], 'run 1 and 3 must be byte-identical');

        if ('1' === getenv('QA_IMPACT_UPDATE_GOLDEN')) {
            file_put_contents(self::GOLDEN, $outputs[0]);
        }
        self::assertFileExists(self::GOLDEN, 'Generate it with QA_IMPACT_UPDATE_GOLDEN=1.');
        self::assertSame(file_get_contents(self::GOLDEN), $outputs[0]);
    }

    public function testTextOutput(): void
    {
        $repo = self::fixtureRepository();

        $process = $this->cli(['changes', '--repo=' . $repo->path, '--base=v1', '--head=v2']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $out = $process->getOutput();
        self::assertMatchesRegularExpression('/^Comparing v1 \([0-9a-f]{7}\) \.\. v2 \([0-9a-f]{7}\)  \[explicit\]$/m', $out);
        self::assertStringContainsString("5 files changed\n", $out);
        self::assertMatchesRegularExpression('/^  A\s+assets\/logo\.png\s+binary$/m', $out);
        self::assertMatchesRegularExpression('/^  R\d{3}\s+src\/Price\.php -> src\/Pricing\/Price\.php\s+\+1 -1\s+old 15\s+new 15$/m', $out);
        self::assertMatchesRegularExpression('/^  D\s+obsolete\.txt\s+\+0 -1\s+old 1$/m', $out);
    }

    public function testMergeRequestModeViaCli(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('fork');
        $repo->branch('feature');
        $repo->write('main.txt', "main\n");
        $repo->commit('main moves');
        $repo->checkout('feature')->write('feature.txt', "f\n");
        $repo->commit('feature');

        $process = $this->cli(['changes', '--repo=' . $repo->path, '--mr', '--target=main', '--head=feature', '--format=json']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('merge-request', $json['mode']);
        self::assertSame('main', $json['target']['ref']);
        self::assertSame(['feature.txt'], array_column($json['files'], 'new_path'));
    }

    public function testEmptyDiffExitsZero(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('only');

        $process = $this->cli(['changes', '--repo=' . $repo->path, '--base=HEAD', '--format=json']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame([], $json['files']);
    }

    public function testShallowMergeRequestExitsFour(): void
    {
        $origin = TempGitRepo::create()->write('a.txt', "a\n");
        $origin->commit('m1');
        $origin->branch('feature');
        $origin->write('b.txt', "b\n");
        $origin->commit('m2');
        $origin->checkout('feature')->write('f.txt', "f\n");
        $origin->commit('f1');
        $clone = $origin->shallowClone(1, branch: 'feature', singleBranch: false);

        $process = $this->cli(['changes', '--repo=' . $clone->path, '--mr', '--target=origin/main']);

        self::assertSame(ExitCode::HistoryUnavailable->value, $process->getExitCode());
        self::assertStringStartsWith('[ERROR] No merge base between origin/main and HEAD in this shallow clone.', $process->getErrorOutput());
    }

    public function testUnknownRevisionExitsTwo(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('only');

        $process = $this->cli(['changes', '--repo=' . $repo->path, '--base=v9.9.9']);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertStringContainsString('Unknown revision "v9.9.9"', $process->getErrorOutput());
    }

    public function testInvalidOptionCombinationsExitTwo(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('only');
        $repoArg = '--repo=' . $repo->path;

        $cases = [
            [[$repoArg], 'Pass --base=<revision> (explicit pair) or --mr --target=<branch>'],
            [[$repoArg, '--mr'], '--mr requires --target'],
            [[$repoArg, '--mr', '--target=main', '--base=HEAD'], '--base cannot be combined with --mr'],
            [[$repoArg, '--target=main', '--base=HEAD'], '--target is only used with --mr'],
            [[$repoArg, '--base=HEAD', '--format=xml'], 'Unsupported --format "xml"'],
        ];
        foreach ($cases as [$args, $message]) {
            $process = $this->cli(['changes', ...$args]);
            self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode(), implode(' ', $args));
            self::assertStringContainsString($message, $process->getErrorOutput());
        }
    }

    public function testCommandLeavesTargetRepositoryUntouched(): void
    {
        $repo = self::fixtureRepository();
        $repo->write('uncommitted.txt', "work in progress\n");
        $statusBefore = $repo->git('status', '--porcelain');
        clearstatcache();
        $index = $repo->path . '/.git/index';
        $indexBefore = filemtime($index) . ':' . hash_file('sha256', $index);

        $process = $this->cli(['changes', '--repo=' . $repo->path, '--base=v1', '--head=v2']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        clearstatcache();
        self::assertSame($indexBefore, filemtime($index) . ':' . hash_file('sha256', $index));
        self::assertSame($statusBefore, $repo->git('status', '--porcelain'));
    }

    /**
     * A small neutral repository: v1 → v2 adds a binary, edits a file, deletes one,
     * renames-and-edits a class, and renames another without changes.
     */
    private static function fixtureRepository(): TempGitRepo
    {
        $price = implode('', array_map(static fn(int $i): string => "    // price line {$i}\n", range(1, 20)));
        $repo = TempGitRepo::create()
            ->write('README.md', "# Acme\n\nIntro.\n")
            ->write('obsolete.txt', "remove me\n")
            ->write('src/Price.php', $price)
            ->write('src/Legacy/Helper.php', "<?php\n\nfinal class Helper {}\n");
        $repo->commit('v1');
        $repo->tag('v1');

        $repo->write('README.md', "# Acme\n\nIntro.\n\nUsage.\n")
            ->write('assets/logo.png', "\x89PNG\r\n\x1a\n\x00\x01\x02")
            ->delete('obsolete.txt')
            ->move('src/Price.php', 'src/Pricing/Price.php')
            ->write('src/Pricing/Price.php', str_replace('price line 15', 'price line fifteen', $price))
            ->move('src/Legacy/Helper.php', 'src/Support/Helper.php');
        $repo->commit('v2');
        $repo->tag('v2');

        return $repo;
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, '--no-ansi', ...$args], null, ['COLUMNS' => '200']);
        $process->setTimeout(60);
        $process->run();

        return $process;
    }
}
