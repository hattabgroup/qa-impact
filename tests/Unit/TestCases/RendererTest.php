<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\TestCases;

use PHPUnit\Framework\TestCase;
use QaImpact\Report\HtmlRenderer;
use QaImpact\TestCases\Renderer;

final class RendererTest extends TestCase
{
    public function testTheMarkdownGroupsTheCasesByEntryPointAndType(): void
    {
        $markdown = Renderer::markdown(self::document());

        self::assertStringContainsString("# Test cases for shop · 20260112T090000Z-44b6088ba0da\n", $markdown);
        self::assertStringContainsString('3 test case(s), written by claude-opus-5-5 (anthropic) on 2026-12-11 10:00 UTC', $markdown);
        self::assertStringContainsString('## REST `POST /V1/acme/cart/items`', $markdown);
        self::assertLessThan(strpos($markdown, 'TC-001'), (int) strpos($markdown, 'TC-002'), 'the happy path comes first');
        self::assertStringContainsString("1. Call the API with `qty` = 0\n2. Read the cart\n", $markdown);
        self::assertStringContainsString("## Entry points without a test case\n", $markdown);
        self::assertStringContainsString('- cron `acme_sales_reprice`', $markdown);
    }

    public function testModelTextCannotAddHtml(): void
    {
        $html = (new HtmlRenderer())->fragment(Renderer::markdown(self::document()));

        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function testTheCsvIsOneRowPerCaseWithStepsNumberedAndNoFormulas(): void
    {
        $csv = Renderer::csv(self::document());

        self::assertStringStartsWith("\u{FEFF}ID,Type,Priority,Title,", $csv);
        $rows = self::rows(substr($csv, 3));
        self::assertCount(3, $rows);
        self::assertSame('TC-002', $rows[1][0]);
        self::assertSame("1. Add a product\n2. Open the cart", $rows[1][7]);
        self::assertSame("'=HYPERLINK(\"http://example.com\")", $rows[2][3], 'a spreadsheet must not run it');
    }

    /**
     * @return list<list<string|null>> the rows after the header
     */
    private static function rows(string $csv): array
    {
        $stream = fopen('php://memory', 'w+');
        \assert(false !== $stream);
        fwrite($stream, $csv);
        rewind($stream);
        $rows = [];
        while (false !== ($row = fgetcsv($stream, null, ',', '"', ''))) {
            $rows[] = $row;
        }

        return \array_slice($rows, 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $case = static fn(string $id, string $type, string $title, array $steps): array => [
            'id' => $id, 'title' => $title, 'type' => $type, 'priority' => 'high', 'entry_points' => ['ep:rest:POST:/V1/acme/cart/items'],
            'related_files' => [], 'preconditions' => ['A customer token'], 'steps' => $steps, 'expected_result' => 'The API answers 400',
            'test_data' => '', 'assumptions' => [],
        ];

        return [
            'schema_version' => '1.0',
            'report' => ['project' => 'shop', 'id' => '20260112T090000Z-44b6088ba0da', 'result_sha256' => str_repeat('a', 64)],
            'generator' => ['tool' => 'qa-impact', 'tool_version' => '0.1.4', 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'generated_at' => '2026-12-11T10:00:00Z', 'attempts' => 1, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'summary' => 'Prices changed <img src=x onerror=alert(1)>.',
            'test_cases' => [
                $case('TC-001', 'negative', 'Zero quantity is refused', ['Call the API with `qty` = 0', 'Read the cart']),
                $case('TC-002', 'happy', 'A product is added', ['Add a product', 'Open the cart']),
                $case('TC-003', 'edge', '=HYPERLINK("http://example.com")', ['x']),
            ],
            'entry_points_without_cases' => ['ep:cron:acme_sales_reprice'],
            'entry_points_not_sent' => [],
        ];
    }
}
