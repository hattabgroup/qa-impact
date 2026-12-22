<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Magento;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\Extractor\FrontendComponentExtractor;
use QaImpact\Adapter\Magento\Extractor\JsModuleExtractor;
use QaImpact\Adapter\Magento\Extractor\LayoutXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\RequireJsConfigExtractor;
use QaImpact\Adapter\Magento\Extractor\UiComponentXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\WidgetXmlExtractor;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Index\Extraction\ProjectCodeExtractor;

final class FrontendExtractorsTest extends TestCase
{
    public function testRequireJsConfigMapPathsMixinsAndDeps(): void
    {
        $facts = (new RequireJsConfigExtractor())->extract(<<<'JS'
            /**
             * Copyright © Acme. All rights reserved.
             */
            var config = {
                map: {
                    '*': {
                        acmeMenu: 'Acme_Menu/js/menu', // the menu widget
                        "acme/slider": "Acme_Menu/js/slider",
                    },
                    'Acme_Menu/js/menu': {
                        jquery: 'Acme_Menu/js/jquery-shim'
                    }
                },
                paths: {
                    'slick': 'Acme_Menu/js/lib/slick.min',
                    fallback: ['Acme_Menu/js/first', 'https://cdn.example.com/second']
                },
                shim: {slick: {deps: ['jquery']}},
                config: {
                    mixins: {
                        'Magento_Checkout/js/action/place-order': {
                            'Acme_Menu/js/place-order-mixin': true,
                            'Acme_Menu/js/disabled-mixin': false
                        }
                    }
                },
                deps: ['Acme_Menu/js/everywhere'],
                callback: function () { return {map: {}}; }
            };
            JS, 'c', 'app/code/Acme/Menu/view/frontend/requirejs-config.js');

        self::assertSame([], $facts->parseErrors);
        self::assertSame([
            'requirejs_map * acmeMenu Acme_Menu/js/menu :7',
            'requirejs_map * acme/slider Acme_Menu/js/slider :8',
            'requirejs_map Acme_Menu/js/menu jquery Acme_Menu/js/jquery-shim :11',
            'requirejs_path  slick Acme_Menu/js/lib/slick.min :15',
            'requirejs_path  fallback Acme_Menu/js/first :16',
            'requirejs_mixin Magento_Checkout/js/action/place-order  Acme_Menu/js/place-order-mixin :22',
            'requirejs_deps   Acme_Menu/js/everywhere :27',
        ], self::rows($facts));
    }

    public function testRequireConfigCallAndUnreadableFile(): void
    {
        $extractor = new RequireJsConfigExtractor();
        self::assertTrue($extractor->supports('app/design/frontend/Acme/shop/Acme_Menu/requirejs-config.js'));
        self::assertFalse($extractor->supports('app/code/Acme/Menu/view/frontend/web/js/menu.js'));

        $facts = $extractor->extract("require.config({\n    map: {'*': {a: 'Acme_Menu/js/a'}}\n});\n", 'c', 'requirejs-config.js');
        self::assertSame(['requirejs_map * a Acme_Menu/js/a :2'], self::rows($facts));

        $facts = $extractor->extract("window.config = build();\n", 'c', 'requirejs-config.js');
        self::assertSame([], $facts->config);
        self::assertCount(1, $facts->parseErrors);
    }

    public function testTemplateComponents(): void
    {
        $facts = (new FrontendComponentExtractor())->extract(<<<'PHTML'
            <?php /** @var $block \Magento\Framework\View\Element\Template */ ?>
            <div class="acme" data-mage-init='{"acmeMenu": {"delay": 300}, "collapsible": {}}'></div>
            <div data-mage-init="<?= $block->escapeHtmlAttr($block->getInit()) ?>"></div>
            <div data-mage-init="{&quot;Acme_Menu/js/toggle&quot;: {}}"></div>
            <script type="text/x-magento-init">
                {
                    "<?= $block->escapeJs($block->getSelector()) ?>": {
                        "Magento_Ui/js/core/app": {
                            "components": {
                                "summary": {"component": "Acme_Menu/js/view/summary", "template": "Acme_Menu/summary", "count": <?= (int) $block->getCount() ?>}
                            }
                        }
                    }
                }
            </script>
            <script>
                require(['jquery', 'Acme_Menu/js/inline'], function ($) {});
            </script>
            PHTML, 'c', 'app/code/Acme/Menu/view/frontend/templates/menu.phtml');

        self::assertSame([
            'js_component  data-mage-init acmeMenu :2',
            'js_component  data-mage-init collapsible :2',
            'js_component  data-mage-init Acme_Menu/js/toggle :4',
            'js_component  x-magento-init Magento_Ui/js/core/app :8',
            'js_component  component Acme_Menu/js/view/summary :10',
            'ko_template  template Acme_Menu/summary :10',
            'js_component  require Acme_Menu/js/inline :17',
            'js_component  require jquery :17',
        ], self::rows($facts));
        self::assertSame([], (new FrontendComponentExtractor())->extract("<p>Hello</p>\n", 'c', 'x.phtml')->config);
    }

