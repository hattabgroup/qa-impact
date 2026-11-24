<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmePricingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

/**
 * End-to-end tests of symbols:changed, symbols:file and symbols:scan, run as subprocesses.
 */
#[CoversNothing]
final class SymbolsCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testSymbolsChangedText(): void
    {
        $repo = AcmePricingFixture::create();

        $process = $this->cli(['symbols:changed', '--repo=' . $repo->path, '--base=v1', '--head=v2']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        self::assertMatchesRegularExpression('/^Comparing v1 \([0-9a-f]{7}\) \.\. v2 \([0-9a-f]{7}\)  \[explicit\]$/', $lines[0]);
        self::assertMatchesRegularExpression('/^body_changed\s+method\s+Acme\\\Pricing\\\Calculator::total\(\)\s+head [0-9a-f]{7} src\/Pricing\/Calculator\.php:11-19$/', $lines[1]);
        self::assertMatchesRegularExpression('/^removed\s+method\s+Acme\\\Pricing\\\Calculator::legacyTotal\(\)\s+base [0-9a-f]{7} src\/Pricing\/Calculator\.php:21-27$/', $lines[2]);
        self::assertSame('Not analysed as PHP (1): README.md (not_php)', $lines[3]);
        self::assertStringNotContainsString('format()', $process->getOutput());
    }

    public function testSymbolsChangedJsonIsStable(): void
    {
        $repo = AcmePricingFixture::create();
        $args = ['symbols:changed', '--repo=' . $repo->path, '--base=v1', '--head=v2', '--format=json'];

        $first = $this->cli($args);
        $second = $this->cli($args);

        self::assertSame(ExitCode::Complete->value, $first->getExitCode(), $first->getErrorOutput());
        self::assertSame($first->getOutput(), $second->getOutput());
        $json = json_decode($first->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame(1, $json['format_version']);
        self::assertSame(['body_changed', 'removed'], array_column($json['changes'], 'change'));
        self::assertSame('acme\pricing\calculator::legacytotal()', $json['changes'][1]['key']);
        self::assertNull($json['changes'][1]['head']);
        self::assertSame(['rev', 'path', 'start_line', 'end_line'], array_keys($json['changes'][1]['base']));
    }

    public function testSymbolsFileShowsTheCartEdgeAtAGivenRevision(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->write(AcmePricingFixture::CART, "<?php // working-tree edit, must be ignored\n");

        $process = $this->cli(['symbols:file', AcmePricingFixture::CART, '--repo=' . $repo->path, '--rev=v2', '--format=json']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $json['rev']);
        self::assertSame(AcmePricingFixture::CART, $json['path']);
        self::assertContains([
            'source' => 'Acme\Pricing\Cart::checkout()',
            'target' => 'Acme\Pricing\Calculator::total()',
            'kind' => 'call',
            'strength' => 'inferred',
            'line' => 16,
            'via' => 'property $calculator',
        ], $json['references']);
    }

    public function testSymbolsFileMissingPathIsAnInputError(): void
    {
        $repo = AcmePricingFixture::create();

        $process = $this->cli(['symbols:file', 'src/Nope.php', '--repo=' . $repo->path]);

        self::assertSame(ExitCode::InvalidInput->value, $process->getExitCode());
        self::assertStringContainsString('No file "src/Nope.php" at HEAD', $process->getErrorOutput());
    }

    public function testSymbolsScanCountsAndListsParseErrors(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->write('src/Broken.php', "<?php\nfunction (\n")->write('notes.txt', 'x');
        $repo->commit('add broken file');

        $process = $this->cli(['symbols:scan', '--repo=' . $repo->path, '--path=src', '--format=json']);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        $json = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame(3, $json['files']);
        self::assertSame(1, $json['files_with_parse_errors']);
        self::assertSame('src/Broken.php', $json['parse_errors'][0]['path']);
        self::assertSame(['class' => 2, 'constant' => 1, 'file' => 2, 'method' => 4, 'property' => 1], $json['symbols']);
    }

    public function testSymbolsChangedReportsParseErrorWithoutFailing(): void
    {
        $repo = TempGitRepo::create()->write('src/A.php', "<?php\nfunction a(): int { return 1; }\n");
        $base = $repo->commit('v1');
        $repo->write('src/A.php', "<?php\nfunction a(): int { return 1 }\n");
        $head = $repo->commit('v2');

        $process = $this->cli(['symbols:changed', '--repo=' . $repo->path, '--base=' . $base, '--head=' . $head]);

        self::assertSame(ExitCode::Complete->value, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('No PHP symbols changed.', $process->getOutput());
        self::assertMatchesRegularExpression('/Not classified, parse errors \(1\):\n  [0-9a-f]{7} src\/A\.php:2  Syntax error/', $process->getOutput());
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
