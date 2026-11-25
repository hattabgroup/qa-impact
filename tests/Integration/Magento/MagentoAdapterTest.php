<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Magento;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\Area;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Config\ConfigSchema;
use QaImpact\Index\CanonicalDump;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\Snapshot;
use QaImpact\Php\SymbolId;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class MagentoAdapterTest extends TestCase
{
    private const string GREETER = 'Acme\Greeting\Api\GreeterInterface';
    private const string DEFAULT = 'Acme\Greeting\Model\DefaultGreeter';
    private const string FRIENDLY = 'Acme\GreetingFriendly\Model\FriendlyGreeter';
    private const string PLUGIN = 'Acme\Greeting\Plugin\LoggingPlugin';

    public function testPreferenceIsResolvedPerArea(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');

        $perArea = $this->preferences($service, $snapshot, self::GREETER);

        // The frontend-only preference wins in frontend and nowhere else; other areas inherit global.
        self::assertSame([
            'global' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', null],
            'frontend' => [self::FRIENDLY, AcmeGreetingFixture::FRIENDLY . '/etc/frontend/di.xml:4', null],
            'adminhtml' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', 'inherited from global configuration'],
            'webapi_rest' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', 'inherited from global configuration'],
            'webapi_soap' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', 'inherited from global configuration'],
            'graphql' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', 'inherited from global configuration'],
            'crontab' => [self::DEFAULT, AcmeGreetingFixture::GREETING . '/etc/di.xml:4', 'inherited from global configuration'],
        ], $perArea);
    }

    public function testPluginDisabledInAdminhtmlAppliesEverywhereElse(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');
        $aroundGreet = SymbolId::method(self::PLUGIN, 'aroundGreet')->key;

        $byInterceptedMethod = [];
        foreach ($service->reader()->callersOf($snapshot, $aroundGreet, ['plugin']) as $edge) {
            $byInterceptedMethod[$edge->source->display][$edge->strength->value][] = $edge->area;
        }
        $expected = ['global', 'frontend', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'];

        self::assertSame([
            // declared on the interface: proven
            self::GREETER . '::greet()' => ['proven' => $expected],
            // Magento applies a type's plugins to its subtypes: inferred edges from each implementation
            self::DEFAULT . '::greet()' => ['inferred' => $expected],
            self::FRIENDLY . '::greet()' => ['inferred' => $expected],
        ], array_map(static fn(array $s): array => array_map(static fn(array $areas): array => array_values(array_intersect(Area::AREAS, $areas)), $s), $byInterceptedMethod));

        $classLevel = $service->reader()->derivedEdges($snapshot, ['plugin'], SymbolId::classLike(self::GREETER)->key);
        self::assertNotContains('adminhtml', array_map(static fn(IndexedEdge $e): string => $e->area, $classLevel));
        $global = array_values(array_filter($classLevel, static fn(IndexedEdge $e): bool => 'global' === $e->area))[0];
        self::assertSame(self::PLUGIN, $global->target->display);
        self::assertSame('plugin acme_logging, sortOrder 10', $global->via);
        self::assertSame(AcmeGreetingFixture::GREETING . '/etc/di.xml:6', $global->location->path . ':' . $global->location->startLine);
    }

    public function testDisabledModuleContributesNothingUntilEnabled(): void
    {
        $repo = AcmeGreetingFixture::create();
        [$service, $snapshot] = $this->build($repo, 'v1');
        $legacy = SymbolId::classLike('Acme\Legacy\Model\LegacyGreeter')->key;

        self::assertSame([], $service->reader()->callersOf($snapshot, $legacy), 'no preference from a disabled module');
        self::assertNotContains('ep:rest:GET:/V1/acme/legacy', $this->entryPointIds($service, $snapshot));
        self::assertSame(Component::DISABLED, $this->component($service, $snapshot, 'Acme_Legacy')->status);

        // Enabling it: Acme_Legacy loads after Acme_Greeting, so its global preference wins (module order).
        $repo->write('app/etc/config.php', str_replace("'Acme_Legacy' => 0", "'Acme_Legacy' => 1", AcmeGreetingFixture::CONFIG_PHP));
        $repo->commit('enable legacy');
        $repo->tag('v2');
        [$service, $v2] = $this->build($repo, 'v2', $service);

        $preferences = $this->preferences($service, $v2, self::GREETER);
        self::assertSame('Acme\Legacy\Model\LegacyGreeter', ($preferences['global'][0] ?? null));
        self::assertSame('Acme\Legacy\Model\LegacyGreeter', ($preferences['adminhtml'][0] ?? null));
        self::assertSame(self::FRIENDLY, ($preferences['frontend'][0] ?? null), 'area configuration still overrides global');
        self::assertContains('ep:rest:GET:/V1/acme/legacy', $this->entryPointIds($service, $v2));
    }

    public function testModulesThemesAndOwnership(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');

        $components = array_map(static fn(Component $c): string => \sprintf('%s %s %s %d %s', $c->type, $c->name, $c->status, $c->sequence, $c->root), $service->reader()->components($snapshot));

        self::assertSame([
            'module Acme_Greeting enabled 0 app/code/Acme/Greeting',
            'module Acme_GreetingFriendly enabled 1 app/code/Acme/GreetingFriendly',
            'module Acme_Legacy disabled 2 app/code/Acme/Legacy',
            'module Acme_Audit enabled 3 vendor/acme/module-audit',
            'theme frontend/Acme/default registered -1 app/design/frontend/Acme/default',
        ], $components);
        self::assertSame([], $service->reader()->issues($snapshot));
    }

    public function testEntryPoints(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');

        $entryPoints = array_map(
            static fn(EntryPoint $ep): string => \sprintf('%s → %s [%s, %s, %s] %s:%d', $ep->id, $ep->target->display, $ep->area, $ep->strength->value, $ep->module, $ep->location->path, $ep->location->startLine),
            $service->reader()->entryPoints($snapshot),
        );
        $g = AcmeGreetingFixture::GREETING;

        self::assertSame([
            "ep:consumer:acme.greeting.send → Acme\\Greeting\\Model\\SendConsumer::process() [global, proven, Acme_Greeting] {$g}/etc/queue_consumer.xml:4",
            "ep:cron:acme_greeting_cleanup → Acme\\Greeting\\Cron\\Cleanup::execute() [crontab, proven, Acme_Greeting] {$g}/etc/crontab.xml:5",
            "ep:graphql:Query.acmeGreeting → Acme\\Greeting\\Model\\Resolver\\Greeting::resolve() [graphql, inferred, Acme_Greeting] {$g}/etc/schema.graphqls:5",
            "ep:http:adminhtml:acme_greeting/message/index → Acme\\Greeting\\Controller\\Adminhtml\\Message\\Index::execute() [adminhtml, inferred, Acme_Greeting] {$g}/Controller/Adminhtml/Message/Index.php:5",
            "ep:http:frontend:greeting/index/index → Acme\\Greeting\\Controller\\Index\\Index::execute() [frontend, inferred, Acme_Greeting] {$g}/Controller/Index/Index.php:5",
            "ep:http:frontend:greeting/message_bulk/send → Acme\\Greeting\\Controller\\Message\\Bulk\\Send::execute() [frontend, inferred, Acme_Greeting] {$g}/Controller/Message/Bulk/Send.php:5",
            "ep:rest:GET:/V1/acme/greeting → Acme\\Greeting\\Api\\GreeterInterface::greet() [webapi_rest, proven, Acme_Greeting] {$g}/etc/webapi.xml:4",
            "ep:soap:Acme\\Greeting\\Api\\GreeterInterface::greet → Acme\\Greeting\\Api\\GreeterInterface::greet() [webapi_soap, inferred, Acme_Greeting] {$g}/etc/webapi.xml:4",
        ], $entryPoints, 'the abstract controller is not an entry point; the frontend route does not expose Adminhtml controllers');
    }

    public function testEventsLinkDispatchSitesToObservers(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');
        $reader = $service->reader();
        $event = SymbolId::event('acme_greeting_sent');

        $observers = $reader->edgesFrom($snapshot, $event->key, ['observer']);
        self::assertCount(1, $observers);
        self::assertSame('Acme\Audit\Observer\LogGreeting::execute()', $observers[0]->target->display);
        self::assertSame(Area::ALL, $observers[0]->area);
        self::assertSame(AcmeGreetingFixture::AUDIT . '/etc/events.xml:5', $observers[0]->location->path . ':' . $observers[0]->location->startLine);

        $dispatchers = $reader->callersOf($snapshot, $event->key, ['dispatch']);
        self::assertSame([self::DEFAULT . '::greet()'], array_map(static fn(IndexedEdge $e): string => $e->source->display, $dispatchers));

        $dynamic = $reader->unresolvedIn($snapshot, SymbolId::method(self::DEFAULT, 'greet')->key);
        self::assertSame(['dynamic_event_name'], array_map(static fn($u): string => $u->reason->value, $dynamic));
        self::assertStringContainsString("dispatch(\$this->eventPrefix . '_after'", $dynamic[0]->expression);
    }

    public function testPluginMethodsInheritedFromAParentPluginClass(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');

        $edges = $service->reader()->edgesFrom($snapshot, SymbolId::method('Acme\Greeting\Model\Sender', 'send')->key, ['plugin']);

        self::assertCount(1, $edges);
        // The edge points at the code that runs: the parent class's method.
        self::assertSame('Acme\Greeting\Plugin\AbstractAuditPlugin::afterSend()', $edges[0]->target->display);
        self::assertSame('after plugin acme_sender_audit, method inherited by Acme\Greeting\Plugin\SenderAuditPlugin', $edges[0]->via);
        self::assertSame(Area::ALL, $edges[0]->area);
        self::assertSame([], $service->reader()->issues($snapshot, 'plugin_methods_unknown'));
    }

    public function testGeneratedFactoryIsMappedByConvention(): void
    {
        [$service, $snapshot] = $this->build(AcmeGreetingFixture::create(), 'v1');

        $edges = $service->reader()->callersOf($snapshot, SymbolId::method(self::DEFAULT, '__construct')->key, ['generated']);

        self::assertCount(1, $edges);
        self::assertSame(self::DEFAULT . 'Factory::create()', $edges[0]->source->display);
        self::assertSame('inferred', $edges[0]->strength->value);
        self::assertSame(AcmeGreetingFixture::GREETING . '/Model/Sender.php', $edges[0]->location->path);
    }

    public function testUnlistedModuleAndMissingConfigPhp(): void
    {
        $repo = AcmeGreetingFixture::create();
        $repo->write('app/etc/config.php', str_replace("        'Acme_Audit' => 1,\n", '', AcmeGreetingFixture::CONFIG_PHP));
        $repo->commit('unlist audit');
        $repo->tag('v2');
        $repo->delete('app/etc/config.php');
        $repo->commit('drop config.php');
        $repo->tag('v3');

        [$service, $v2] = $this->build($repo, 'v2');
        self::assertSame(Component::UNLISTED, $this->component($service, $v2, 'Acme_Audit')->status);
        self::assertSame(['module_unlisted'], array_map(static fn(Issue $i): string => $i->code, $service->reader()->issues($v2)));
        self::assertCount(1, $service->reader()->edgesFrom($v2, SymbolId::event('acme_greeting_sent')->key, ['observer']), 'unlisted modules are treated as enabled');

        [$service, $v3] = $this->build($repo, 'v3', $service);
        self::assertSame(['module_config_missing'], array_map(static fn(Issue $i): string => $i->code, $service->reader()->issues($v3)));
        self::assertSame(Component::ENABLED, $this->component($service, $v3, 'Acme_Legacy')->status, 'without config.php every module is enabled');
        // Ordered by module.xml sequence, then by name: GreetingFriendly loads after Greeting.
        $order = array_map(static fn(Component $c): string => $c->name, array_values(array_filter($service->reader()->components($v3), static fn(Component $c): bool => 'module' === $c->type)));
        self::assertSame(['Acme_Audit', 'Acme_Greeting', 'Acme_GreetingFriendly', 'Acme_Legacy'], $order);
    }

    public function testGitIgnoredConfigPhpIsReadFromDisk(): void
    {
        $repo = TempGitRepo::create();
        AcmeGreetingFixture::writeTo($repo);
        $repo->write('.gitignore', "/app/etc/config.php\n");
        $repo->commit('v1');
        self::assertSame('', $repo->git('ls-files', 'app/etc/config.php'), 'config.php is git-ignored');
        $repo->tag('v1');
        self::assertFileExists($repo->path . '/app/etc/config.php');

        [$service, $snapshot] = $this->build($repo, 'v1');
        self::assertSame(Component::DISABLED, $this->component($service, $snapshot, 'Acme_Legacy')->status);
        self::assertSame('disk', $service->database()->scalar("SELECT source FROM snapshot_file WHERE snapshot_id = ? AND path = 'app/etc/config.php'", [$snapshot->id]));

        // A different config.php on disk describes a different environment: a new snapshot.
        $repo->write('app/etc/config.php', str_replace("'Acme_Legacy' => 0", "'Acme_Legacy' => 1", AcmeGreetingFixture::CONFIG_PHP));
        [$service, $enabled] = $this->build($repo, 'v1', $service);
        self::assertNotSame($snapshot->id, $enabled->id);
        self::assertSame(Component::ENABLED, $this->component($service, $enabled, 'Acme_Legacy')->status);
    }

    public function testIncrementalBuildEqualsCleanRebuildForConfigurationChanges(): void
    {
        $repo = AcmeGreetingFixture::create();
        // v2: the frontend preference moves to Acme_Greeting, the plugin is re-enabled in adminhtml
        // with another sort order, and a cron job is added.
        $repo->delete(AcmeGreetingFixture::FRIENDLY . '/etc/frontend/di.xml');
        $repo->write(AcmeGreetingFixture::GREETING . '/etc/adminhtml/di.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <type name="Acme\Greeting\Api\GreeterInterface">
                    <plugin name="acme_logging" sortOrder="5"/>
                </type>
                <preference for="Acme\Greeting\Api\GreeterInterface" type="Acme\GreetingFriendly\Model\FriendlyGreeter"/>
            </config>

            XML);
        $repo->commit('v2');
        $repo->tag('v2');

        [$incremental, $v1] = $this->build($repo, 'v1');
        [$incremental, $v2] = $this->build($repo, 'v2', $incremental);
        [$clean, $fresh] = $this->build($repo, 'v2');

        self::assertSame(
            (new CanonicalDump($clean->database()))->lines($fresh),
            (new CanonicalDump($incremental->database()))->lines($v2),
        );
        self::assertNotSame((new CanonicalDump($incremental->database()))->hash($v1), (new CanonicalDump($incremental->database()))->hash($v2));

        $preferences = $this->preferences($incremental, $v2, self::GREETER);
        self::assertSame(self::DEFAULT, ($preferences['frontend'][0] ?? null));
        self::assertSame(self::FRIENDLY, ($preferences['adminhtml'][0] ?? null));
        $adminhtmlPlugin = array_filter($incremental->reader()->derivedEdges($v2, ['plugin'], SymbolId::classLike(self::GREETER)->key), static fn(IndexedEdge $e): bool => 'adminhtml' === $e->area || Area::ALL === $e->area);
        self::assertSame(['plugin acme_logging, sortOrder 5'], array_values(array_unique(array_map(static fn(IndexedEdge $e): ?string => $e->via, array_filter($adminhtmlPlugin, static fn(IndexedEdge $e): bool => 'adminhtml' === $e->area)))));
    }

    public function testMalformedXmlIsAParseErrorAndTheRestStillIndexes(): void
    {
        $repo = AcmeGreetingFixture::create();
        $repo->write(AcmeGreetingFixture::FRIENDLY . '/etc/frontend/di.xml', "<?xml version=\"1.0\"?>\n<config>\n    <preference for=\"X\" type=\"Y\">\n</config>\n");
        $repo->commit('broken');
        $repo->tag('v2');

        [$service, $snapshot] = $this->build($repo, 'v2');
        $errors = $service->reader()->parseErrors($snapshot);

        self::assertNotEmpty($errors);
        self::assertSame([AcmeGreetingFixture::FRIENDLY . '/etc/frontend/di.xml'], array_values(array_unique(array_column($errors, 'path'))));
        self::assertSame(self::DEFAULT, ($this->preferences($service, $snapshot, self::GREETER)['frontend'][0] ?? null), 'the broken file contributes nothing');
        self::assertContains('ep:rest:GET:/V1/acme/greeting', $this->entryPointIds($service, $snapshot));
    }

    public function testPluginOnVirtualTypeIsReportedNotApplied(): void
    {
        $repo = AcmeGreetingFixture::create();
        $repo->write(AcmeGreetingFixture::GREETING . '/etc/frontend/di.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <type name="Acme\Greeting\Model\FormalGreeter">
                    <plugin name="acme_formal" type="Acme\Greeting\Plugin\LoggingPlugin"/>
                </type>
                <type name="Acme\Greeting\Model\Sender">
                    <plugin name="acme_nameless" sortOrder="1"/>
                </type>
            </config>

            XML);
        $repo->commit('virtual type plugin');
        $repo->tag('v2');

        [$service, $snapshot] = $this->build($repo, 'v2');
        $issues = array_map(static fn(Issue $i): string => $i->code . ' ' . $i->subject . ' ' . $i->path . ':' . $i->line, $service->reader()->issues($snapshot));

        self::assertSame([
            'plugin_on_virtual_type Acme\Greeting\Model\FormalGreeter ' . AcmeGreetingFixture::GREETING . '/etc/frontend/di.xml:4',
            'plugin_without_type Acme\Greeting\Model\Sender ' . AcmeGreetingFixture::GREETING . '/etc/frontend/di.xml:7',
        ], $issues);
        self::assertSame([], $service->reader()->derivedEdges($snapshot, ['plugin'], SymbolId::classLike('Acme\Greeting\Model\FormalGreeter')->key));
    }

    public function testWarmRebuildReusesDerivedFacts(): void
    {
        $repo = AcmeGreetingFixture::create();
        [$service] = $this->build($repo, 'v1');
        $derivedSets = (int) $service->database()->scalar("SELECT count(*) FROM fact_set WHERE extractor = 'magento-derived@1'");

        // Same tree, another commit: the snapshot content is identical, so the derived set is shared.
        $repo->commit('empty');
        $repo->tag('v1b');
        [$service, $v1b] = $this->build($repo, 'v1b', $service);

        self::assertSame($derivedSets, (int) $service->database()->scalar("SELECT count(*) FROM fact_set WHERE extractor = 'magento-derived@1'"));
        self::assertNotEmpty($service->reader()->entryPoints($v1b));
    }

    /**
     * @return array{IndexService, Snapshot}
     */
    private function build(TempGitRepo $repo, string $ref, ?IndexService $service = null): array
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));
        $service ??= new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()]));
        $result = $service->build($service->resolve($ref));

        return [$service, $result->snapshot];
    }

    /**
     * @return array<string, array{string, string, ?string}|null> area → [preferred type, declaration, via], null when none
     */
    private function preferences(IndexService $service, Snapshot $snapshot, string $type): array
    {
        $key = SymbolId::classLike($type)->key;
        $result = [];
        foreach ($service->reader()->derivedEdges($snapshot, ['di_preference'], $key) as $edge) {
            if ($edge->source->key !== $key) {
                continue;
            }
            foreach (Area::ALL === $edge->area ? Area::AREAS : [$edge->area] as $area) {
                $result[$area] = [$edge->target->display, $edge->location->path . ':' . $edge->location->startLine, $edge->via];
            }
        }

        return array_merge(array_fill_keys(Area::AREAS, null), $result);
    }

    /**
     * @return list<string>
     */
    private function entryPointIds(IndexService $service, Snapshot $snapshot): array
    {
        return array_map(static fn(EntryPoint $ep): string => $ep->id, $service->reader()->entryPoints($snapshot));
    }

    private function component(IndexService $service, Snapshot $snapshot, string $name): Component
    {
        foreach ($service->reader()->components($snapshot) as $component) {
            if ($name === $component->name) {
                return $component;
            }
        }
        self::fail("Component {$name} not found");
    }
}