    public function testDataMageInitWithPhpInIt(): void
    {
        $facts = (new FrontendComponentExtractor())->extract(<<<'PHTML'
            <ul data-mage-init='{"Acme_Menu/js/load-more": {"pageSize": <?= (int) $pageSize ?>, "url": "<?= $block->escapeUrl($block->getUrl('x')) ?>"}}'></ul>
            <div class="gallery" data-mage-init='<?= $escaper->escapeHtmlAttr($block->encodeJson([
                'Acme_Menu/js/gallery' => ['items' => $block->getItems(), 'label' => 'Acme_Menu/js/not-a-key'],
            ])) ?>'></div>
            <div data-mage-init="<?= $block->escapeHtmlAttr($block->getInit()) ?>"></div>
            PHTML, 'c', 'app/code/Acme/Menu/view/frontend/templates/look.phtml');

        self::assertSame([
            'js_component  data-mage-init Acme_Menu/js/load-more :1',
            'js_component  data-mage-init Acme_Menu/js/gallery :3',
        ], self::rows($facts), 'a value, not a key, names no component; PHP that only calls a method says nothing');
    }

    public function testProjectScriptDependenciesAndComponents(): void
    {
        $extractor = new JsModuleExtractor();
        self::assertTrue($extractor->supports('app/design/frontend/Acme/shop/Acme_Menu/web/js/menu-mixin.js'));
        self::assertInstanceOf(ProjectCodeExtractor::class, $extractor, 'other vendor scripts are listed, not read (IndexSettingsTest)');
        self::assertFalse($extractor->supports('app/design/frontend/Acme/shop/requirejs-config.js'));
        self::assertFalse($extractor->supports('app/code/Acme/Menu/view/frontend/web/js/lib.min.js'));

        $facts = $extractor->extract(<<<'JS'
            define([
                'jquery',
                './model/totals',
                'text!Acme_Menu/template/row.html'
            ], function ($, totals) {
                return Component.extend({
                    defaults: {
                        template: 'Acme_Menu/summary',
                        'component': "Acme_Menu/js/view/child",
                        message: 'Not a template: just text'
                    }
                });
            });
            JS, 'c', 'app/code/Acme/Menu/view/frontend/web/js/view/summary.js');

        self::assertSame([
            'js_dependency   jquery :2',
            'js_dependency   ./model/totals :3',
            'js_dependency   text!Acme_Menu/template/row.html :4',
            'ko_template   Acme_Menu/summary :8',
            'js_component   Acme_Menu/js/view/child :9',
        ], self::rows($facts));
    }

    #[RequiresPhpExtension('dom')]
    public function testLayoutJsLayoutAndHeadAssets(): void
    {
        $facts = (new LayoutXmlExtractor())->extract(<<<'XML'
            <?xml version="1.0"?>
            <page xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <head>
                    <css src="Acme_Menu::css/menu.css"/>
                    <script src="Acme_Menu::js/head.js"/>
                    <link src="https://fonts.example.com/font.css" src_type="url"/>
                </head>
                <body>
                    <referenceBlock name="checkout.root">
                        <arguments>
                            <argument name="jsLayout" xsi:type="array">
                                <item name="component" xsi:type="string">Acme_Menu/js/view/summary</item>
                                <item name="template" xsi:type="string">Acme_Menu/summary</item>
                                <item name="title" xsi:type="string">Summary</item>
                            </argument>
                        </arguments>
                    </referenceBlock>
                </body>
            </page>
            XML, 'c', 'app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml');

        self::assertSame([
            'page_asset  css Acme_Menu::css/menu.css :4',
            'page_asset  script Acme_Menu::js/head.js :5',
            'js_component   Acme_Menu/js/view/summary :12',
            'ko_template   Acme_Menu/summary :13',
        ], self::rows($facts, ['page_asset', 'js_component', 'ko_template']));
    }

    #[RequiresPhpExtension('dom')]
    public function testUiComponentDataProviders(): void
    {
        $extractor = new UiComponentXmlExtractor();
        self::assertTrue($extractor->supports('app/code/Acme/Menu/view/adminhtml/ui_component/acme_menu_form.xml'));
        self::assertTrue($extractor->supports('app/design/adminhtml/Acme/backend/Magento_Sales/ui_component/sales_order_grid.xml'));
        self::assertFalse($extractor->supports('app/code/Acme/Menu/view/adminhtml/layout/acme_menu_index.xml'));
        self::assertSame('Magento_Sales', UiComponentXmlExtractor::themeModuleOf('app/design/adminhtml/Acme/backend/Magento_Sales/ui_component/sales_order_grid.xml'));

        $facts = $extractor->extract(<<<'XML'
            <?xml version="1.0"?>
            <form xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <dataSource name="acme_menu_form_data_source">
                    <dataProvider class="\Acme\Menu\Ui\ItemDataProvider" name="acme_menu_form_data_source"/>
                </dataSource>
                <dataSource name="legacy">
                    <argument name="dataProvider" xsi:type="configurableObject">
                        <argument name="class" xsi:type="string">AcmeMenuLegacyProvider</argument>
                        <argument name="name" xsi:type="string">legacy</argument>
                    </argument>
                </dataSource>
                <dataSource name="broken">
                    <dataProvider class="not a class" name="broken"/>
                </dataSource>
            </form>
            XML, 'c', 'app/code/Acme/Menu/view/adminhtml/ui_component/acme_menu_form.xml');

        self::assertSame([
            'ui_data_provider  acme_menu_form_data_source Acme\Menu\Ui\ItemDataProvider :4',
            'ui_data_provider   AcmeMenuLegacyProvider :8',
        ], self::rows($facts));
        self::assertSame(['adminhtml', 'adminhtml'], array_map(static fn(ConfigFact $f): string => $f->area, $facts->config));
    }

    #[RequiresPhpExtension('dom')]
    public function testWidgetTemplates(): void
    {
        $extractor = new WidgetXmlExtractor();
        self::assertTrue($extractor->supports('app/code/Acme/Products/etc/widget.xml'));
        $facts = $extractor->extract(<<<'XML'
            <?xml version="1.0"?>
            <widgets xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                <widget id="acme_list" class="\Acme\Products\Block\ProductsList">
                    <label translate="true">Acme List</label>
                    <parameters>
                        <parameter name="title" xsi:type="text"/>
                        <parameter name="template" xsi:type="select">
                            <options>
                                <option name="grid" value="Acme_Products::grid.phtml" selected="true"/>
                                <option name="list" value="Acme_Products::list.phtml"/>
                            </options>
                        </parameter>
                    </parameters>
                </widget>
                <widget id="acme_banner" class="Acme\Products\Block\Banner">
                    <parameters>
                        <parameter name="template" xsi:type="text"><value>banner.phtml</value></parameter>
                    </parameters>
                </widget>
            </widgets>
            XML, 'c', 'app/code/Acme/Products/etc/widget.xml');

        self::assertSame([
            'widget_template Acme\Products\Block\ProductsList acme_list Acme_Products::grid.phtml :9 Acme List',
            'widget_template Acme\Products\Block\ProductsList acme_list Acme_Products::list.phtml :10 Acme List',
            'widget_template Acme\Products\Block\Banner acme_banner banner.phtml :17 acme_banner',
        ], array_map(static fn(ConfigFact $f): string => self::row($f) . ' ' . $f->string('label'), $facts->config));
    }

    /**
     * @param list<string>|null $types
     *
     * @return list<string>
     */
    private static function rows(FileFacts $facts, ?array $types = null): array
    {
        $config = null === $types ? $facts->config : array_values(array_filter($facts->config, static fn(ConfigFact $f): bool => \in_array($f->type, $types, true)));

        return array_map(self::row(...), $config);
    }

    private static function row(ConfigFact $fact): string
    {
        return \sprintf('%s %s %s %s :%d', $fact->type, $fact->subject, $fact->name, $fact->value, $fact->line);
    }
}
