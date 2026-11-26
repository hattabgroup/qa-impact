<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Scenario;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Config\ConfigSchema;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Scenario\Catalog;
use QaImpact\Scenario\CatalogLoader;
use QaImpact\Scenario\QuestionBuilder;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use QaImpact\Tests\Unit\Scenario\CatalogLoaderTest;

/**
 * Same analyzer, two catalogs (Stage 7): the change to DefaultGreeter::greet() reaches six entry
 * points. Without a catalog all six are uncovered, each with a question; the team catalog covers
 * REST GET /V1/acme/greeting and adds linked tests.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ScenarioMappingTest extends TestCase
{
    private const array REACHED = [
        'ep:consumer:acme.greeting.send',
        'ep:cron:acme_checkout_reminder',
        'ep:rest:GET:/V1/acme/greeting',
        'ep:rest:POST:/V1/acme/cart/items',
        'ep:soap:Acme\Cart\Api\CartItemManagementInterface::add',
        'ep:soap:Acme\Greeting\Api\GreeterInterface::greet',
    ];

    private const string MORE_SCENARIOS = <<<'YAML'
        version: 1
        scenarios:
          - id: CART-ADD-001
            title: Add an item to the cart over REST
            priority: critical
            entry_points:
              - rest: "POST /V1/acme/cart/*"
            steps: ["POST /V1/acme/cart/items with a valid SKU"]
            expected:
              - outcome: "The item is in the cart"
                source: { type: jira, ref: "QA-1" }
          - id: CART-MODULE-001
            title: Cart smoke test
            priority: medium
            entry_points:
              - module: Acme_Cart
          - id: GREET-SYMBOL-001
            title: Anything that greets
            priority: low
            entry_points:
              - symbol: 'Acme\Cart\Model\Adder'
          - id: REPORTS-001
            title: Daily report
            priority: high
            entry_points:
              - cron: acme_reports_daily
          - id: GREET-OLD-001
            title: Retired greeting check
            priority: critical
            retired: true
            entry_points:
              - rest: "GET /V1/acme/greeting"

        YAML;

    private static TempGitRepo $repo;

    public static function setUpBeforeClass(): void
    {
        // The shop fixture plus a unit test that references DefaultGreeter, and one that does not.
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
                    $greeter = new DefaultGreeter($this->eventManager());
                    $greeter->greet('QA');
                }
            }

            PHP)
            ->write(AcmeShopFixture::REPORTS . '/Test/Unit/Model/ReportTest.php', <<<'PHP'
                <?php

                namespace Acme\Reports\Test\Unit\Model;

                class ReportTest
                {
                    public function testBuild(): void
                    {
                        (new \Acme\Reports\Model\Report())->build();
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

    public function testWithoutACatalogEveryEntryPointGetsAQuestion(): void
    {
        $doc = self::analyze(Catalog::empty());

        self::assertSame('complete', $doc['status']);
        self::assertSame([], $doc['scenarios']);
        self::assertSame([], $doc['input']['catalogs']);
        self::assertEqualsCanonicalizing(self::REACHED, $doc['uncovered_entry_points']);
        self::assertSame(array_map(static fn(string $id): string => 'q:' . $id, $doc['uncovered_entry_points']), array_column($doc['questions'], 'id'));

        $questions = array_column($doc['questions'], 'text', 'entry_point');
        self::assertSame(
            '`DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and cron `acme_checkout_reminder` reaches it in 4 hop(s), inferred evidence, through its handler `Reminder::execute()`. No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?',
            $questions['ep:cron:acme_checkout_reminder'],
        );
        // Strongest evidence first, then by id.
        $strength = array_column($doc['entry_points'], 'strength', 'id');
        $ranks = array_map(static fn(string $id): int => 'proven' === $strength[$id] ? 0 : 1, $doc['uncovered_entry_points']);
        self::assertSame($ranks, array_values(array_merge(array_filter($ranks, static fn(int $r): bool => 0 === $r), array_filter($ranks, static fn(int $r): bool => 1 === $r))));

        // Tests are linked without a catalog too: only the one that references the changed class.
        self::assertSame(['test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest'], array_column($doc['tests'], 'id'));
        $test = $doc['tests'][0];
        self::assertSame(['references_change', 'proven', 'app/code/Acme/Greeting/Test/Unit/Model/DefaultGreeterTest.php'], [$test['link'], $test['strength'], $test['path']]);
        self::assertSame(['Acme\Greeting\Model\DefaultGreeter::__construct()', 'Acme\Greeting\Model\DefaultGreeter::greet()'], array_column($test['references'], 'symbol'));
    }

    public function testTheTeamCatalogCoversTheGreetingApi(): void
    {
        $doc = self::analyze(self::catalog(['qa/greeting.yml' => CatalogLoaderTest::TEAM_CATALOG]));

        self::assertSame('complete', $doc['status']);
        self::assertSame(['scn:ACME-GREET-001'], array_column($doc['scenarios'], 'id'));
        $scenario = $doc['scenarios'][0];
        // The REST path passes the di.xml preference (inferred); the entry point comes before the symbol.
        self::assertSame(['high', 'inferred'], [$scenario['priority'], $scenario['strength']]);
        self::assertSame([
            ['rest: GET /V1/acme/greeting', 'ep:rest:GET:/V1/acme/greeting', 'inferred', 2],
            ['symbol: Acme\Greeting\Api\GreeterInterface::greet', 'sym:Acme\Greeting\Api\GreeterInterface::greet()', 'inferred', 1],
        ], array_map(static fn(array $m): array => [$m['selector'], $m['finding'], $m['strength'], $m['hops']], $scenario['matched_by']));
        // The declared test also references the change: one linked test, both ways.
        self::assertSame(['test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest'], $scenario['tests']);
        self::assertSame(['scn:ACME-GREET-001'], $doc['tests'][0]['declared_by']);
        self::assertSame('references_change', $doc['tests'][0]['link']);

        // Only an entry point selector covers an entry point: the symbol selector does not cover REST POST.
        self::assertCount(5, $doc['uncovered_entry_points']);
        self::assertNotContains('ep:rest:GET:/V1/acme/greeting', $doc['uncovered_entry_points']);
        self::assertSame([['path' => 'qa/greeting.yml', 'sha256' => hash('sha256', CatalogLoaderTest::TEAM_CATALOG), 'scenarios' => 2]], $doc['input']['catalogs']);
        self::assertSame([2 - 1, 1, 5, 1], [$doc['coverage']['catalog_scenarios'], $doc['coverage']['scenarios_matched'], $doc['coverage']['uncovered_entry_points'], $doc['coverage']['linked_tests']]);
    }

    public function testSelectorKindsPriorityOrderAndRetiredScenarios(): void
    {
        $doc = self::analyze(self::catalog(['qa/greeting.yml' => CatalogLoaderTest::TEAM_CATALOG, 'qa/cart.yml' => self::MORE_SCENARIOS]));

        self::assertSame([
            ['scn:CART-ADD-001', 'critical', 'inferred'],
            ['scn:ACME-GREET-001', 'high', 'inferred'],
            ['scn:CART-MODULE-001', 'medium', 'module'],
            ['scn:GREET-SYMBOL-001', 'low', 'inferred'],
        ], array_map(static fn(array $s): array => [$s['id'], $s['priority'], $s['strength']], $doc['scenarios']));
        // Not matched: REPORTS-001 (an unrelated cron job), GREET-OLD-001 (retired).

        $byId = array_column($doc['scenarios'], null, 'id');
        self::assertSame('ep:rest:POST:/V1/acme/cart/items', $byId['scn:CART-ADD-001']['matched_by'][0]['finding']);
        self::assertSame('module:Acme_Cart', $byId['scn:CART-MODULE-001']['matched_by'][0]['finding']);
        self::assertSame('sym:Acme\Cart\Model\Adder::add()', $byId['scn:GREET-SYMBOL-001']['matched_by'][0]['finding']);
        self::assertSame([], $byId['scn:CART-MODULE-001']['tests']);
        self::assertEqualsCanonicalizing(array_values(array_diff(self::REACHED, ['ep:rest:GET:/V1/acme/greeting', 'ep:rest:POST:/V1/acme/cart/items'])), $doc['uncovered_entry_points']);
    }

    public function testMarkdownAnchorsEqualTheJsonFindingIdsAndJsonFollowsTheSchema(): void
    {
        $result = self::analysis(self::catalog(['qa/greeting.yml' => CatalogLoaderTest::TEAM_CATALOG, 'qa/cart.yml' => self::MORE_SCENARIOS]));
        $json = JsonWriter::encode($result);
        SchemaAssert::valid(SchemaAssert::RESULT, $json);
        $doc = json_decode($json, true);
        \assert(\is_array($doc));
        $markdown = (new MarkdownRenderer())->render($doc);

        $ids = [];
        foreach (['changed_symbols', 'config_changes', 'entry_points', 'scenarios', 'questions', 'tests', 'unresolved'] as $section) {
            $ids = [...$ids, ...array_column($doc[$section], 'id')];
        }
        preg_match_all('/<a id="([^"]+)"><\/a>/', $markdown, $anchors);
        $anchors = array_map(static fn(string $a): string => htmlspecialchars_decode($a, \ENT_QUOTES), $anchors[1]);
        sort($ids);
        sort($anchors);
        self::assertSame($ids, $anchors, 'every finding id is anchored exactly once');
        self::assertNotEmpty($doc['unresolved'], 'the fixture has an unresolved call on a traced path');

        // The QA checklist reads top-down: scenarios to run, then the gaps with their questions.
        self::assertStringContainsString("## Scenarios to run (4)\n", $markdown);
        self::assertStringContainsString('| <a id="scn:ACME-GREET-001"></a>ACME-GREET-001 Greeting API returns the configured greeting | high | inferred | REST `GET /V1/acme/greeting` (2 hop(s)) |', $markdown);
        self::assertStringContainsString('**Why:** `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) ← `GreeterInterface::greet()` (di preference webapi_rest, `app/code/Acme/Greeting/etc/di.xml:4`) ← REST `GET /V1/acme/greeting` (entry point webapi_rest, `app/code/Acme/Greeting/etc/webapi.xml:4`) · [evidence](#ep:rest:GET:/V1/acme/greeting)', $markdown);
        self::assertStringContainsString('**Linked tests:** [`Acme\Greeting\Test\Unit\Model\DefaultGreeterTest`](#test:phpunit:Acme\Greeting\Test\Unit\Model\DefaultGreeterTest) (references the changed code, proven)', $markdown);
        self::assertStringContainsString("## Entry points without a scenario (4)\n", $markdown);
        self::assertStringContainsString("\n  `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and cron `acme_checkout_reminder` reaches it in 4 hop(s), inferred evidence, through its handler `Reminder::execute()`.\n", $markdown);
        self::assertSame(1, substr_count($markdown, QuestionBuilder::ASK), 'the common question is asked once');
        self::assertStringContainsString("<details><summary><a id=\"ep:cron:acme_checkout_reminder\"></a>cron <code>acme_checkout_reminder</code> · inferred · 4 hop(s) · Acme_Checkout</summary>\n\n1. cron → `Reminder::execute()` — declared [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`\n2. `Reminder::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Checkout/Cron/Reminder.php:15` (property \$adder)\n", $markdown);
        self::assertLessThan(strpos($markdown, '## Entry points without a scenario'), strpos($markdown, '## Scenarios to run'));
        self::assertLessThan(strpos($markdown, '## Evidence: entry points reached'), strpos($markdown, '## Entry points without a scenario'));

        // report:render input is the JSON only: rendering the decoded document again is identical.
        self::assertSame($markdown, (new MarkdownRenderer())->render(json_decode($json, true)));
    }

    public function testTwoRunsAreByteIdentical(): void
    {
        $catalog = self::catalog(['qa/greeting.yml' => CatalogLoaderTest::TEAM_CATALOG, 'qa/cart.yml' => self::MORE_SCENARIOS]);

        self::assertSame(JsonWriter::encode(self::analysis($catalog)), JsonWriter::encode(self::analysis($catalog)));
    }

    /**
     * @param array<string, string> $files
     */
    private static function catalog(array $files): Catalog
    {
        $dir = TempDirectory::create();
        $paths = [];
        foreach ($files as $path => $content) {
            @mkdir(\dirname($dir . '/' . $path), 0o777, true);
            file_put_contents($dir . '/' . $path, $content);
            $paths[] = $dir . '/' . $path;
        }

        return (new CatalogLoader($dir))->load($paths);
    }

    /**
     * @return array<string, mixed>
     */
    private static function analyze(Catalog $catalog): array
    {
        $doc = json_decode(JsonWriter::encode(self::analysis($catalog)), true);
        \assert(\is_array($doc));

        return $doc;
    }

    private static function analysis(Catalog $catalog): \QaImpact\Result\AnalysisResult
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));
        $service = new IndexService(self::$repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()]));

        return (new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository(self::$repo->path)->explicit('v1', 'v2'), generatedAt: 0, catalog: $catalog);
    }
}
