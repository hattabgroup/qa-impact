<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Magento;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\Area;
use QaImpact\Adapter\Magento\Extractor\CrontabXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\DiXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\EventsXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\QueueConsumerXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\RoutesXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\WebapiXmlExtractor;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;

#[RequiresPhpExtension('dom')]
final class XmlConfigExtractorsTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testAreaComesFromTheFileLocation(): void
    {
        self::assertSame('global', Area::ofConfigFile('app/code/A/B/etc/di.xml', 'di.xml'));
        self::assertSame('frontend', Area::ofConfigFile('app/code/A/B/etc/frontend/di.xml', 'di.xml'));
        self::assertSame('webapi_rest', Area::ofConfigFile('vendor/a/b/etc/webapi_rest/di.xml', 'di.xml'));
        self::assertNull(Area::ofConfigFile('app/code/A/B/etc/unknown/di.xml', 'di.xml'));
        self::assertNull(Area::ofConfigFile('app/code/A/B/etc/frontend/webapi.xml', 'webapi.xml', false));
        self::assertNull(Area::ofConfigFile('app/code/A/B/di.xml', 'di.xml'));

        $di = new DiXmlExtractor();
        self::assertSame('magento-di@1', $di->id());
        self::assertTrue($di->supports('app/etc/di.xml'));
        self::assertFalse($di->supports('app/code/A/B/etc/events.xml'));
    }

    public function testDiXml(): void
    {
        $facts = $this->extract(new DiXmlExtractor(), 'app/code/A/B/etc/adminhtml/di.xml', <<<'XML'
            <?xml version="1.0"?>
            <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <preference for="\A\Api\FooInterface" type="A\Model\Foo"/>
                <type name="A\Model\Foo">
                    <plugin name="p1" type="A\Plugin\One" sortOrder="20"/>
                    <plugin name="p2" disabled="true"/>
                    <arguments>
                        <argument name="logger" xsi:type="object">A\Logger</argument>
                        <argument name="pool" xsi:type="array">
                            <item name="first" xsi:type="object">A\First</item>
                            <item name="label" xsi:type="string">ignored</item>
                        </argument>
                    </arguments>
                </type>
                <virtualType name="A\Model\VirtualFoo" type="A\Model\Foo">
                    <plugin name="p3" type="A\Plugin\Three"/>
                </virtualType>
            </config>
            XML);

        self::assertSame([
            ['preference', 'adminhtml', 'A\Api\FooInterface', '', 'A\Model\Foo', [], 3],
            ['plugin', 'adminhtml', 'A\Model\Foo', 'p1', 'A\Plugin\One', ['sortOrder' => 20], 5],
            ['plugin', 'adminhtml', 'A\Model\Foo', 'p2', '', ['disabled' => true], 6],
            ['argument', 'adminhtml', 'A\Model\Foo', 'logger', 'A\Logger', [], 8],
            ['argument', 'adminhtml', 'A\Model\Foo', 'pool/first', 'A\First', [], 10],
            ['virtual_type', 'adminhtml', 'A\Model\VirtualFoo', '', 'A\Model\Foo', [], 15],
            ['plugin', 'adminhtml', 'A\Model\VirtualFoo', 'p3', 'A\Plugin\Three', ['declared_in_virtual_type' => true], 16],
        ], $facts);
    }

    public function testWebapiEventsCrontabRoutesConsumersModule(): void
    {
        self::assertSame([['webapi_route', 'global', 'POST /V1/carts/mine/items', '', 'A\Api\CartItemRepositoryInterface::save', ['resources' => ['self']], 3]], $this->extract(new WebapiXmlExtractor(), 'm/etc/webapi.xml', <<<'XML'
            <?xml version="1.0"?>
            <routes>
                <route url="/V1/carts/mine/items" method="post">
                    <service class="A\Api\CartItemRepositoryInterface" method="save"/>
                    <resources><resource ref="self"/></resources>
                </route>
                <route url="/V1/broken" method="GET"/>
            </routes>
            XML));

        self::assertSame([
            ['observer', 'frontend', 'checkout_cart_add_product_complete', 'a', 'A\Observer\One', [], 4],
            ['observer', 'frontend', 'checkout_cart_add_product_complete', 'b', '', ['disabled' => true], 5],
        ], $this->extract(new EventsXmlExtractor(), 'm/etc/frontend/events.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <event name="Checkout_Cart_Add_Product_Complete">
                    <observer name="a" instance="A\Observer\One"/>
                    <observer name="b" disabled="1"/>
                </event>
            </config>
            XML));

        self::assertSame([
            ['cron_job', 'global', 'a_job', '', 'A\Cron\Job::execute', ['group' => 'default', 'schedule' => '*/5 * * * *'], 4],
            ['cron_job', 'global', 'b_job', '', 'A\Cron\Other::run', ['group' => 'index', 'config_path' => 'a/b/c'], 9],
        ], $this->extract(new CrontabXmlExtractor(), 'm/etc/crontab.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <group id="default">
                    <job name="a_job" instance="A\Cron\Job">
                        <schedule>*/5 * * * *</schedule>
                    </job>
                </group>
                <group id="index">
                    <job name="b_job" instance="A\Cron\Other" method="run"><config_path>a/b/c</config_path></job>
                </group>
            </config>
            XML));

        self::assertSame([['route', 'adminhtml', 'admin', 'catalog', 'catalog', ['modules' => [['name' => 'A_Catalog', 'before' => 'Magento_Backend']]], 4]], $this->extract(new RoutesXmlExtractor(), 'm/etc/adminhtml/routes.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <router id="admin">
                    <route id="catalog" frontName="catalog">
                        <module name="A_Catalog" before="Magento_Backend"/>
                    </route>
                </router>
            </config>
            XML));

        self::assertSame([['consumer', 'global', 'a.consumer', '', 'A\Model\Consumer::process', ['queue' => 'a.queue', 'connection' => 'db'], 3]], $this->extract(new QueueConsumerXmlExtractor(), 'm/etc/queue_consumer.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <consumer name="a.consumer" queue="a.queue" connection="db" handler="A\Model\Consumer::process"/>
            </config>
            XML));

        self::assertSame([['module_declaration', 'global', 'A_Shop', '', '', ['sequence' => ['Magento_Store', 'Magento_Catalog']], 3]], $this->extract(new ModuleXmlExtractor(), 'm/etc/module.xml', <<<'XML'
            <?xml version="1.0"?>
            <config>
                <module name="A_Shop">
                    <sequence><module name="Magento_Store"/><module name="Magento_Catalog"/></sequence>
                </module>
            </config>
            XML));
    }

    public function testMalformedAndEmptyFilesAreParseErrors(): void
    {
        $broken = (new DiXmlExtractor())->extract("<?xml version=\"1.0\"?>\n<config>\n  <type name=\"A\">\n</config>\n", self::REV, 'm/etc/di.xml');
        self::assertTrue($broken->hasParseErrors());
        self::assertSame([], $broken->config);
        self::assertGreaterThanOrEqual(3, $broken->parseErrors[0]->line);

        self::assertTrue((new DiXmlExtractor())->extract('', self::REV, 'm/etc/di.xml')->hasParseErrors());
    }

    public function testExternalEntitiesAreNotLoaded(): void
    {
        $facts = (new DiXmlExtractor())->extract(<<<'XML'
            <?xml version="1.0"?>
            <!DOCTYPE config [<!ENTITY secret SYSTEM "file:///etc/passwd">]>
            <config><preference for="A" type="&secret;"/></config>
            XML, self::REV, 'm/etc/di.xml');

        $leaked = array_filter($facts->config, static fn(ConfigFact $f): bool => str_contains($f->value, 'root:'));
        self::assertSame([], $leaked, 'entities are never expanded from the file system or network');
    }

    /**
     * @return list<array{string, string, string, string, string, array<string, mixed>, int}>
     */
    private function extract(FileExtractor $extractor, string $path, string $xml): array
    {
        self::assertTrue($extractor->supports($path), $path);
        $facts = $extractor->extract($xml, self::REV, $path);
        self::assertSame([], $facts->parseErrors);

        return array_map(static fn(ConfigFact $f): array => [$f->type, $f->area, $f->subject, $f->name, $f->value, $f->data, $f->line], $facts->config);
    }
}
