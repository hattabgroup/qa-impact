<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class AnalyzeCommandTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    /** @var list<string> */
    private static array $common = [];

    public static function setUpBeforeClass(): void
    {
        $repo = AcmeShopFixture::create();
        self::$common = ['--repo=' . $repo->path, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2'];
    }

    public function testWritesJsonAndMarkdownIntoTheOutputDirectory(): void
    {
        $out = TempDirectory::create() . '/report';
        $process = $this->cli(['analyze', ...self::$common, '--out=' . $out]);

        self::assertMatchesRegularExpression('/^QA Impact [0-9a-f]{7}\.\.[0-9a-f]{7}: complete, 6 entry point\(s\), 1 changed symbol\(s\), 0 scenario\(s\) to run, 6 entry point\(s\) without a scenario\nWrote .*qa-impact\.json\nWrote .*qa-impact\.md\n$/', $process->getOutput());
        $doc = json_decode((string) file_get_contents($out . '/qa-impact.json'), true);
        self::assertSame('complete', $doc['status']);
        self::assertCount(6, $doc['entry_points']);

        $markdown = (string) file_get_contents($out . '/qa-impact.md');
        self::assertStringContainsString('**Status: COMPLETE** · 0 scenario(s) to run · 6 entry point(s) without a scenario · 6 entry point(s) reached · 1 changed symbol(s)', $markdown);
        self::assertStringContainsString('<a id="ep:cron:acme_checkout_reminder"></a>', $markdown);
        // Every finding id in the JSON has an anchor in the Markdown.
        foreach ([...array_column($doc['entry_points'], 'id'), ...array_column($doc['changed_symbols'], 'id')] as $id) {
            self::assertStringContainsString('<a id="' . htmlspecialchars($id, \ENT_QUOTES) . '"></a>', $markdown);
        }
    }

    public function testPrintsTheReportAndIsReproducible(): void
    {
        $env = ['SOURCE_DATE_EPOCH' => '1767225600'];
        $first = $this->cli(['analyze', ...self::$common, '--format=json'], env: $env)->getOutput();
        $second = $this->cli(['analyze', ...self::$common, '--format=json'], env: $env)->getOutput();

        self::assertSame($first, $second);
        self::assertStringContainsString('"generated_at": "2026-01-01T00:00:00Z"', $first);
        self::assertStringStartsWith('# QA Impact — ', $this->cli(['analyze', ...self::$common])->getOutput());
    }

    public function testPartialResultExits3AndStillWritesTheFiles(): void
    {
        $out = TempDirectory::create();
        $process = $this->cli(['analyze', ...self::$common, '--set', 'analysis.max_depth=1', '--out=' . $out], ExitCode::Partial->value);

        self::assertStringContainsString(': PARTIAL,', $process->getOutput());
        self::assertFileExists($out . '/qa-impact.json');
        self::assertStringContainsString('> **Partial result.**', (string) file_get_contents($out . '/qa-impact.md'));
    }

    public function testInvalidInputExits2(): void
    {
        self::assertStringContainsString('Unsupported --format "text"', $this->cli(['analyze', ...self::$common, '--format=text'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('Pass --base', $this->cli(['analyze', '--repo=' . substr(self::$common[0], 7)], ExitCode::InvalidInput->value)->getErrorOutput());
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     */
    private function cli(array $args, int $expectedExit = 0, array $env = []): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args], null, $env);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
