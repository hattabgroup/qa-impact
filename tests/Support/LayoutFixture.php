<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * Layout and template tracing: modules Acme_Menu and Acme_ShopMenu and the theme frontend/Acme/shop,
 * with layout handles, blocks, templates, theme overrides, view models and included handles.
 *
 * Tag: v1.
 */
final class LayoutFixture
{
    public const string MENU = 'app/code/Acme/Menu';
    public const string SHOP = 'app/code/Acme/ShopMenu';
    public const string THEME = 'app/design/frontend/Acme/shop';

    public static function create(): TempGitRepo
    {
        $repo = TempGitRepo::create();
        $menu = self::MENU;
        $shop = self::SHOP;
        $theme = self::THEME;
        $layout = static fn(string $body): string => "<?xml version=\"1.0\"?>\n<page xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">\n{$body}</page>\n";
        $class = static fn(string $ns, string $name, string $extends, string $body = ''): string => "<?php\n\nnamespace {$ns};\n\nclass {$name} extends {$extends}\n{\n{$body}}\n";
        $returns = "    public function value()\n    {\n        return 'v1';\n    }\n";

        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Menu' => 1, 'Acme_ShopMenu' => 1, 'Acme_Off' => 0]];\n")
            ->write('lib/internal/Magento/Framework/View/Element/Template.php', <<<'PHP'
                <?php

                namespace Magento\Framework\View\Element;

                class Template
                {
                    public function __construct()
                    {
                        $this->_construct();
                    }

                    protected function _construct()
                    {
                    }
                }

                PHP)
            ->write("{$menu}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Menu'))
            ->write("{$menu}/etc/module.xml", AcmeGreetingFixture::module('Acme_Menu'))
            ->write("{$menu}/Block/Menu.php", <<<'PHP'
                <?php

                namespace Acme\Menu\Block;

                class Menu extends \Magento\Framework\View\Element\Template
                {
                    protected function _construct()
                    {
                        parent::_construct();
                        $this->cacheKey = $this->getMenuCacheKey();
                    }

                    public function getMenuCacheKey()
                    {
                        return 'menu_' . $_SERVER['REQUEST_URI'];
                    }
                }

                PHP)
            ->write("{$menu}/Block/Banner.php", $class('Acme\Menu\Block', 'Banner', '\Magento\Framework\View\Element\Template', "    protected \$_template = 'Acme_Menu::banner.phtml';\n\n    protected function _construct()\n    {\n        parent::_construct();\n    }\n"))
            ->write("{$menu}/Block/AccountNav.php", $class('Acme\Menu\Block', 'AccountNav', '\Magento\Framework\View\Element\Template', "    protected \$_template = 'Acme_Menu::nav-default.phtml';\n\n" . $returns))
            ->write("{$menu}/Block/Widget.php", $class('Acme\Menu\Block', 'Widget', '\Magento\Framework\View\Element\Template', "    protected function _prepareLayout()\n    {\n        \$this->setTemplate('widget.phtml');\n    }\n"))
            ->write("{$menu}/Block/Promo.php", $class('Acme\Menu\Block', 'Promo', '\Magento\Framework\View\Element\Template'))
            ->write("{$menu}/Block/Shared.php", $class('Acme\Menu\Block', 'Shared', '\Magento\Framework\View\Element\Template', $returns))
            ->write("{$menu}/ViewModel/Price.php", "<?php\n\nnamespace Acme\\Menu\\ViewModel;\n\nclass Price\n{\n{$returns}}\n")
            ->write("{$menu}/view/frontend/layout/default.xml", $layout("    <referenceContainer name=\"header\">\n        <block class=\"Acme\\Menu\\Block\\Menu\" name=\"acme.menu\" template=\"Acme_Menu::menu.phtml\"/>\n        <block class=\"Acme\\Menu\\Block\\Promo\" name=\"acme.promo\"/>\n        <block name=\"acme.plain\" template=\"Acme_Menu::plain.phtml\"/>\n    </referenceContainer>\n"))
            ->write("{$menu}/view/frontend/layout/cms_index_index.xml", $layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\Banner\" name=\"home.banner\"/>\n        <block class=\"Acme\\ShopMenu\\Block\\Banner\" name=\"shop.banner\"/>\n        <block class=\"Acme\\ShopMenu\\Block\\OwnBanner\" name=\"own.banner\"/>\n        <block class=\"Acme\\Menu\\Block\\Widget\" name=\"home.widget\"/>\n    </body>\n"))
            ->write("{$menu}/view/frontend/layout/customer_account.xml", $layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\AccountNav\" name=\"account.nav\" template=\"account/nav.phtml\"/>\n    </body>\n"))
            ->write("{$menu}/view/frontend/layout/customer_account_index.xml", $layout("    <update handle=\"customer_account\"/>\n"))
            ->write("{$menu}/view/frontend/layout/catalog_product_view.xml", $layout("    <body>\n        <block class=\"Magento\\Framework\\View\\Element\\Template\" name=\"product.price\">\n            <arguments>\n                <argument name=\"price\" xsi:type=\"object\">Acme\\Menu\\ViewModel\\Price</argument>\n                <argument name=\"label\" xsi:type=\"string\">Price</argument>\n                <argument name=\"template\" xsi:type=\"string\">Acme_Menu::price.phtml</argument>\n            </arguments>\n        </block>\n    </body>\n"))
            ->write("{$menu}/view/base/layout/acme_shared.xml", $layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\Shared\" name=\"acme.shared\"/>\n    </body>\n"))
            ->write("{$menu}/view/frontend/templates/menu.phtml", "<nav>v1</nav>\n")
            ->write("{$menu}/view/frontend/templates/account/nav.phtml", "<ul>v1</ul>\n")
            ->write("{$menu}/view/base/templates/price.phtml", "<span>v1</span>\n")
            ->write("{$menu}/view/frontend/templates/unused.phtml", "<p>v1</p>\n")
            ->write("{$menu}/view/frontend/templates/banner.phtml", "<div>v1</div>\n")
            ->write("{$menu}/view/frontend/templates/nav-default.phtml", "<ul>v1</ul>\n")
            ->write("{$menu}/view/frontend/templates/widget.phtml", "<aside>v1</aside>\n")
            ->write("{$theme}/Acme_Menu/templates/banner.phtml", "<div class=\"shop\">v1</div>\n")
            ->write("{$shop}/view/frontend/templates/own.phtml", "<div>v1</div>\n")
            ->write("{$theme}/Acme_Menu/templates/menu.phtml", "<nav class=\"shop\">v1</nav>\n")
            ->write('app/code/Acme/Off/view/frontend/templates/menu.phtml', "<nav>v1</nav>\n")
            ->write("{$shop}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_ShopMenu'))
            ->write("{$shop}/etc/module.xml", AcmeGreetingFixture::module('Acme_ShopMenu', ['Acme_Menu']))
            ->write("{$shop}/etc/frontend/di.xml", "<?xml version=\"1.0\"?>\n<config>\n    <preference for=\"Acme\\Menu\\Block\\Promo\" type=\"Acme\\ShopMenu\\Block\\Promo\"/>\n</config>\n")
            ->write("{$shop}/Block/Menu.php", $class('Acme\ShopMenu\Block', 'Menu', '\Acme\Menu\Block\Menu'))
            ->write("{$shop}/Block/Banner.php", $class('Acme\ShopMenu\Block', 'Banner', '\Acme\Menu\Block\Banner'))
            ->write("{$shop}/Block/OwnBanner.php", $class('Acme\ShopMenu\Block', 'OwnBanner', '\Acme\Menu\Block\Banner', "    protected \$_template = 'Acme_ShopMenu::own.phtml';\n"))
            ->write("{$shop}/Block/Promo.php", $class('Acme\ShopMenu\Block', 'Promo', '\Acme\Menu\Block\Promo', $returns))
            ->write('app/code/Acme/Off/registration.php', AcmeGreetingFixture::registration('MODULE', 'Acme_Off'))
            ->write('app/code/Acme/Off/etc/module.xml', AcmeGreetingFixture::module('Acme_Off'))
            ->write('app/code/Acme/Off/view/frontend/layout/default.xml', $layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\Banner\" name=\"off.banner\"/>\n    </body>\n"))
            ->write("{$theme}/registration.php", AcmeGreetingFixture::registration('THEME', 'frontend/Acme/shop'))
            ->write("{$theme}/Acme_Menu/layout/default.xml", $layout("    <referenceContainer name=\"header\">\n        <block class=\"Acme\\ShopMenu\\Block\\Menu\" name=\"acme.menu\" template=\"Acme_ShopMenu::menu.phtml\"/>\n    </referenceContainer>\n"))
            ->write('app/design/frontend/Acme/outlet/registration.php', AcmeGreetingFixture::registration('THEME', 'frontend/Acme/outlet'))
            ->write('app/design/frontend/Acme/outlet/Acme_Menu/layout/default.xml', $layout("    <referenceContainer name=\"header\">\n        <block class=\"Acme\\ShopMenu\\Block\\Menu\" name=\"acme.menu\"/>\n    </referenceContainer>\n"))
            ->write("{$theme}/Acme_Off/layout/default.xml", $layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\Banner\" name=\"off.theme\"/>\n    </body>\n"));
        $repo->commit('v1');
        $repo->tag('v1');

        return $repo;
    }
}
