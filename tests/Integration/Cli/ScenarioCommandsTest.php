<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Unit\Scenario\CatalogLoaderTest;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ScenarioCommandsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    private static string $repo;
    private static string $cache;
    private static string $catalogs;

    public static function setUpBeforeClass(): void
    {
        self::$repo = AcmeShopFixture::create()->path;
        self::$cache = TempDirectory::create();
        // Catalogs live outside the target repository here; the tool never writes into it.
        self::$catalogs = TempDirectory::create();
        mkdir(self::$catalogs . '/qa');
        file_put_contents(self::$catalogs . '/qa/greeting.yml', CatalogLoaderTest::TEAM_CATALOG);
        file_put_contents(self::$catalogs . '/qa/typos.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: TYPO-001
                title: Selectors that match nothing at HEAD
                priority: low
                entry_points:
                  - rest: "GET /V1/acme/greetings"
                  - symbol: 'Acme\Greeting\Model\DefaultGreeter::great'
                  - module: Acme_Greetings
                  - event: acme_greeting_never
                  - cron: acme_checkout_reminder
                  - view: app/code/Acme/Greeting/view/frontend/templates/missing.phtml
                steps: [x]
                expected: [{outcome: y, source: {type: qa-lead, ref: "QA lead, 2026-11-26"}}]

            YAML);
        file_put_contents(self::$catalogs . '/qa/broken.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: BROKEN-001
                title: No source
                priority: high
                entry_points: [{cron: acme_checkout_reminder}]
                expected:
                  - outcome: "Something happens"

            YAML);
    }

    public function testValidateReportsWarningsForSelectorsThatMatchNothing(): void
    {
        $process = $this->cli(['scenarios:validate', '--repo=' . self::$repo, '--cache-dir=' . self::$cache, self::$catalogs . '/qa/greeting.yml', self::$catalogs . '/qa/typos.yml']);

        $lines = explode("\n", trim($process->getOutput()));
        self::assertMatchesRegularExpression('/^Catalog OK: 3 scenario\(s\) \(1 retired\) in 2 file\(s\), selectors checked against HEAD \([0-9a-f]{7}\), 5 warning\(s\)$/', $lines[0]);
        $warnings = array_map(static fn(string $l): string => (string) preg_replace('/ at [0-9a-f]{7}$/', '', $l), \array_slice($lines, 1));
        $file = self::$catalogs . '/qa/typos.yml';
        self::assertSame([
            "warning: {$file}:7: TYPO-001: selector \"rest: GET /V1/acme/greetings\" matches no entry point indexed",
            "warning: {$file}:8: TYPO-001: selector \"symbol: Acme\\Greeting\\Model\\DefaultGreeter::great\" matches no symbol indexed",
            "warning: {$file}:9: TYPO-001: selector \"module: Acme_Greetings\" matches no module indexed",
            "warning: {$file}:10: TYPO-001: selector \"event: acme_greeting_never\" matches no event dispatch or observer indexed",
            "warning: {$file}:12: TYPO-001: selector \"view: app/code/Acme/Greeting/view/frontend/templates/missing.phtml\" matches no file indexed",
        ], $warnings);
    }

    public function testValidateFailsWithFileAndLine(): void
    {
        $process = $this->cli(['scenarios:validate', '--repo=' . self::$repo, '--syntax-only', self::$catalogs . '/qa/broken.yml'], ExitCode::InvalidInput->value);

        self::assertStringContainsString(self::$catalogs . '/qa/broken.yml:8: BROKEN-001: expected[0] "Something happens" has no "source"', $process->getErrorOutput());
    }

    public function testAnalyzeWithACatalogAndRenderTheSavedResult(): void
    {
        $out = TempDirectory::create();
        $process = $this->cli(['analyze', '--repo=' . self::$repo, '--cache-dir=' . self::$cache, '--base=v1', '--head=v2', '--set', 'scenarios.catalogs=' . self::$catalogs . '/qa/greeting.yml', '--out=' . $out]);
        self::assertStringContainsString('complete, 6 entry point(s), 1 changed symbol(s), 1 scenario(s) to run, 5 entry point(s) without a scenario', $process->getOutput());

        $markdown = (string) file_get_contents($out . '/qa-impact.md');
        self::assertStringContainsString('<a id="scn:ACME-GREET-001"></a>', $markdown);
        // report:render gives exactly what analyze wrote.
        self::assertSame($markdown, $this->cli(['report:render', $out . '/qa-impact.json'])->getOutput());
        $this->cli(['report:render', $out . '/qa-impact.json', '--out=' . $out . '/again.md']);
        self::assertFileEquals($out . '/qa-impact.md', $out . '/again.md');
    }

    public function testAnalyzeRejectsAnInvalidCatalogBeforeAnalysing(): void
    {
        $process = $this->cli(['analyze', '--repo=' . self::$repo, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2', '--set', 'scenarios.catalogs=' . self::$catalogs . '/qa/broken.yml'], ExitCode::InvalidInput->value);

        self::assertStringContainsString('qa/broken.yml:8:', $process->getErrorOutput());
    }

    public function testRenderRejectsWhatIsNotAVersion1Result(): void
    {
        $dir = TempDirectory::create();
        file_put_contents($dir . '/old.json', '{"schema_version": "1.0-draft"}');
        file_put_contents($dir . '/v2.json', '{"schema_version": "2.0"}');
        file_put_contents($dir . '/bad.json', '{');

        self::assertStringContainsString('not valid JSON', $this->cli(['report:render', $dir . '/bad.json'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('schema version 1.x (schema_version: "2.0")', $this->cli(['report:render', $dir . '/v2.json'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('not found', $this->cli(['report:render', $dir . '/none.json'], ExitCode::InvalidInput->value)->getErrorOutput());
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
