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
#[RequiresPhpExtension('phar')]
final class DebugBundleTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    private static TempGitRepo $repo;

    /** @var list<string> */
    private static array $common = [];

    public static function setUpBeforeClass(): void
    {
        self::$repo = AcmeShopFixture::create();
        self::$common = ['--repo=' . self::$repo->path, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2'];
    }

    public function testTheBundleHoldsTheResultConfigurationAndVersionsWithoutSources(): void
    {
        $zip = TempDirectory::create() . '/bundle.zip';
        $env = ['SOURCE_DATE_EPOCH' => '1767225600'];
        $process = $this->cli(['analyze', ...self::$common, '--format=json', '--debug-bundle=' . $zip], env: $env);

        self::assertStringContainsString('Wrote debug bundle ' . $zip . ' (no source files; add them with --include-sources)', $process->getErrorOutput());
        $entries = self::entries($zip);
        self::assertSame(['README.txt', 'config.json', 'environment.json', 'qa-impact.json', 'qa-impact.md'], array_keys($entries));
        self::assertSame($process->getOutput(), $entries['qa-impact.json'], 'the bundle holds the same result the command printed');
        self::assertStringContainsString('<a id="ep:cron:acme_checkout_reminder"></a>', $entries['qa-impact.md']);

        $environment = json_decode($entries['environment.json'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($environment);
        self::assertSame(\PHP_VERSION, $environment['php']);
        self::assertStringStartsWith('git version ', $environment['git']);
        self::assertSame('qa-impact', $environment['tool']['name']);
        self::assertContains('--repo=<repo>', $environment['command']);

        $config = json_decode($entries['config.json'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertSame('<repo>', $config['repo']);
        self::assertSame(8, $config['settings']['analysis.max_depth']['value']);
        foreach (['config.json', 'environment.json'] as $name) {
            self::assertStringNotContainsString(self::$repo->path, $entries[$name], $name . ' does not reveal where the repository is');
        }
    }

    public function testIncludeSourcesAddsTheChangedFilesAndTheFilesTheEvidenceCites(): void
    {
        $out = TempDirectory::create() . '/out';
        $process = $this->cli(['analyze', ...self::$common, '--out=' . $out, '--debug-bundle', '--include-sources']);

        self::assertFileExists($out . '/qa-impact.json');
        $entries = self::entries($out . '/qa-impact-bundle.zip');
        $v1 = trim(self::$repo->git('rev-parse', 'v1'));
        $v2 = trim(self::$repo->git('rev-parse', 'v2'));
        $changed = AcmeShopFixture::DEFAULT_GREETER;

        // The changed file at both revisions, with its content at each.
        self::assertSame(self::$repo->git('show', 'v1:' . $changed), $entries["sources/{$v1}/{$changed}"]);
        self::assertSame(self::$repo->read($changed), $entries["sources/{$v2}/{$changed}"]);
        // A file on an evidence path: the cron job's crontab.xml and the class that calls the changed code.
        self::assertArrayHasKey("sources/{$v2}/" . AcmeShopFixture::CHECKOUT . '/etc/crontab.xml', $entries);
        self::assertArrayHasKey("sources/{$v2}/" . AcmeShopFixture::CART . '/Model/Adder.php', $entries);
        // Unrelated code is left out.
        self::assertArrayNotHasKey("sources/{$v2}/" . AcmeShopFixture::REPORTS . '/Model/Report.php', $entries);

        $sources = \count(array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'sources/')));
        self::assertStringContainsString(\sprintf('(%d source file(s))', $sources), $process->getErrorOutput());
        self::assertStringContainsString('These are your project\'s code', $entries['README.txt']);
    }

    public function testInvalidUseExits2(): void
    {
        self::assertStringContainsString(
            '--include-sources is only used with --debug-bundle',
            $this->cli(['analyze', ...self::$common, '--include-sources'], ExitCode::InvalidInput->value)->getErrorOutput(),
        );
        self::assertStringContainsString(
            'must be a .zip file',
            $this->cli(['analyze', ...self::$common, '--debug-bundle=' . TempDirectory::create() . '/bundle.tar'], ExitCode::InvalidInput->value)->getErrorOutput(),
        );
    }

    /**
     * @return array<string, string> entry name below qa-impact-bundle/ => content, sorted by name
     */
    private static function entries(string $zip): array
    {
        self::assertFileExists($zip);
        $prefix = 'phar://' . $zip . '/qa-impact-bundle/';
        $entries = [];
        foreach (new \RecursiveIteratorIterator(new \PharData($zip)) as $file) {
            \assert($file instanceof \SplFileInfo);
            self::assertStringStartsWith($prefix, $file->getPathname());
            $entries[substr($file->getPathname(), \strlen($prefix))] = (string) file_get_contents($file->getPathname());
        }
        ksort($entries, \SORT_STRING);

        return $entries;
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
