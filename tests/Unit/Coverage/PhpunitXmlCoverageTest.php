<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Coverage;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Coverage\CoverageMap;
use QaImpact\Coverage\PhpunitXmlCoverage;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Tests\Support\PhpunitXmlCoverageFixture;
use QaImpact\Tests\Support\TempDirectory;

#[RequiresPhpExtension('dom')]
final class PhpunitXmlCoverageTest extends TestCase
{
    // charge() spans lines 5-11; the change is line 9.
    private const string PAYMENT = "<?php\n\nclass PaymentService\n{\n    public function charge(int \$amount): void\n    {\n        \$this->log(\$amount);\n        if (\$amount > 0) {\n            \$this->gateway()->charge(\$amount);\n        }\n    }\n}\n";

    public function testReadsTheIndexPathsAndHashesAndParsesAFileOnlyWhenAsked(): void
    {
        $coverage = PhpunitXmlCoverage::load(self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [
                9 => ['Tests\Feature\CheckoutTest::testPays', 'Tests\Unit\PaymentServiceTest::testCharge with data set #1'],
            ]],
            'Helpers.php' => ['sha1' => sha1('<?php'), 'lines' => [1 => ['Tests\Unit\HelpersTest::testFormat']]],
        ]));

        self::assertSame(['Helpers.php', 'Services/PaymentService.php'], array_map(static fn($e): string => $e->path, $coverage->entries));
        self::assertSame(0, $coverage->parsedCount());
        $payment = $coverage->file($coverage->entries[1]);
        self::assertSame(1, $coverage->parsedCount());
        self::assertSame(['Tests\Feature\CheckoutTest::testPays', 'Tests\Unit\PaymentServiceTest::testCharge with data set #1'], $payment->testsBetween(5, 11));
        self::assertSame([], $payment->testsBetween(1, 4), 'the <source> section\'s <line no="1"> is not a coverage line');
    }

    public function testOnlyTheMatchedChangedFilesAreParsed(): void
    {
        $directory = self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [9 => ['Tests\Feature\CheckoutTest::testPays']]],
            'Unrelated/Big.php' => ['sha1' => sha1('<?php // big'), 'lines' => []],
        ]);
        // An unchanged file's XML is never opened, so even a broken one costs nothing.
        file_put_contents($directory . '/Unrelated/Big.php.xml', '<not xml');
        $coverage = PhpunitXmlCoverage::load($directory);

        $map = CoverageMap::resolve($coverage, ['app/Services/PaymentService.php' => ['contents' => self::PAYMENT, 'changed' => [[9, 9]]]]);

        self::assertSame(1, $coverage->parsedCount());
        self::assertSame(['tests' => ['Tests\Feature\CheckoutTest::testPays'], 'scope' => 'changed_lines'], $map->testsFor('app/Services/PaymentService.php', 5, 11));
    }

    public function testATestThatRanOnlyOtherLinesOfTheSymbolIsNotLinkedWhenAChangedLineRan(): void
    {
        $coverage = PhpunitXmlCoverage::load(self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [
                7 => ['Tests\Unit\LoggingTest::testLogsZero', 'Tests\Feature\CheckoutTest::testPays'],
                8 => ['Tests\Unit\LoggingTest::testLogsZero', 'Tests\Feature\CheckoutTest::testPays'],
                9 => ['Tests\Feature\CheckoutTest::testPays'],
            ]],
        ]));

        $changedLine = CoverageMap::resolve($coverage, ['app/Services/PaymentService.php' => ['contents' => self::PAYMENT, 'changed' => [[9, 9]]]]);
        self::assertSame(['tests' => ['Tests\Feature\CheckoutTest::testPays'], 'scope' => 'changed_lines'], $changedLine->testsFor('app/Services/PaymentService.php', 5, 11));

        // A removal or a signature change leaves no executed changed line: the whole symbol counts.
        $signature = CoverageMap::resolve($coverage, ['app/Services/PaymentService.php' => ['contents' => self::PAYMENT, 'changed' => [[5, 5]]]]);
        self::assertSame(['tests' => ['Tests\Feature\CheckoutTest::testPays', 'Tests\Unit\LoggingTest::testLogsZero'], 'scope' => 'symbol'], $signature->testsFor('app/Services/PaymentService.php', 5, 11));
    }

    public function testMatchesARepositoryPathByItsPathBelowTheSourceRoot(): void
    {
        $coverage = PhpunitXmlCoverage::load(self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => []],
        ]));

        self::assertCount(1, $coverage->candidates('app/Services/PaymentService.php'));
        self::assertCount(1, $coverage->candidates('Services/PaymentService.php'));
        // A directory name that only ends the same way is another file.
        self::assertSame([], $coverage->candidates('app/OtherServices/PaymentService.php'));
    }

    public function testOnlyAFileWithTheHeadContentsLinksTests(): void
    {
        $coverage = PhpunitXmlCoverage::load(self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [9 => ['Tests\Feature\CheckoutTest::testPays']]],
            'Services/RefundService.php' => ['sha1' => sha1('<?php // measured before the change'), 'lines' => [3 => ['Tests\Feature\RefundTest::testRefunds']]],
        ]));

        $map = CoverageMap::resolve($coverage, [
            'app/Services/RefundService.php' => ['contents' => '<?php // the head contents', 'changed' => [[1, 1]]],
            'app/Services/PaymentService.php' => ['contents' => self::PAYMENT, 'changed' => [[9, 9]]],
            'app/Models/Order.php' => ['contents' => '<?php', 'changed' => [[1, 1]]],
        ]);

        self::assertSame([], $map->testsFor('app/Services/RefundService.php', 1, 10)['tests'], 'stale coverage names tests for lines that moved');
        self::assertSame(['files_matched' => 1, 'files_stale' => 1, 'files_not_covered' => 1], $map->counters());
        self::assertSame(['app/Services/RefundService.php'], $map->stale);
        self::assertCount(1, $map->warnings());
        self::assertStringContainsString('app/Services/RefundService.php', $map->warnings()[0]);
    }

    public function testRejectsAReportWithoutHashesAndNamesTheVersionThatWritesThem(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessageMatches('/no SHA-1 hash.*PHPUnit 12\.5 or later \(php-code-coverage 12\.5\.0/');

        PhpunitXmlCoverage::load(self::report(['A.php' => ['sha1' => null, 'lines' => []]]));
    }

    public function testRejectsADirectoryThatIsNotAPhpunitXmlReport(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('cannot read');

        PhpunitXmlCoverage::load(TempDirectory::create('qa-impact-coverage-'));
    }

    public function testRejectsAnIndexEntryOutsideTheReport(): void
    {
        $directory = self::report(['A.php' => ['sha1' => sha1('<?php'), 'lines' => []]]);
        file_put_contents($directory . '/index.xml', str_replace('href="A.php.xml"', 'href="../secret.xml"', (string) file_get_contents($directory . '/index.xml')));

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('outside the report');

        PhpunitXmlCoverage::load($directory);
    }

    public function testRejectsACloverReport(): void
    {
        $directory = TempDirectory::create('qa-impact-coverage-');
        file_put_contents($directory . '/index.xml', '<?xml version="1.0"?><coverage generated="1"><project timestamp="1"/></coverage>');

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('not a PHPUnit XML coverage index');

        PhpunitXmlCoverage::load($directory);
    }

    /**
     * @param array<string, array{sha1: string|null, lines: array<int, list<string>>}> $files
     */
    private static function report(array $files): string
    {
        return PhpunitXmlCoverageFixture::write(TempDirectory::create('qa-impact-coverage-'), '/builds/acme/shop/app', $files);
    }
}
