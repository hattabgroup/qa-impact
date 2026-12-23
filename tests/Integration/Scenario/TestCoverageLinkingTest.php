<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Scenario;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Coverage\PhpunitXmlCoverage;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\PhpunitXmlCoverageFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Test coverage (tests.coverage_xml, ADR 0007): the change to DefaultGreeter::greet() is executed
 * by an API test that never names DefaultGreeter (it goes through the REST endpoint) and by the
 * unit test that references it. Coverage links the first, and adds evidence to the second. A
 * report measured on the old contents links nothing and says so.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class TestCoverageLinkingTest extends TestCase
{
    private const string API_TEST = 'Acme\Greeting\Test\Api\GreetingApiTest::testGreetingIsPolite';
    private const string UNIT_TEST = 'Acme\Greeting\Test\Unit\Model\DefaultGreeterTest::testGreet';
    private const string GREET = 'Acme\Greeting\Model\DefaultGreeter::greet()';

    private static TempGitRepo $repo;

    public static function setUpBeforeClass(): void
    {
        $repo = TempGitRepo::create();
        AcmeShopFixture::writeTo($repo);
        $repo->write(AcmeGreetingFixture::GREETING . '/Test/Unit/Model/DefaultGreeterTest.php', <<<'PHP'
            <?php

            namespace Acme\Greeting\Test\Unit\Model;

            use Acme\Greeting\Model\DefaultGreeter;

            class DefaultGreeterTest
            {
                public function testGreet(): void
                {
                    (new DefaultGreeter($this->eventManager()))->greet('QA');
                }
            }

            PHP);
        $repo->commit('v1');
        $repo->tag('v1');
        $repo->write(AcmeShopFixture::DEFAULT_GREETER, str_replace("return 'Hello ' . \$name;", "return 'Hello, ' . \$name . '.';", $repo->read(AcmeShopFixture::DEFAULT_GREETER)));
        $repo->commit('v2');
        $repo->tag('v2');
        self::$repo = $repo;
    }

    public function testATestThatExecutedTheChangeIsLinkedEvenWithoutAStaticReference(): void
    {
        $result = self::analysis(self::coverageOf($this->headGreeter()));
        $doc = self::document($result);

        self::assertSame('1.3', $doc['schema_version']);
        self::assertSame(['files_matched' => 1, 'files_stale' => 0, 'files_not_covered' => 0], $doc['coverage']['test_coverage']);
        self::assertSame(['test:phpunit:Acme\Greeting\Test\Api\GreetingApiTest', 'test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest'], array_column($doc['tests'], 'id'));
        [$api, $unit] = $doc['tests'];

        // Only coverage shows the API test runs the changed code.
        self::assertSame(['covers_change', 'proven', false, null], [$api['link'], $api['strength'], $api['indexed'], $api['path']]);
        self::assertSame(1, $api['execution_count']);
        self::assertSame(self::API_TEST, $api['executions'][0]['test']);
        self::assertSame(self::GREET, $api['executions'][0]['symbol']);
        self::assertSame(AcmeShopFixture::DEFAULT_GREETER, $api['executions'][0]['path']);
        self::assertMatchesRegularExpression('/^\d+-\d+$/', $api['executions'][0]['lines']);

        // The unit test keeps its static link and gains the execution as evidence.
        self::assertSame('references_change', $unit['link']);
        self::assertSame([self::UNIT_TEST], array_column($unit['executions'], 'test'));

        SchemaAssert::valid(SchemaAssert::RESULT, JsonWriter::encode($result));
        self::assertSame(JsonWriter::encode($result), JsonWriter::encode(self::analysis(self::coverageOf($this->headGreeter()))), 'same input, same output');
        $markdown = (new MarkdownRenderer())->render(json_decode(JsonWriter::encode($result), true));
        self::assertStringContainsString('executed the changed code (coverage, proven)', $markdown);
        self::assertStringContainsString('in `testGreetingIsPolite`', $markdown);
    }

    public function testCoverageMeasuredOnOtherContentsLinksNothingAndSaysSo(): void
    {
        $doc = self::document(self::analysis(self::coverageOf(self::$repo->git('show', 'v1:' . AcmeShopFixture::DEFAULT_GREETER))));

        self::assertSame('1.3', $doc['schema_version'], 'the analysis used test coverage');
        self::assertSame(['files_matched' => 0, 'files_stale' => 1, 'files_not_covered' => 0], $doc['coverage']['test_coverage']);
        self::assertSame(['test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest'], array_column($doc['tests'], 'id'));
        self::assertArrayNotHasKey('executions', $doc['tests'][0]);
        self::assertCount(1, array_filter($doc['input']['warnings'], static fn(string $w): bool => str_contains($w, AcmeShopFixture::DEFAULT_GREETER) && str_contains($w, 'other contents')));
    }

    public function testWithoutCoverageTheResultIsUnchanged(): void
    {
        $without = self::analysis(null);
        $doc = self::document($without);

        self::assertNotSame('1.3', $doc['schema_version']);
        self::assertArrayNotHasKey('test_coverage', $doc['coverage']);
        self::assertSame(['references_change'], array_column($doc['tests'], 'link'));
        self::assertArrayNotHasKey('executions', $doc['tests'][0]);
    }

    private function headGreeter(): string
    {
        return self::$repo->read(AcmeShopFixture::DEFAULT_GREETER);
    }

    /**
     * A report whose source root is app/code, as `phpunit --coverage-xml` writes it when the
     * covered code is below app/code. Every line of the file ran in both tests.
     */
    private static function coverageOf(string $measuredContents): PhpunitXmlCoverage
    {
        $lines = [];
        foreach (range(1, substr_count($measuredContents, "\n") + 1) as $line) {
            $lines[$line] = [self::API_TEST, self::UNIT_TEST];
        }
        $directory = PhpunitXmlCoverageFixture::write(TempDirectory::create('qa-impact-coverage-'), '/builds/acme/shop/app/code', [
            substr(AcmeShopFixture::DEFAULT_GREETER, \strlen('app/code/')) => ['sha1' => sha1($measuredContents), 'lines' => $lines],
        ]);

        return PhpunitXmlCoverage::load($directory);
    }

    private static function analysis(?PhpunitXmlCoverage $coverage): AnalysisResult
    {
        $service = new IndexService(self::$repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository(self::$repo->path)->explicit('v1', 'v2'), generatedAt: 0, testCoverage: $coverage);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(AnalysisResult $result): array
    {
        $doc = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($doc));

        return $doc;
    }
}
