<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * Front-end tracing (0.1.2): modules Acme_Menu and Acme_Products and the theme frontend/Acme/shop, with
 * RequireJS configuration, mixins, jsLayout components, Knockout templates, styles and a widget.
 *
 * Tag: v1.
 */
final class FrontendFixture
{
    public const string MENU = 'app/code/Acme/Menu';
    public const string PRODUCTS = 'app/code/Acme/Products';
    public const string THEME = 'app/design/frontend/Acme/shop';

    public static function create(): TempGitRepo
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

    public static function layout(string $body): string
    {
        return "<?xml version=\"1.0\"?>\n<page xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">\n{$body}</page>\n";
    }
}
