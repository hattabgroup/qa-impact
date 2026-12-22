<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Scenario;

use PHPUnit\Framework\TestCase;
use QaImpact\Scenario\CatalogException;
use QaImpact\Scenario\CatalogIssue;
use QaImpact\Scenario\CatalogLoader;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Yaml\Yaml;

final class CatalogLoaderTest extends TestCase
{
    public const string TEAM_CATALOG = <<<'YAML'
        version: 1
        scenarios:
          - id: ACME-GREET-001
            title: Greeting API returns the configured greeting
            owner: team-storefront
            priority: high
            entry_points:
              - rest: "GET /V1/acme/greeting"
              - symbol: 'Acme\Greeting\Api\GreeterInterface::greet'
            steps:
              - "Call GET /V1/acme/greeting as guest"
            expected:
              - outcome: "HTTP 200 with greeting text from config"
                source: { type: spec, ref: "SPEC-12" }
            tests:
              - { type: phpunit, ref: 'Acme\Greeting\Test\Unit\Model\DefaultGreeterTest' }
          - id: ACME-OLD-001
            title: Legacy greeting page
            priority: low
            retired: true

        YAML;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempDirectory::create();
    }

    public function testLoadsAValidCatalog(): void
    {
        $catalog = (new CatalogLoader($this->dir))->load([$this->file('qa/greeting.yml', self::TEAM_CATALOG)]);

        self::assertSame(['ACME-GREET-001', 'ACME-OLD-001'], array_map(static fn($s): string => $s->id, $catalog->scenarios));
        self::assertSame(['ACME-GREET-001'], array_map(static fn($s): string => $s->id, $catalog->active()));
        $greet = $catalog->scenarios[0];
        self::assertSame(['rest: GET /V1/acme/greeting', 'symbol: Acme\Greeting\Api\GreeterInterface::greet'], array_map(static fn($s): string => $s->text(), $greet->selectors));
        self::assertSame([8, 9], array_map(static fn($s): int => $s->line, $greet->selectors));
        self::assertSame(['qa/greeting.yml', 3], [$greet->file, $greet->line]);
        self::assertSame([['outcome' => 'HTTP 200 with greeting text from config', 'source' => ['type' => 'spec', 'ref' => 'SPEC-12']]], $greet->expected);
        self::assertSame([['path' => 'qa/greeting.yml', 'sha256' => hash('sha256', self::TEAM_CATALOG), 'scenarios' => 2]], $catalog->files);
        self::assertSame([], $catalog->warnings);
    }

    public function testTheShippedJsonSchemaAcceptsTheSameCatalog(): void
    {
        SchemaAssert::valid(SchemaAssert::CATALOG, (string) json_encode(Yaml::parse(self::TEAM_CATALOG)));
        // … and rejects what the loader rejects.
        self::assertNotSame([], SchemaAssert::errors(SchemaAssert::CATALOG, (string) json_encode(Yaml::parse(str_replace("        source: { type: spec, ref: \"SPEC-12\" }\n", '', self::TEAM_CATALOG)))));
        self::assertNotSame([], SchemaAssert::errors(SchemaAssert::CATALOG, (string) json_encode(Yaml::parse(str_replace('- rest:', '- Page:', self::TEAM_CATALOG)))));
    }

    public function testEveryErrorIsReportedWithItsFileAndLine(): void
    {
        $first = $this->file('qa/checkout.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: CHECKOUT-001
                title: Place an order as guest
                priority: critical
                entry_points:
                  - rest: "POST /V1/guest-carts/*"
                  - page: "checkout/index/index"
                expected:
                  - outcome: "Order is created"
              - id: CHECKOUT-002
                title: Totals
                priority: urgent
                entry_points:
                  - rest: "GET V1/carts/mine/totals"
                owner: team-checkout
                colour: blue

            YAML);
        $second = $this->file('qa/catalog.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: checkout-001
                title: Duplicate in another file
                priority: low
                entry_points:
                  - cron: catalog_index_refresh

            YAML);

        try {
            (new CatalogLoader($this->dir))->load([$first, $second]);
            self::fail('Expected a CatalogException');
        } catch (CatalogException $e) {
            self::assertSame([
                'qa/catalog.yml:3: checkout-001: duplicate id; already used at qa/checkout.yml:3',
                'qa/checkout.yml:8: CHECKOUT-001: unknown selector "page"; use one of: rest, route, route_group, soap, filament, graphql, livewire, http, layout, command, consumer, job, cron, schedule, cli, entry_point, event, symbol, view, module',
                'qa/checkout.yml:10: CHECKOUT-001: expected[0] "Order is created" has no "source"; an expected outcome needs an approved source {type: jira|spec|confluence|test|qa-lead, ref: …}',
                'qa/checkout.yml:13: CHECKOUT-002: "priority" must be one of critical, high, medium, low',
                'qa/checkout.yml:15: CHECKOUT-002: rest "GET V1/carts/mine/totals" must be "METHOD /path" or "/path", e.g. "GET /V1/carts/mine"',
                'qa/checkout.yml:17: CHECKOUT-002: unknown key "colour"; allowed: id, title, owner, priority, retired, entry_points, steps, expected, tests',
            ], array_map(static fn(CatalogIssue $i): string => (string) $i, $e->issues));
            self::assertSame(2, $e->getCode(), 'exit code 2');
            self::assertStringContainsString('qa/checkout.yml:10:', $e->getMessage());
        }
    }

    public function testFileLevelErrors(): void
    {
        $cases = [
            "scenarios: []\n" => 'qa/x.yml:1: "version: 1" is required (got null)',
            "version: 1\nscenarios: {a: 1}\n" => 'qa/x.yml:2: "scenarios" must be a list',
            "version: 1\nscenarios: [\n" => 'qa/x.yml:',
            "- a\n- b\n" => 'qa/x.yml:1: a catalog must be a map with "version: 1" and "scenarios"',
            "version: 1\nscenarios: []\nteams: []\n" => 'qa/x.yml:3: unknown key "teams"; a catalog has "version" and "scenarios"',
        ];
        foreach ($cases as $yaml => $expected) {
            try {
                (new CatalogLoader($this->dir))->load([$this->file('qa/x.yml', $yaml)]);
                self::fail('Expected a CatalogException for ' . $yaml);
            } catch (CatalogException $e) {
                self::assertStringStartsWith($expected, (string) $e->issues[0], $yaml);
            }
        }
    }

    public function testScenariosWithoutStepsOrExpectedOutcomesAreWarnings(): void
    {
        $catalog = (new CatalogLoader($this->dir))->load([$this->file('qa/x.yml', <<<'YAML'
            version: 1
            scenarios:
              - id: A-1
                title: Something
                priority: medium
                entry_points: [{cron: acme_reports_daily}]

            YAML)]);

        self::assertSame([
            'qa/x.yml:3: A-1: no "expected" outcome with an approved source',
            'qa/x.yml:3: A-1: no "steps"; the checklist will show the title only',
        ], array_map(static fn(CatalogIssue $i): string => (string) $i, $catalog->warnings));
    }

    public function testMissingFileIsAnInputError(): void
    {
        $this->expectExceptionMessage('Scenario catalog not found or not readable: ' . $this->dir . '/nope.yml');
        (new CatalogLoader($this->dir))->load([$this->dir . '/nope.yml']);
    }

    private function file(string $path, string $content): string
    {
        $full = $this->dir . '/' . $path;
        @mkdir(\dirname($full), 0o777, true);
        file_put_contents($full, $content);

        return $full;
    }
}
