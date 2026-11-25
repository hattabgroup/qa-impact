<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Config\ConfigSchema;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class ImpactAnalyzerTest extends TestCase
{
    private const string FRIENDLY_GREETER = AcmeGreetingFixture::FRIENDLY . '/Model/FriendlyGreeter.php';

    public function testDirectIndirectAndAreaSubtlety(): void
    {
        $doc = $this->analyze(AcmeShopFixture::create(), 'v1', 'v2');

        self::assertSame('complete', $doc['status']);
        self::assertSame([
            'ep:consumer:acme.greeting.send' => 3,          // through the generated factory: DefaultGreeterFactory::create()->greet()
            'ep:cron:acme_checkout_reminder' => 4,          // indirect: Acme_Checkout → Acme_Cart → greeter
            'ep:rest:GET:/V1/acme/greeting' => 2,           // direct
            'ep:rest:POST:/V1/acme/cart/items' => 4,        // direct caller in Acme_Cart
            'ep:soap:Acme\Cart\Api\CartItemManagementInterface::add' => 4,
            'ep:soap:Acme\Greeting\Api\GreeterInterface::greet' => 2,
        ], self::entryPointHops($doc), 'the frontend controller is not reached: frontend prefers FriendlyGreeter');

        $greeting = self::entryPoint($doc, 'ep:rest:GET:/V1/acme/greeting');
        self::assertSame('inferred', $greeting['strength']);
        self::assertSame(['head'], $greeting['sides']);
        $steps = $greeting['paths'][0]['steps'];
        self::assertSame(['entry_point', 'di_preference'], array_column($steps, 'kind'));
        self::assertSame([AcmeGreetingFixture::GREETING . '/etc/webapi.xml', 4], [$steps[0]['path'], $steps[0]['line']]);
        self::assertSame([AcmeGreetingFixture::GREETING . '/etc/di.xml', 4, 'webapi_rest'], [$steps[1]['path'], $steps[1]['line'], $steps[1]['area']]);
        self::assertSame('Acme\Greeting\Model\DefaultGreeter::greet()', $steps[1]['to']);

        self::assertSame(['Acme_Cart' => ['reached', 'entry_point'], 'Acme_Checkout' => ['reached', 'entry_point'], 'Acme_Greeting' => ['changed', 'reached', 'entry_point']], self::modules($doc), 'Acme_Reports is absent');
        self::assertContains(['Acme\Cart\Model\Adder::add()', 'dynamic_method_name', '$this->$handler()', AcmeShopFixture::CART . '/Model/Adder.php:17'], self::unresolved($doc));

        $consumer = self::entryPoint($doc, 'ep:consumer:acme.greeting.send')['paths'][0]['steps'];
        self::assertSame('factory create() on property $greeterFactory', $consumer[2]['via']);
        self::assertSame([[
            'member' => 'greet',
            'side' => 'head',
            'traced_methods' => ['Acme\Greeting\Api\GreeterInterface::greet()', 'Acme\Greeting\Model\DefaultGreeter::greet()'],
            'sites' => 1,
            'sample' => [['symbol' => 'Acme\Cart\Model\Notifier::notify()', 'expression' => '$greeter->greet($name)', 'reason' => 'unknown_receiver_type', 'location' => ['rev' => $doc['input']['head']['commit'], 'path' => AcmeShopFixture::CART . '/Model/Notifier.php', 'start_line' => 9, 'end_line' => 9]]],
        ]], $doc['possible_callers'], 'an untyped ->greet() call may be another route: listed, not dropped');
    }

    public function testFrontendOnlyImplementationReachesOnlyTheFrontendController(): void
    {
        $repo = AcmeShopFixture::create();
        $repo->write(self::FRIENDLY_GREETER, str_replace("'Hi '", "'Hey '", $repo->read(self::FRIENDLY_GREETER)));
        $repo->commit('friendly');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        self::assertSame(['ep:http:frontend:acme_cart/index/add' => 4], self::entryPointHops($doc));
        self::assertSame('frontend', self::entryPoint($doc, 'ep:http:frontend:acme_cart/index/add')['paths'][0]['steps'][3]['area']);
    }

    public function testChangeInAnUnrelatedModuleStaysThere(): void
    {
        $repo = AcmeShopFixture::create();
        $report = AcmeShopFixture::REPORTS . '/Model/Report.php';
        $repo->write($report, str_replace("['rows' => 0]", "['rows' => 1]", $repo->read($report)));
        $repo->commit('reports');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        self::assertSame(['ep:cron:acme_reports_daily' => 2], self::entryPointHops($doc));
        self::assertSame(['Acme_Reports'], array_keys(self::modules($doc)));
    }

    public function testCycleTerminates(): void
    {
        $repo = AcmeShopFixture::create();
        $loop = AcmeShopFixture::CART . '/Model/Loop.php';
        $repo->write($loop, str_replace(': 0;', ': -1;', $repo->read($loop)));
        $repo->commit('loop');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        self::assertSame('complete', $doc['status']);
        self::assertSame([], $doc['entry_points']);
        self::assertSame(2, $doc['coverage']['visited_states'], 'ping() and pong(), each once');
    }

    public function testRemovedPreferenceIsTracedInTheBaseSnapshot(): void
    {
        $repo = AcmeShopFixture::create();
        $repo->delete(AcmeGreetingFixture::FRIENDLY . '/etc/frontend/di.xml');
        $repo->commit('drop frontend preference');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        self::assertSame([
            ['added', 'di_preference', 'Acme\Greeting\Api\GreeterInterface', 'Acme\Greeting\Model\DefaultGreeter', ['frontend'], 'head'],
            ['removed', 'di_preference', 'Acme\Greeting\Api\GreeterInterface', 'Acme\GreetingFriendly\Model\FriendlyGreeter', ['frontend'], 'base'],
        ], array_map(static fn(array $c): array => [$c['change'], $c['kind'], $c['source'], $c['target'], $c['areas'], $c['side']], $doc['config_changes']));
        self::assertSame(['ep:http:frontend:acme_cart/index/add' => 4], self::entryPointHops($doc));
        self::assertSame(['base', 'head'], self::entryPoint($doc, 'ep:http:frontend:acme_cart/index/add')['sides']);
        $baseSeed = array_values(array_filter($doc['seeds'], static fn(array $s): bool => 'base' === $s['side']))[0];
        self::assertSame(['configuration', 'di_preference_removed', 'frontend'], [$baseSeed['origin'], $baseSeed['change'], $baseSeed['area']]);
    }

    public function testRemovedMethodIsTracedInTheBaseSnapshot(): void
    {
        $repo = AcmeShopFixture::create();
        $loop = AcmeShopFixture::CART . '/Model/Loop.php';
        $repo->write($loop, (string) preg_replace('/\n    public function pong.*?\n    }\n/s', "\n", $repo->read($loop)));
        $repo->commit('remove pong');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        $seeds = array_map(static fn(array $s): string => $s['change'] . ' ' . $s['symbol'] . ' @' . $s['side'], $doc['seeds']);
        self::assertSame(['removed Acme\Cart\Model\Loop::pong() @base'], $seeds);
        // pong() no longer exists at head: its callers are found in the base snapshot.
        self::assertSame(2, $doc['coverage']['visited_states'], 'pong() and its caller ping() at base');
        self::assertSame(['changed', 'reached'], self::modules($doc)['Acme_Cart']);
    }

    public function testPluginChangeFollowsThePluginAreas(): void
    {
        $repo = AcmeShopFixture::create();
        $plugin = AcmeGreetingFixture::GREETING . '/Plugin/LoggingPlugin.php';
        $repo->write($plugin, str_replace('return $this->log($proceed($name));', 'return $this->log((string) $proceed(trim($name)));', $repo->read($plugin)));
        $repo->commit('plugin');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        // The plugin runs in every area but adminhtml, frontend included.
        self::assertSame([
            'ep:consumer:acme.greeting.send',
            'ep:cron:acme_checkout_reminder',
            'ep:http:frontend:acme_cart/index/add',
            'ep:rest:GET:/V1/acme/greeting',
            'ep:rest:POST:/V1/acme/cart/items',
            'ep:soap:Acme\Cart\Api\CartItemManagementInterface::add',
            'ep:soap:Acme\Greeting\Api\GreeterInterface::greet',
        ], array_keys(self::entryPointHops($doc)));
        $steps = self::entryPoint($doc, 'ep:rest:GET:/V1/acme/greeting')['paths'][0]['steps'];
        self::assertSame(['entry_point', 'plugin'], array_column($steps, 'kind'));
        self::assertSame('Acme\Greeting\Plugin\LoggingPlugin::aroundGreet()', $steps[1]['to']);
    }

    public function testObserverChangeReachesTheDispatchers(): void
    {
        $repo = AcmeShopFixture::create();
        $observer = AcmeGreetingFixture::AUDIT . '/Observer/LogGreeting.php';
        $repo->write($observer, str_replace("    {\n    }\n}", "    {\n        \$observer->getData('name');\n    }\n}", $repo->read($observer)));
        $repo->commit('observer');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        $steps = self::entryPoint($doc, 'ep:rest:GET:/V1/acme/greeting')['paths'][0]['steps'];
        self::assertSame(['entry_point', 'di_preference', 'dispatch', 'observer'], array_column($steps, 'kind'));
        self::assertSame('event:acme_greeting_sent', $steps[2]['to']);
        self::assertArrayHasKey('Acme_Audit', self::modules($doc));
    }

    public function testPartialResults(): void
    {
        $repo = AcmeShopFixture::create();
        $repo->write(AcmeShopFixture::CART . '/Model/Broken.php', "<?php\nclass Broken {\n  public function x( {\n}\n");
        $repo->write('app/code/Acme/Orphan/Model/Thing.php', "<?php\nnamespace Acme\\Orphan\\Model;\nclass Thing {}\n");
        $repo->commit('broken');
        $repo->tag('v3');

        $doc = $this->analyze($repo, 'v2', 'v3');

        self::assertSame('partial', $doc['status']);
        self::assertSame(['parse_error', 'unowned_path'], array_values(array_unique(array_column($doc['partial_reasons'], 'code'))));
        self::assertSame(AcmeShopFixture::CART . '/Model/Broken.php', $doc['partial_reasons'][0]['path']);

        $truncated = $this->analyze(AcmeShopFixture::create(), 'v1', 'v2', 1);
        self::assertSame('partial', $truncated['status']);
        self::assertSame(['truncated'], array_column($truncated['partial_reasons'], 'code'));
        self::assertNotEmpty($truncated['truncated']);
        self::assertSame(['ep:rest:GET:/V1/acme/greeting', 'ep:soap:Acme\Greeting\Api\GreeterInterface::greet'], array_keys(self::entryPointHops($truncated)), 'only what is within reach of max_depth=1');
    }

    public function testDocumentIsDeterministicAndEveryHopHasEvidence(): void
    {
        $repo = AcmeShopFixture::create();
        $first = $this->analysis($repo, 'v1', 'v2');
        $second = $this->analysis($repo, 'v1', 'v2');

        $json = JsonWriter::encode($first);
        self::assertSame($json, JsonWriter::encode($second));
        self::assertStringNotContainsString('observed', $json);
        self::assertStringContainsString('"generated_at": "1970-01-01T00:00:00Z"', $json);

        $doc = json_decode($json, true);
        self::assertSame(AnalysisResult::SCHEMA_VERSION, $doc['schema_version']);

        // Structural check against the draft schema (a full validator comes with the frozen v1 in Stage 7).
        $schema = json_decode((string) file_get_contents(__DIR__ . '/../../../resources/schema/qa-impact-result.v1.json'), true);
        self::assertSame($schema['required'], array_keys($doc), 'top-level keys, in order');
        foreach ($doc['entry_points'] as $ep) {
            self::assertSame($schema['properties']['entry_points']['items']['required'], array_keys($ep));
            foreach ($ep['paths'] as $path) {
                foreach ($path['steps'] as $step) {
                    self::assertSame($schema['$defs']['step']['required'], array_keys($step));
                }
            }
        }
        foreach ($doc['entry_points'] as $ep) {
            foreach ($ep['paths'] as $path) {
                foreach ($path['steps'] as $step) {
                    foreach (['rev', 'path', 'line', 'kind', 'strength'] as $field) {
                        self::assertNotEmpty($step[$field], $ep['id'] . ' ' . $field);
                    }
                    self::assertContains($step['strength'], ['proven', 'inferred']);
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(TempGitRepo $repo, string $base, string $head, int $maxDepth = 8): array
    {
        $doc = json_decode(JsonWriter::encode($this->analysis($repo, $base, $head, $maxDepth)), true);
        \assert(\is_array($doc));

        return $doc;
    }

    private function analysis(TempGitRepo $repo, string $base, string $head, int $maxDepth = 8): AnalysisResult
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));
        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()]));

        return (new ImpactAnalyzer($service, $maxDepth, 200))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return array<string, int> entry point id → hops of its shortest path
     */
    private static function entryPointHops(array $doc): array
    {
        return array_column($doc['entry_points'], 'hops', 'id');
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return array<string, mixed>
     */
    private static function entryPoint(array $doc, string $id): array
    {
        foreach ($doc['entry_points'] as $ep) {
            if ($id === $ep['id']) {
                return $ep;
            }
        }
        self::fail("Entry point {$id} not reported");
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return array<string, list<string>>
     */
    private static function modules(array $doc): array
    {
        return array_column($doc['affected_modules'], 'reasons', 'name');
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<list<string>>
     */
    private static function unresolved(array $doc): array
    {
        return array_values(array_map(static fn(array $n): array => [(string) $n['symbol'], (string) $n['reason'], (string) $n['detail'], $n['location']['path'] . ':' . $n['location']['start_line']], $doc['unresolved']));
    }
}
