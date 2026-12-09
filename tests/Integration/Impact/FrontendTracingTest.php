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
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Scripts, Knockout templates and styles reached through templates, layout files and RequireJS
 * configuration. The fixture mirrors common storefront changes: a theme mixin of a menu component
 * that a template loads by its alias, theme and module styles, a checkout UI component, and the
 * template of a widget that editors place in CMS content.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class FrontendTracingTest extends TestCase
{
    private const string MENU = 'app/code/Acme/Menu';
    private const string PRODUCTS = 'app/code/Acme/Products';
    private const string THEME = 'app/design/frontend/Acme/shop';

    public function testAThemeMixinOfAComponentATemplateLoadsByItsAliasReachesEveryPage(): void
    {
        $repo = self::fixture();
        $repo->write(self::THEME . '/Acme_Menu/web/js/menu-mixin.js', str_replace('v1', 'v2', $repo->read(self::THEME . '/Acme_Menu/web/js/menu-mixin.js')));
        $repo->commit('mixin');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame('complete', $doc['status']);
        self::assertSame(['module_level'], array_column($doc['changes'], 'kind'));
        self::assertSame(['ep:layout:frontend:default'], array_column($doc['entry_points'], 'id'));
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'layout_file layout handle default → app/code/Acme/Menu/view/frontend/layout/default.xml proven (module Acme_Menu layout file of handle default)',
            'template app/code/Acme/Menu/view/frontend/layout/default.xml → app/code/Acme/Menu/view/frontend/templates/init.phtml proven (block "acme.menu.init" template Acme_Menu::init.phtml)',
            'js_component app/code/Acme/Menu/view/frontend/templates/init.phtml → app/code/Acme/Menu/view/frontend/web/js/menu.js inferred (template x-magento-init acmeMenu; map acmeMenu → Acme_Menu/js/menu (app/code/Acme/Menu/view/frontend/requirejs-config.js:4))',
            'requirejs_mixin app/code/Acme/Menu/view/frontend/web/js/menu.js → app/design/frontend/Acme/shop/Acme_Menu/web/js/menu-mixin.js inferred (Acme_Menu/js/menu-mixin is a mixin of Acme_Menu/js/menu (app/design/frontend/Acme/shop/requirejs-config.js:5); theme frontend/Acme/shop file)',
        ], self::steps($doc['entry_points'][0]));
    }

    public function testStylesReachEveryPageOfTheThemeButEmailStylesAreNamed(): void
    {
        $repo = self::fixture();
        foreach ([self::THEME . '/web/css/source/_extend.less', self::MENU . '/view/frontend/web/css/source/_module.less', self::THEME . '/web/css/source/_email-extend.less'] as $file) {
            $repo->write($file, str_replace('red', 'blue', $repo->read($file)));
        }
        $repo->commit('styles');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame(['ep:layout:frontend:default'], array_column($doc['entry_points'], 'id'));
        self::assertSame([
            'file:app/code/Acme/Menu/view/frontend/web/css/source/_module.less@head',
            'file:app/design/frontend/Acme/shop/web/css/source/_extend.less@head',
        ], array_column($doc['entry_points'][0]['paths'], 'seed'));
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'theme_style layout handle default → app/design/frontend/Acme/shop/web/css/source/_extend.less inferred (compiled into styles-m.css/styles-l.css of theme frontend/Acme/shop, which every page of the theme loads)',
        ], self::steps($doc['entry_points'][0], 'file:' . self::THEME . '/web/css/source/_extend.less@head'));
        self::assertSame('partial', $doc['status']);
        self::assertSame([[
            'code' => 'untraced_view_file',
            'message' => 'Changed view file reaches no entry point: e-mail styles are compiled into transactional e-mails, not pages. Send the e-mails that use them. Find the pages or admin screens that show it and test them by hand.',
            'path' => self::THEME . '/web/css/source/_email-extend.less',
        ]], self::reasons($doc));
    }

    public function testAUiComponentAndItsKnockoutTemplateReachTheirPage(): void
    {
        $repo = self::fixture();
        foreach ([self::MENU . '/view/frontend/web/template/summary.html', self::MENU . '/view/frontend/web/js/model/totals.js'] as $file) {
            $repo->write($file, str_replace('v1', 'v2', $repo->read($file)));
        }
        $repo->commit('checkout summary');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame('complete', $doc['status']);
        self::assertSame(['ep:layout:frontend:checkout_index_index'], array_column($doc['entry_points'], 'id'));
        self::assertSame([
            'entry_point ep:layout:frontend:checkout_index_index → layout handle checkout_index_index',
            'layout_file layout handle checkout_index_index → app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml proven (module Acme_Menu layout file of handle checkout_index_index)',
            'js_component app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml → app/code/Acme/Menu/view/frontend/web/js/view/summary.js proven (jsLayout component Acme_Menu/js/view/summary)',
            'js_dependency app/code/Acme/Menu/view/frontend/web/js/view/summary.js → app/code/Acme/Menu/view/frontend/web/js/model/totals.js proven (script requires ../model/totals)',
        ], self::steps($doc['entry_points'][0], 'file:' . self::MENU . '/view/frontend/web/js/model/totals.js@head'));
        self::assertSame([
            'entry_point ep:layout:frontend:checkout_index_index → layout handle checkout_index_index',
            'layout_file layout handle checkout_index_index → app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml proven (module Acme_Menu layout file of handle checkout_index_index)',
            'ko_template app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml → app/code/Acme/Menu/view/frontend/web/template/summary.html proven (layout Knockout template Acme_Menu/summary)',
        ], self::steps($doc['entry_points'][0], 'file:' . self::MENU . '/view/frontend/web/template/summary.html@head'));
    }

    public function testAWidgetTemplateAndItsScriptNameTheWidgetUntilLayoutPlacesIt(): void
    {
        $repo = self::fixture();
        foreach ([self::THEME . '/Acme_Products/templates/product/widget/grid.phtml', self::THEME . '/Acme_Products/web/js/product-grid.js'] as $file) {
            $repo->write($file, str_replace('v1', 'v2', $repo->read($file)));
        }
        $repo->commit('widget grid');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame('partial', $doc['status']);
        self::assertSame([], $doc['entry_points']);
        $widget = 'template of widget "Acme Products List" (acme_products_list, app/code/Acme/Products/etc/widget.xml); theme frontend/Acme/shop overrides it. Editors place widgets in CMS pages, CMS blocks or widget instances, which are in the database. Test the pages that show this widget.';
        self::assertSame([
            ['code' => 'untraced_view_file', 'message' => 'Changed view file reaches no entry point: it is the ' . $widget, 'path' => self::THEME . '/Acme_Products/templates/product/widget/grid.phtml'],
            ['code' => 'untraced_view_file', 'message' => 'Changed view file reaches no entry point: it is loaded by the ' . $widget, 'path' => self::THEME . '/Acme_Products/web/js/product-grid.js'],
        ], self::reasons($doc));

        // The same widget placed by layout XML is traced to that page.
        $repo->write(self::PRODUCTS . '/view/frontend/layout/cms_index_index.xml', self::layout("    <body>\n        <block class=\"Acme\\Products\\Block\\ProductsList\" name=\"home.products\"/>\n    </body>\n"));
        $repo->commit('home products');
        $repo->tag('placed');
        foreach ([self::THEME . '/Acme_Products/templates/product/widget/grid.phtml', self::THEME . '/Acme_Products/web/js/product-grid.js'] as $file) {
            $repo->write($file, str_replace('v2', 'v3', $repo->read($file)));
        }
        $repo->commit('widget grid again');
        $repo->tag('v3');

        $doc = self::analyze($repo, 'placed', 'v3');

        self::assertSame('complete', $doc['status']);
        self::assertSame(['ep:layout:frontend:cms_index_index'], array_column($doc['entry_points'], 'id'));
        self::assertSame([
            'entry_point ep:layout:frontend:cms_index_index → layout handle cms_index_index',
            'layout_file layout handle cms_index_index → app/code/Acme/Products/view/frontend/layout/cms_index_index.xml proven (module Acme_Products layout file of handle cms_index_index)',
            'block_template app/code/Acme/Products/view/frontend/layout/cms_index_index.xml → Acme\Products\Block\ProductsList::$_template inferred (block "home.products" of class Acme\Products\Block\ProductsList sets no template: its class\'s $_template applies)',
            'template Acme\Products\Block\ProductsList::$_template → app/design/frontend/Acme/shop/Acme_Products/templates/product/widget/grid.phtml inferred ($_template = \'Acme_Products::product/widget/grid.phtml\' in Acme\Products\Block\ProductsList; theme frontend/Acme/shop overrides it)',
            'js_component app/design/frontend/Acme/shop/Acme_Products/templates/product/widget/grid.phtml → app/design/frontend/Acme/shop/Acme_Products/web/js/product-grid.js inferred (template x-magento-init Acme_Products/js/product-grid; theme frontend/Acme/shop overrides it)',
        ], self::steps($doc['entry_points'][0], 'file:' . self::THEME . '/Acme_Products/web/js/product-grid.js@head'));
    }

    public function testAChangedRequireJsConfigReachesEveryPageAndAnUnreadableOneIsAParseError(): void
    {
        $repo = self::fixture();
        $repo->write(self::THEME . '/requirejs-config.js', "var config = {\n    deps: ['js/theme']\n};\n")
            ->write(self::MENU . '/view/frontend/requirejs-config.js', "// Built at runtime\nwindow.acmeConfig = build();\n");
        $repo->commit('requirejs');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame(['configuration', 'configuration'], array_column($doc['changes'], 'kind'));
        self::assertSame(['ep:layout:frontend:default'], array_column($doc['entry_points'], 'id'));
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'requirejs_config layout handle default → app/design/frontend/Acme/shop/requirejs-config.js inferred (merged into the requirejs-config.js every page of the area loads)',
        ], self::steps($doc['entry_points'][0], 'file:' . self::THEME . '/requirejs-config.js@head'));
        self::assertSame([[
            'code' => 'parse_error',
            'message' => 'No RequireJS configuration object found (expected "var config = {…}" or "require.config({…})").',
            'path' => self::MENU . '/view/frontend/requirejs-config.js',
        ]], self::reasons($doc));
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<array<string, mixed>>
     */
    private static function reasons(array $doc): array
    {
        \assert(\is_array($doc['partial_reasons']));

        return array_values(array_map(static fn(array $r): array => array_intersect_key($r, array_flip(['code', 'message', 'path'])), $doc['partial_reasons']));
    }

    /**
     * @param array<string, mixed> $entryPoint
     * @param string|null          $seed       the path of this seed (default: the first path)
     *
     * @return list<string>
     */
    private static function steps(array $entryPoint, ?string $seed = null): array
    {
        $paths = $entryPoint['paths'];
        \assert(\is_array($paths));
        if (null !== $seed) {
            $paths = array_values(array_filter($paths, static fn(array $p): bool => $seed === $p['seed']));
        }
        \assert(\is_array($paths[0]) && \is_array($paths[0]['steps']));

        return array_values(array_map(
            static fn(array $s): string => 'entry_point' === $s['kind'] ? \sprintf('entry_point %s → %s', $s['from'], $s['to']) : \sprintf('%s %s → %s %s (%s)', $s['kind'], $s['from'], $s['to'], $s['strength'], $s['via']),
            $paths[0]['steps'],
        ));
    }

    private static function layout(string $body): string
    {
        return "<?xml version=\"1.0\"?>\n<page xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">\n{$body}</page>\n";
    }

    private static function fixture(): TempGitRepo
    {
        $repo = TempGitRepo::create();
        $menu = self::MENU;
        $products = self::PRODUCTS;
        $theme = self::THEME;

        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Menu' => 1, 'Acme_Products' => 1]];\n")
            ->write('lib/internal/Magento/Framework/View/Element/Template.php', "<?php\n\nnamespace Magento\\Framework\\View\\Element;\n\nclass Template\n{\n}\n")
            ->write("{$menu}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Menu'))
            ->write("{$menu}/etc/module.xml", AcmeGreetingFixture::module('Acme_Menu'))
            ->write("{$menu}/view/frontend/layout/default.xml", self::layout("    <body>\n        <block class=\"Magento\\Framework\\View\\Element\\Template\" name=\"acme.menu.init\" template=\"Acme_Menu::init.phtml\"/>\n    </body>\n"))
            ->write("{$menu}/view/frontend/templates/init.phtml", "<nav class=\"acme-navigation\"></nav>\n<script type=\"text/x-magento-init\">\n    {\".acme-navigation\": {\"acmeMenu\": {\"delay\": <?= (int) \$block->getDelay() ?>}}}\n</script>\n")
            ->write("{$menu}/view/frontend/requirejs-config.js", "var config = {\n    map: {\n        '*': {\n            acmeMenu: 'Acme_Menu/js/menu'\n        }\n    }\n};\n")
            ->write("{$menu}/view/frontend/web/js/menu.js", "define(['jquery'], function ($) {\n    'use strict';\n    return function () { return 'v1'; };\n});\n")
            ->write("{$menu}/view/frontend/web/css/source/_module.less", ".acme-navigation { color: red; }\n")
            ->write("{$menu}/view/frontend/layout/checkout_index_index.xml", self::layout(<<<'XML'
                    <body>
                        <referenceBlock name="checkout.root">
                            <arguments>
                                <argument name="jsLayout" xsi:type="array">
                                    <item name="components" xsi:type="array">
                                        <item name="acme-summary" xsi:type="array">
                                            <item name="component" xsi:type="string">Acme_Menu/js/view/summary</item>
                                            <item name="config" xsi:type="array">
                                                <item name="template" xsi:type="string">Acme_Menu/summary</item>
                                            </item>
                                        </item>
                                    </item>
                                </argument>
                            </arguments>
                        </referenceBlock>
                    </body>

                XML))
            ->write("{$menu}/view/frontend/web/js/view/summary.js", "define([\n    'uiComponent',\n    '../model/totals'\n], function (Component, totals) {\n    return Component.extend({});\n});\n")
            ->write("{$menu}/view/frontend/web/js/model/totals.js", "define([], function () {\n    return {value: 'v1'};\n});\n")
            ->write("{$menu}/view/frontend/web/template/summary.html", "<div data-bind=\"text: value\">v1</div>\n")
            ->write("{$products}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Products'))
            ->write("{$products}/etc/module.xml", AcmeGreetingFixture::module('Acme_Products'))
            ->write("{$products}/Block/ProductsList.php", "<?php\n\nnamespace Acme\\Products\\Block;\n\nclass ProductsList extends \\Magento\\Framework\\View\\Element\\Template\n{\n    protected \$_template = 'Acme_Products::product/widget/grid.phtml';\n}\n")
            ->write("{$products}/etc/widget.xml", <<<'XML'
                <?xml version="1.0"?>
                <widgets xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                    <widget id="acme_products_list" class="Acme\Products\Block\ProductsList">
                        <label translate="true">Acme Products List</label>
                        <parameters>
                            <parameter name="template" xsi:type="select" visible="true">
                                <options>
                                    <option name="default" value="Acme_Products::product/widget/grid.phtml" selected="true">
                                        <label>Products Grid Template</label>
                                    </option>
                                </options>
                            </parameter>
                        </parameters>
                    </widget>
                </widgets>

                XML)
            ->write("{$products}/view/frontend/templates/product/widget/grid.phtml", "<ol>v1</ol>\n")
            ->write("{$theme}/registration.php", AcmeGreetingFixture::registration('THEME', 'frontend/Acme/shop'))
            ->write("{$theme}/requirejs-config.js", "var config = {\n    config: {\n        mixins: {\n            'Acme_Menu/js/menu': {\n                'Acme_Menu/js/menu-mixin': true\n            },\n        }\n    }\n};\n")
            ->write("{$theme}/Acme_Menu/web/js/menu-mixin.js", "define([], function () {\n    return function (menu) { return menu; /* v1 */ };\n});\n")
            ->write("{$theme}/web/css/source/_extend.less", ".page-header { color: red; }\n")
            ->write("{$theme}/web/css/source/_email-extend.less", ".email-header { color: red; }\n")
            ->write("{$theme}/web/js/theme.js", "define([], function () {});\n")
            ->write("{$theme}/Acme_Products/templates/product/widget/grid.phtml", "<ol class=\"products-grid\">v1</ol>\n<script type=\"text/x-magento-init\">\n    {\"*\": {\"Acme_Products/js/product-grid\": {}}}\n</script>\n")
            ->write("{$theme}/Acme_Products/web/js/product-grid.js", "define(['jquery'], function ($) {\n    return 'v1';\n});\n");
        $repo->commit('v1');
        $repo->tag('v1');

        return $repo;
    }

    private static function service(TempGitRepo $repo): IndexService
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));

        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head): array
    {
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $doc = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($doc));

        return $doc;
    }
}
