<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\TestCases;

use PHPUnit\Framework\TestCase;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\TransientException;
use QaImpact\Store\StoredReport;
use QaImpact\TestCases\Generator;
use QaImpact\TestCases\ReportDigest;
use QaImpact\TestCases\TestCaseSet;
use QaImpact\Tests\Support\FakeWriter;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Unit\Store\ReportStoreTest;

final class GeneratorTest extends TestCase
{
    public const array ENTRY_POINTS = [
        'ep:cron:acme_sales_reprice',
        'ep:http:frontend:acme_cart/index/add',
        'ep:rest:POST:/V1/acme/cart/items',
        'ep:soap:Acme\Cart\Api\CartItemManagementInterface::add',
    ];

    public function testTheDigestCarriesWhatATesterNeedsAndNoSourceCode(): void
    {
        $digest = ReportDigest::from(self::report(), self::document());

        self::assertSame(self::ENTRY_POINTS, array_values(array_intersect(self::ENTRY_POINTS, $digest->entryPoints)));
        self::assertCount(4, $digest->entryPoints);
        self::assertSame([], $digest->omitted);
        $json = $digest->json();
        self::assertStringContainsString('44b6088ba0 v2: 10% discount from 10 items', $json, 'the commit messages');
        self::assertStringContainsString('M app/code/Acme/Pricing/Model/PriceCalculator.php', $json);
        self::assertStringContainsString('Acme\\\\Cart\\\\Controller\\\\Index\\\\Add::execute() → Acme\\\\Cart\\\\Model\\\\CartItemManagement::add() [call, property $items] at app/code/Acme/Cart/Controller/Index/Add.php:15', $json, 'the evidence path, step by step');
        self::assertStringContainsString('A customer adds a product to the cart through the API', $json, 'the existing scenario');
        self::assertFalse($digest->data['limits']['long_paths_shortened']);
    }

    public function testALargeReportIsCutDownAndSaysWhat(): void
    {
        $document = self::document();
        $template = $document['entry_points'][0];
        $steps = $template['paths'][0]['steps'];
        $document['entry_points'] = [];
        for ($n = 0; $n < ReportDigest::MAX_ENTRY_POINTS + 5; ++$n) {
            $entryPoint = $template;
            $entryPoint['id'] = 'ep:cron:job_' . $n;
            $entryPoint['strength'] = $n < 5 ? 'inferred' : 'proven';
            $entryPoint['hops'] = 20;
            $entryPoint['paths'][0]['steps'] = array_fill(0, 20, $steps[0]);
            $document['entry_points'][] = $entryPoint;
        }

        $digest = ReportDigest::from(self::report(), $document);

        self::assertCount(ReportDigest::MAX_ENTRY_POINTS, $digest->entryPoints);
        self::assertSame(['ep:cron:job_0', 'ep:cron:job_1', 'ep:cron:job_2', 'ep:cron:job_3', 'ep:cron:job_4'], $digest->omitted, 'the weakest evidence is left out first');
        self::assertCount(ReportDigest::MAX_STEPS + 1, $digest->data['entry_points'][0]['path_from_entry_point_to_change']);
        self::assertStringContainsString('… 12 more step(s) …', $digest->json());
        self::assertTrue($digest->data['limits']['long_paths_shortened']);
        self::assertSame(ReportDigest::MAX_ENTRY_POINTS + 5, $digest->data['limits']['entry_points_in_report']);
    }

    public function testTheTestCasesAreCheckedAndSavedWithWhereTheyCameFrom(): void
    {
        $writer = new FakeWriter([FakeWriter::answer(\array_slice(self::ENTRY_POINTS, 0, 3))]);
        $generator = new Generator($writer, static fn(): \DateTimeImmutable => new \DateTimeImmutable('2026-12-11 10:00:00 UTC'));

        $document = $generator->generate(self::report(), self::document());

        self::assertCount(1, $writer->requests);
        self::assertStringContainsString('Magento 2 store', $writer->requests[0]['system']);
        self::assertSame(TestCaseSet::outputSchema(), $writer->requests[0]['schema']);
        self::assertCount(9, $document['test_cases']);
        self::assertSame('TC-001', $document['test_cases'][0]['id']);
        self::assertSame(['ep:soap:Acme\Cart\Api\CartItemManagementInterface::add'], $document['entry_points_without_cases'], 'what the model left out is named');
        self::assertSame(['project' => 'shop', 'id' => '20260112T090000Z-44b6088ba0da', 'result_sha256' => str_repeat('a', 64)], $document['report']);
        self::assertSame('2026-12-11T10:00:00Z', $document['generator']['generated_at']);
        self::assertSame(['input_tokens' => 1000, 'output_tokens' => 500], $document['generator']['usage']);
        SchemaAssert::valid(SchemaAssert::TEST_CASES, json_encode($document, \JSON_THROW_ON_ERROR));
    }

