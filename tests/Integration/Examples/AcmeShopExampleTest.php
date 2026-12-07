<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Examples;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

/**
 * The public example (examples/acme-shop): it builds the same commits every time, and the tool's report for
 * v1..v2 matches the committed expected report. When a change alters the report on purpose, regenerate it as
 * examples/acme-shop/README.md describes.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class AcmeShopExampleTest extends TestCase
{
    private const string EXAMPLE = __DIR__ . '/../../../examples/acme-shop';
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    public function testTheReportMatchesTheExpectedReport(): void
    {
        $repo = TempDirectory::create() . '/acme';
        (new Process(['bash', self::EXAMPLE . '/build.sh', $repo]))->mustRun();

        $analyze = new Process(
            [\PHP_BINARY, self::BIN, 'analyze', '--repo=' . $repo, '--cache-dir=' . TempDirectory::create(), '--base=v1', '--head=v2', '--format=json'],
            env: ['SOURCE_DATE_EPOCH' => '1768208400'],
        );
        $analyze->run();
        self::assertSame(0, $analyze->getExitCode(), $analyze->getErrorOutput());

        $json = $analyze->getOutput();
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        self::assertSame(
            self::comparable((string) file_get_contents(self::EXAMPLE . '/expected/qa-impact.json')),
            self::comparable($json),
            'The acme-shop report changed. If that is intended, regenerate examples/acme-shop/expected (see its README).',
        );
        self::assertFileEquals(self::EXAMPLE . '/expected/qa-impact.json', $repo . '/expected/qa-impact.json', 'build.sh commits expected/');
    }

    /**
     * The result without `run` (the date) and `tool` (the version), which change between runs and releases.
     *
     * @return array<string, mixed>
     */
    private static function comparable(string $json): array
    {
        $result = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        unset($result['run'], $result['tool']);

        /** @var array<string, mixed> $result */
        return $result;
    }
}
