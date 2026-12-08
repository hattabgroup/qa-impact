<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ReportStoreCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    private static TempGitRepo $repo;

    /** @var list<string> */
    private static array $common = [];

    public static function setUpBeforeClass(): void
    {
        self::$repo = AcmeShopFixture::create();
        self::$common = ['analyze', '--repo=' . self::$repo->path, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2'];
    }

    public function testAnalyzeKeepsTheReportInTheStoreWhereItIsFoundByCommitMessageOrHash(): void
    {
        $store = TempDirectory::create() . '/store';
        $out = TempDirectory::create() . '/out';
        $analyze = $this->cli([...self::$common, '--out=' . $out, '--store=' . $store, '--project=acme']);
        self::assertMatchesRegularExpression('#Stored the report as acme/\d{8}T\d{6}Z-[0-9a-f]{12} in #', $analyze->getErrorOutput());

        $found = self::json($this->cli(['reports:list', '--store=' . $store, '--search=friendlier', '--format=json'])->getOutput());
        self::assertSame(1, $found['total']);
        $report = $found['reports'][0];
        $result = self::json((string) file_get_contents($out . '/qa-impact.json'));
        self::assertIsArray($result['entry_points']);
        self::assertIsArray($result['scenarios']);
        self::assertIsArray($result['uncovered_entry_points']);
        self::assertSame(
            ['acme', trim(self::$repo->git('rev-parse', 'v2')), \count(array_unique(array_column($result['entry_points'], 'id'))), \count($result['scenarios']), \count($result['uncovered_entry_points'])],
            [$report['project'], $report['head'], $report['entry_points'], $report['scenarios'], $report['uncovered_entry_points']],
        );
        self::assertGreaterThan(0, $report['entry_points']);
        self::assertSame($report['id'], self::json($this->cli(['reports:list', '--store=' . $store, '--search=' . substr($report['head'], 0, 7), '--format=json'])->getOutput())['reports'][0]['id']);
        self::assertSame(0, self::json($this->cli(['reports:list', '--store=' . $store, '--search=nothing-like-this', '--format=json'])->getOutput())['total']);

        $folder = $store . '/reports/acme/' . $report['id'];
        self::assertFileEquals($out . '/qa-impact.json', $folder . '/qa-impact.json');
        self::assertFileEquals($out . '/qa-impact.md', $folder . '/qa-impact.md');
        self::assertStringContainsString('1 of 1 report(s)', $this->cli(['reports:list', '--store=' . $store])->getOutput());
    }

    public function testWithoutOutTheStoredReportIsTheOneThatWasPrintedAndTheProjectIsTheDirectoryName(): void
    {
        $store = TempDirectory::create();
        $json = $this->cli([...self::$common, '--format=json', '--store=' . $store])->getOutput();

        $report = self::json($this->cli(['reports:list', '--store=' . $store, '--format=json'])->getOutput())['reports'][0];
        self::assertSame(basename(self::$repo->path), $report['project']);
        self::assertSame($json, file_get_contents($store . '/reports/' . $report['project'] . '/' . $report['id'] . '/qa-impact.json'));
    }

    public function testAStoreThatCannotBeWrittenOnlyWarns(): void
    {
        $file = TempDirectory::create() . '/a-file';
        file_put_contents($file, '');
        $out = TempDirectory::create();

        $analyze = $this->cli([...self::$common, '--out=' . $out, '--store=' . $file]);
        self::assertStringContainsString('Warning: could not store the report in ' . $file, $analyze->getErrorOutput());
        self::assertFileExists($out . '/qa-impact.json');
    }

    public function testReportsAddBackFillsAStoreAndAddingTwiceChangesNothing(): void
    {
        $out = TempDirectory::create();
        $this->cli([...self::$common, '--out=' . $out]);
        $store = TempDirectory::create();

        $add = ['reports:add', $out . '/qa-impact.json', '--store=' . $store, '--repo=' . self::$repo->path, '--project=shop'];
        $first = $this->cli($add)->getOutput();
        self::assertSame($first, $this->cli($add)->getOutput());
        $list = self::json($this->cli(['reports:list', '--store=' . $store, '--search=friendlier', '--format=json'])->getOutput());
        self::assertSame(1, $list['total'], 'the commit message came from --repo');

        $this->cli(['reports:add', $out . '/qa-impact.json', '--store=' . TempDirectory::create(), '--project=shop']);
    }

    public function testRenderingAsHtmlGivesOnePage(): void
    {
        $out = TempDirectory::create();
        $this->cli([...self::$common, '--out=' . $out]);

        $html = $this->cli(['report:render', $out . '/qa-impact.json', '--format=html'])->getOutput();
        self::assertStringStartsWith('<!DOCTYPE html>', $html);
        self::assertStringContainsString('<a id="ep:cron:acme_checkout_reminder"></a>', $html);
        self::assertStringContainsString('<table>', $html);
        self::assertSame(file_get_contents($out . '/qa-impact.md'), $this->cli(['report:render', $out . '/qa-impact.json'])->getOutput(), 'Markdown stays the default');
    }

    public function testTheDashboardServesTheStore(): void
    {
        $store = TempDirectory::create();
        $this->cli([...self::$common, '--format=json', '--store=' . $store, '--project=acme']);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $server = new Process([\PHP_BINARY, self::BIN, 'dashboard', '--store=' . $store, '--listen=' . $address, '--workers=1']);
        $server->start();
        try {
            $page = false;
            for ($try = 0; $try < 50 && false === $page; ++$try) {
                usleep(100_000);
                $page = @file_get_contents('http://' . $address . '/?q=friendlier');
            }
            self::assertIsString($page, $server->getErrorOutput() . $server->getOutput());
            self::assertStringContainsString('1 report(s)', $page);
            self::assertMatchesRegularExpression('#href="/r/acme/\d{8}T\d{6}Z-[0-9a-f]{12}"#', $page);
            self::assertStringContainsString('with 1 report(s) from', $server->getOutput());
        } finally {
            self::stop($server);
        }
    }

    public function testInvalidUseExits2(): void
    {
        $cases = [
            [[...self::$common, '--store=' . TempDirectory::create(), '--project=../x'], 'Invalid --project'],
            [[...self::$common, '--project=acme'], '--project is only used with --store'],
            [['reports:add', 'qa-impact.json', '--store=' . TempDirectory::create()], 'Pass --project=<name>'],
            [['reports:list', '--store=' . TempDirectory::create()], 'is not a report store'],
            [['reports:list'], '--store=<directory> is required'],
            [['report:render', 'x.json', '--format=pdf'], 'Unsupported --format "pdf"'],
            [['dashboard', '--store=' . TempDirectory::create(), '--listen=5555'], 'Invalid --listen'],
        ];
        foreach ($cases as [$args, $message]) {
            self::assertStringContainsString($message, $this->cli($args, ExitCode::InvalidInput->value)->getErrorOutput(), implode(' ', $args));
        }
    }

    /**
     * Stops the dashboard and the web server it started: without pcntl, `qa-impact dashboard` runs
     * `php -S` as a child, which would outlive it and keep this test's output pipe open.
     */
    private static function stop(Process $server): void
    {
        $pid = $server->getPid();
        foreach (null === $pid ? [] : (glob('/proc/[0-9]*/stat') ?: []) as $stat) {
            $fields = explode(' ', substr((string) @file_get_contents($stat), (int) strrpos((string) @file_get_contents($stat), ')') + 2));
            if (($fields[1] ?? null) === (string) $pid) {
                Process::fromShellCommandline('kill ' . (int) basename(\dirname($stat)))->run();
            }
        }
        $server->stop(1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $text): array
    {
        $json = json_decode($text, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, int $expectedExit = 0): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args]);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