    public function testARejectedAnswerIsAskedForOnceMoreWithTheReasons(): void
    {
        $bad = json_encode(['summary' => '', 'test_cases' => [[
            'title' => 'Made up', 'type' => 'smoke', 'priority' => 'high', 'entry_points' => ['ep:rest:GET:/V1/made-up'],
            'related_files' => [], 'preconditions' => [], 'steps' => ['x'], 'expected_result' => 'y', 'test_data' => '', 'assumptions' => [],
        ]]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $writer = new FakeWriter([$bad, FakeWriter::answer(self::ENTRY_POINTS)]);

        $document = (new Generator($writer))->generate(self::report(), self::document());

        self::assertCount(2, $writer->requests);
        self::assertStringContainsString('test_cases[0].type must be one of happy, negative, edge.', $writer->requests[1]['user']);
        self::assertStringContainsString('ep:rest:GET:/V1/made-up, which the report does not list', $writer->requests[1]['user']);
        self::assertSame(2, $document['generator']['attempts']);
        self::assertSame(['input_tokens' => 2000, 'output_tokens' => 1000], $document['generator']['usage']);
        self::assertSame([], $document['entry_points_without_cases']);
    }

    public function testTwoRejectedAnswersFail(): void
    {
        $this->expectException(TransientException::class);
        $this->expectExceptionMessage('The answer is not a JSON object.');

        (new Generator(new FakeWriter(['not json', 'still not json'])))->generate(self::report(), self::document());
    }

    public function testAReportWithNothingToTestIsRefusedWithoutAsking(): void
    {
        $writer = new FakeWriter([]);
        try {
            (new Generator($writer))->generate(self::report(), ['entry_points' => [], 'partial_reasons' => []] + self::document());
            self::fail('No exception');
        } catch (InvalidInputException $e) {
            self::assertStringContainsString('nothing to write test cases for', $e->getMessage());
        }
        self::assertSame([], $writer->requests);
    }

    public function testThePromptTakesTheFrameworkFromTheReport(): void
    {
        $digest = ReportDigest::from(self::report(), self::document());
        self::assertSame(['magento'], $digest->frameworks);
        self::assertSame(['magento'], $digest->data['frameworks'], 'the model is told too');

        $magento = Generator::systemPrompt(['magento']);
        self::assertStringContainsString('a QA team that tests a Magento 2 store.', $magento);
        self::assertStringContainsString("\n\nAbout Magento 2:\n", $magento);
        self::assertStringNotContainsString('Laravel', $magento);

        $laravel = Generator::systemPrompt(['laravel']);
        self::assertStringContainsString('a QA team that tests a Laravel application.', $laravel);
        self::assertStringContainsString("\n\nAbout Laravel:\n", $laravel);
        self::assertStringNotContainsString('Magento', $laravel);

        $unknown = Generator::systemPrompt(['symfony']);
        self::assertStringContainsString('a QA team that tests a web application.', $unknown);
        self::assertStringNotContainsString('About ', $unknown);
        self::assertStringContainsString("should focus.\n\nAnswer with the JSON object only", $unknown);

        self::assertStringContainsString('tests a Magento 2 store and a Laravel application.', Generator::systemPrompt(['magento', 'laravel']));
        foreach ([$magento, $laravel, $unknown] as $prompt) {
            self::assertStringNotContainsString('{{', $prompt);
        }
    }

    public function testALaravelReportWithOnlyAnUntracedFileIsWrittenForLaravel(): void
    {
        $document = ['tool' => ['name' => 'qa-impact', 'version' => '0.2.0', 'adapters' => ['laravel' => '1']], 'entry_points' => [], 'partial_reasons' => [
            ['code' => 'untraced_file', 'message' => 'Changed configuration reaches no entry point.', 'path' => 'config/services.php'],
        ]] + self::document();
        $answer = json_decode(FakeWriter::answer(['ep:a']), true, flags: \JSON_THROW_ON_ERROR);
        $answer['test_cases'] = [['entry_points' => [], 'related_files' => ['config/services.php']] + $answer['test_cases'][0]];
        $writer = new FakeWriter([json_encode($answer, \JSON_THROW_ON_ERROR)]);

        $result = (new Generator($writer))->generate(self::report(), $document);

        self::assertStringContainsString('tests a Laravel application.', $writer->requests[0]['system']);
        self::assertStringContainsString('"frameworks": [' . "\n" . '        "laravel"', $writer->requests[0]['user']);
        self::assertCount(1, $result['test_cases']);
    }

    public function testAnAnswerInAMarkdownFenceIsAccepted(): void
    {
        $parsed = TestCaseSet::parse("```json\n" . FakeWriter::answer(['ep:a']) . "\n```", ['ep:a']);

        self::assertSame([], $parsed['errors']);
        self::assertCount(3, $parsed['cases']);
    }

    public function testACaseNeedsAnEntryPointOrAFile(): void
    {
        $answer = json_decode(FakeWriter::answer(['ep:a']), true, flags: \JSON_THROW_ON_ERROR);
        $answer['test_cases'][0]['entry_points'] = [];
        $answer['test_cases'][1]['entry_points'] = [];
        $answer['test_cases'][1]['related_files'] = ['app/design/frontend/Acme/default/Magento_Theme/templates/banner.phtml'];
        $answer['test_cases'][2]['steps'] = [];

        $parsed = TestCaseSet::parse(json_encode($answer, \JSON_THROW_ON_ERROR), ['ep:a']);

        self::assertSame(['test_cases[0] names no entry point and no related file.', 'test_cases[2].steps is empty.'], $parsed['errors']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        $document = json_decode(ReportStoreTest::json(), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document));

        return $document;
    }

    public static function report(): StoredReport
    {
        return new StoredReport(
            project: 'shop',
            id: '20260112T090000Z-44b6088ba0da',
            environment: null,
            mode: 'explicit',
            base: ReportStoreTest::BASE,
            head: ReportStoreTest::HEAD,
            status: 'complete',
            generatedAt: '2026-01-12T09:00:00Z',
            entryPoints: 4,
            scenarios: 1,
            uncovered: 3,
            hasTestCases: false,
            resultSha256: str_repeat('a', 64),
            commits: [['sha' => ReportStoreTest::HEAD, 'subject' => 'v2: 10% discount from 10 items', 'merge_request' => null, 'title' => null]],
        );
    }
}
