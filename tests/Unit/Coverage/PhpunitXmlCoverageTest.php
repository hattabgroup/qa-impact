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
    private const string PAYMENT = "<?php\n\nclass PaymentService\n{\n    public function charge(): void\n    {\n        \$this->gateway()->charge();\n    }\n}\n";

    public function testReadsPathsHashesAndTheTestsOfEachLine(): void
    {
        $coverage = PhpunitXmlCoverage::load(self::report([
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [
                7 => ['Tests\Feature\CheckoutTest::testPays', 'Tests\Unit\PaymentServiceTest::testCharge with data set #1'],
            ]],
            'Helpers.php' => ['sha1' => sha1('<?php'), 'lines' => [1 => ['Tests\Unit\HelpersTest::testFormat']]],
        ]));

        self::assertSame(['Helpers.php', 'Services/PaymentService.php'], array_map(static fn($f): string => $f->path, $coverage->files));
        $payment = $coverage->files[1];
        self::assertSame(sha1(self::PAYMENT), $payment->sha1);
        self::assertSame(['Tests\Feature\CheckoutTest::testPays', 'Tests\Unit\PaymentServiceTest::testCharge with data set #1'], $payment->testsBetween(5, 8));
        self::assertSame([], $payment->testsBetween(1, 4));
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
            'Services/PaymentService.php' => ['sha1' => sha1(self::PAYMENT), 'lines' => [7 => ['Tests\Feature\CheckoutTest::testPays']]],
            'Services/RefundService.php' => ['sha1' => sha1('<?php // measured before the change'), 'lines' => [3 => ['Tests\Feature\RefundTest::testRefunds']]],
        ]));

        $map = CoverageMap::resolve($coverage, [
            'app/Services/RefundService.php' => '<?php // the head contents',
            'app/Services/PaymentService.php' => self::PAYMENT,
            'app/Models/Order.php' => '<?php',
        ]);

        self::assertSame(['Tests\Feature\CheckoutTest::testPays'], $map->testsFor('app/Services/PaymentService.php', 5, 8));
        self::assertSame([], $map->testsFor('app/Services/RefundService.php', 1, 10), 'stale coverage names tests for lines that moved');
        self::assertSame(['files_matched' => 1, 'files_stale' => 1, 'files_not_covered' => 1], $map->counters());
        self::assertSame(['app/Services/RefundService.php'], $map->stale);
        self::assertCount(1, $map->warnings());
        self::assertStringContainsString('app/Services/RefundService.php', $map->warnings()[0]);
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
     * @param array<string, array{sha1: string, lines: array<int, list<string>>}> $files
     */
    private static function report(array $files): string
    {
        return PhpunitXmlCoverageFixture::write(TempDirectory::create('qa-impact-coverage-'), '/builds/acme/shop/app', $files);
    }
}
