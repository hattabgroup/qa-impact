<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\LayoutFixture;
use QaImpact\Tests\Support\SchemaAssert;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * Pages reached through layout XML. The fixture mirrors a common storefront change: a theme
 * replaces a module's menu block with a subclass, and the subclass overrides a method the parent
 * calls from `_construct()`.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class LayoutTracingTest extends TestCase
{
    private const string MENU = LayoutFixture::MENU;
    private const string SHOP = LayoutFixture::SHOP;
    private const string THEME = LayoutFixture::THEME;

    public function testLayoutFilesDeclarePagesForTheClassesTheyCreate(): void
    {
        $repo = LayoutFixture::create();
        $service = self::service($repo);
        $snapshot = $service->build($service->resolve('v1'))->snapshot;

        $row = static fn(EntryPoint $ep): string => $ep->id . ' → ' . $ep->target->display . ' | ' . $ep->via . ' | ' . $ep->location->path . ':' . $ep->location->startLine;
        $entryPoints = $service->reader()->entryPoints($snapshot, 'layout');
        $handles = array_values(array_filter($entryPoints, static fn(EntryPoint $ep): bool => str_starts_with($ep->target->key, 'layout:')));
        $rows = array_map($row, array_values(array_filter($entryPoints, static fn(EntryPoint $ep): bool => !str_starts_with($ep->target->key, 'layout:'))));

        self::assertSame([
            'ep:layout:adminhtml:acme_shared → Acme\Menu\Block\Shared | module Acme_Menu block "acme.shared" in acme_shared | app/code/Acme/Menu/view/base/layout/acme_shared.xml:4',
            'ep:layout:frontend:acme_shared → Acme\Menu\Block\Shared | module Acme_Menu block "acme.shared" in acme_shared | app/code/Acme/Menu/view/base/layout/acme_shared.xml:4',
            'ep:layout:frontend:catalog_product_view → Acme\Menu\ViewModel\Price | module Acme_Menu object argument "price" of block "product.price" in catalog_product_view | app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:6',
            'ep:layout:frontend:catalog_product_view → Magento\Framework\View\Element\Template | module Acme_Menu block "product.price" in catalog_product_view | app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:4',
            'ep:layout:frontend:cms_index_index → Acme\Menu\Block\Banner | module Acme_Menu block "home.banner" in cms_index_index | app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:4',
            'ep:layout:frontend:cms_index_index → Acme\Menu\Block\Widget | module Acme_Menu block "home.widget" in cms_index_index | app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:7',
            'ep:layout:frontend:cms_index_index → Acme\ShopMenu\Block\Banner | module Acme_Menu block "shop.banner" in cms_index_index | app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:5',
            'ep:layout:frontend:cms_index_index → Acme\ShopMenu\Block\OwnBanner | module Acme_Menu block "own.banner" in cms_index_index | app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:6',
            'ep:layout:frontend:customer_account → Acme\Menu\Block\AccountNav | module Acme_Menu block "account.nav" in customer_account | app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4',
            'ep:layout:frontend:customer_account_index → Acme\Menu\Block\AccountNav | module Acme_Menu block "account.nav" in customer_account (handle customer_account_index includes customer_account) | app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4',
            'ep:layout:frontend:default → Acme\Menu\Block\Menu | module Acme_Menu block "acme.menu" in default | app/code/Acme/Menu/view/frontend/layout/default.xml:4',
            'ep:layout:frontend:default → Acme\ShopMenu\Block\Menu | theme frontend/Acme/outlet block "acme.menu" in default; also declared by theme frontend/Acme/shop | app/design/frontend/Acme/outlet/Acme_Menu/layout/default.xml:4',
            'ep:layout:frontend:default → Acme\ShopMenu\Block\Promo | module Acme_Menu block "acme.promo" in default; di.xml preference Acme\Menu\Block\Promo → Acme\ShopMenu\Block\Promo (app/code/Acme/ShopMenu/etc/frontend/di.xml:3) | app/code/Acme/Menu/view/frontend/layout/default.xml:5',
        ], $rows, 'the disabled module\'s layout and the theme folder of a disabled module are ignored');

        // One page per handle with a layout file: what a changed layout file or template reaches.
        self::assertSame([
            'ep:layout:adminhtml:acme_shared → layout handle acme_shared | pages with layout handle acme_shared | app/code/Acme/Menu/view/base/layout/acme_shared.xml:1',
            'ep:layout:frontend:acme_shared → layout handle acme_shared | pages with layout handle acme_shared | app/code/Acme/Menu/view/base/layout/acme_shared.xml:1',
            'ep:layout:frontend:catalog_product_view → layout handle catalog_product_view | pages with layout handle catalog_product_view | app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:1',
            'ep:layout:frontend:cms_index_index → layout handle cms_index_index | pages with layout handle cms_index_index | app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:1',
            'ep:layout:frontend:customer_account → layout handle customer_account | pages with layout handle customer_account | app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1',
            'ep:layout:frontend:customer_account_index → layout handle customer_account_index | pages with layout handle customer_account_index | app/code/Acme/Menu/view/frontend/layout/customer_account_index.xml:1',
            'ep:layout:frontend:default → layout handle default | pages with layout handle default | app/code/Acme/Menu/view/frontend/layout/default.xml:1',
        ], array_map($row, $handles), 'named after the module\'s file, not a theme\'s');
    }

    public function testAChangedLayoutFileReachesItsPageAndThePagesIncludingIt(): void
    {
        $repo = LayoutFixture::create();
        // No block class changes: only the layout instruction does.
        $repo->write(self::MENU . '/view/frontend/layout/customer_account.xml', str_replace('<body>', "<body>\n        <referenceBlock name=\"sidebar.compare\" remove=\"true\"/>", $repo->read(self::MENU . '/view/frontend/layout/customer_account.xml')))
            ->write('app/design/frontend/Acme/outlet/Acme_Menu/layout/catalog_product_view.xml', "<?xml version=\"1.0\"?>\n<page>\n    <referenceBlock name=\"product.price\" remove=\"true\"/>\n</page>\n");
        $repo->commit('layout instructions');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame([
            'file:app/code/Acme/Menu/view/frontend/layout/customer_account.xml@head file_changed 4',
            'file:app/design/frontend/Acme/outlet/Acme_Menu/layout/catalog_product_view.xml@head file_added 1',
        ], array_map(static fn(array $s): string => $s['id'] . ' ' . $s['change'] . ' ' . $s['location']['start_line'], $doc['seeds']));
        $hops = array_combine(array_column($doc['entry_points'], 'id'), array_map(self::steps(...), $doc['entry_points']));
        self::assertSame([
            'ep:layout:frontend:catalog_product_view' => [
                'entry_point ep:layout:frontend:catalog_product_view → layout handle catalog_product_view',
                'layout_file layout handle catalog_product_view → app/design/frontend/Acme/outlet/Acme_Menu/layout/catalog_product_view.xml inferred (theme frontend/Acme/outlet layout file of handle catalog_product_view)',
            ],
            'ep:layout:frontend:customer_account' => [
                'entry_point ep:layout:frontend:customer_account → layout handle customer_account',
                'layout_file layout handle customer_account → app/code/Acme/Menu/view/frontend/layout/customer_account.xml proven (module Acme_Menu layout file of handle customer_account)',
            ],
            'ep:layout:frontend:customer_account_index' => [
                'entry_point ep:layout:frontend:customer_account_index → layout handle customer_account_index',
                'layout_update layout handle customer_account_index → layout handle customer_account proven (handle customer_account_index includes customer_account)',
                'layout_file layout handle customer_account → app/code/Acme/Menu/view/frontend/layout/customer_account.xml proven (module Acme_Menu layout file of handle customer_account)',
            ],
        ], $hops);
        self::assertSame([2, 2, 3], array_column($doc['entry_points'], 'hops'));
    }

    public function testAChangedUiComponentReachesThePagesWhoseLayoutLoadsIt(): void
    {
        $repo = LayoutFixture::create();
        $listing = self::MENU . '/view/adminhtml/ui_component/acme_menu_item_listing.xml';
        $orphan = self::MENU . '/view/adminhtml/ui_component/acme_menu_orphan_form.xml';
        $repo->write(self::MENU . '/view/adminhtml/layout/acme_menu_item_index.xml', "<?xml version=\"1.0\"?>\n<page>\n    <body>\n        <referenceContainer name=\"content\">\n            <uiComponent name=\"acme_menu_item_listing\"/>\n        </referenceContainer>\n    </body>\n</page>\n")
            ->write($listing, "<?xml version=\"1.0\"?>\n<listing>\n    <columns name=\"columns\"/>\n</listing>\n")
            ->write($orphan, "<?xml version=\"1.0\"?>\n<form/>\n");
        $base = $repo->commit('admin listing');
        $head = $repo->write($listing, str_replace('<columns name="columns"/>', '<columns name="columns"><column name="title"/></columns>', $repo->read($listing)))
            ->write($orphan, "<?xml version=\"1.0\"?>\n<form><fieldset name=\"general\"/></form>\n")
            ->commit('a column');

        $doc = self::analyze($repo, $base, $head);

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        $hops = array_combine(array_column($doc['entry_points'], 'id'), array_map(self::steps(...), $doc['entry_points']));
        self::assertSame([
            'ep:layout:adminhtml:acme_menu_item_index' => [
                'entry_point ep:layout:adminhtml:acme_menu_item_index → layout handle acme_menu_item_index',
                'layout_file layout handle acme_menu_item_index → app/code/Acme/Menu/view/adminhtml/layout/acme_menu_item_index.xml proven (module Acme_Menu layout file of handle acme_menu_item_index)',
                'ui_component app/code/Acme/Menu/view/adminhtml/layout/acme_menu_item_index.xml → ' . $listing . ' proven (uiComponent "acme_menu_item_listing")',
            ],
        ], $hops);
        self::assertSame([[
            'untraced_view_file',
            $orphan,
            'Changed view file reaches no entry point: no layout file the index knows loads this UI component (<uiComponent name="acme_menu_orphan_form"/>); one loaded by another UI component or by PHP is not traced. Find the pages or admin screens that show it and test them by hand.',
        ]], array_map(static fn(array $r): array => [$r['code'], $r['path'], $r['message']], $doc['partial_reasons']), 'only the component no layout loads stays untraced');
    }

    public function testADataProviderReachesThePagesThatLoadItsUiComponent(): void
    {
        $repo = LayoutFixture::create();
        $provider = self::MENU . '/Ui/ItemDataProvider.php';
        $repo->write(self::MENU . '/view/adminhtml/layout/acme_menu_item_edit.xml', "<?xml version=\"1.0\"?>\n<page>\n    <body>\n        <referenceContainer name=\"content\">\n            <uiComponent name=\"acme_menu_item_form\"/>\n        </referenceContainer>\n    </body>\n</page>\n")
            ->write(self::MENU . '/view/adminhtml/ui_component/acme_menu_item_form.xml', "<?xml version=\"1.0\"?>\n<form>\n    <dataSource name=\"acme_menu_item_form_data_source\">\n        <dataProvider class=\"Acme\\Menu\\Ui\\ItemDataProvider\" name=\"acme_menu_item_form_data_source\"/>\n    </dataSource>\n</form>\n")
            ->write($provider, "<?php\nnamespace Acme\\Menu\\Ui;\n\nclass ItemDataProvider\n{\n    public function getData(): array\n    {\n        return [];\n    }\n}\n");
        $base = $repo->commit('item form');
        $head = $repo->write($provider, str_replace('return [];', "return ['title' => ''];", $repo->read($provider)))->commit('a title');

        $doc = self::analyze($repo, $base, $head);

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        $hops = array_combine(array_column($doc['entry_points'], 'id'), array_map(self::steps(...), $doc['entry_points']));
        self::assertSame([
            'ep:layout:adminhtml:acme_menu_item_edit' => [
                'entry_point ep:layout:adminhtml:acme_menu_item_edit → layout handle acme_menu_item_edit',
                'layout_file layout handle acme_menu_item_edit → app/code/Acme/Menu/view/adminhtml/layout/acme_menu_item_edit.xml proven (module Acme_Menu layout file of handle acme_menu_item_edit)',
                'ui_component app/code/Acme/Menu/view/adminhtml/layout/acme_menu_item_edit.xml → app/code/Acme/Menu/view/adminhtml/ui_component/acme_menu_item_form.xml proven (uiComponent "acme_menu_item_form")',
                'ui_data_provider app/code/Acme/Menu/view/adminhtml/ui_component/acme_menu_item_form.xml → Acme\Menu\Ui\ItemDataProvider::getData() proven (UI component acme_menu_item_form: dataProvider class Acme\Menu\Ui\ItemDataProvider)',
            ],
        ], $hops);
        self::assertSame('complete', $doc['status']);
    }

    public function testADeletedLayoutFileIsTracedInTheBaseRevision(): void
    {
        $repo = LayoutFixture::create();
        $repo->delete(self::MENU . '/view/frontend/layout/cms_index_index.xml');
        $repo->commit('no home banner');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame([
            'ep:ep:layout:frontend:cms_index_index@base entry_point_removed', // the banner block's page, not the handle's
            'file:app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml@base file_removed',
        ], array_map(static fn(array $s): string => $s['id'] . ' ' . $s['change'], $doc['seeds']));
        self::assertSame(['ep:layout:frontend:cms_index_index'], array_column($doc['entry_points'], 'id'));
        self::assertSame(['base'], $doc['entry_points'][0]['sides']);
    }

    public function testAChangedTemplateReachesThePagesWhoseLayoutRendersIt(): void
    {
        $repo = LayoutFixture::create();
        foreach ([
            self::THEME . '/Acme_Menu/templates/menu.phtml',          // theme override of Acme_Menu::menu.phtml (module default.xml)
            self::MENU . '/view/frontend/templates/account/nav.phtml', // template="account/nav.phtml" of an Acme\Menu block
            self::MENU . '/view/base/templates/price.phtml',          // <argument name="template"> (base templates serve frontend)
            self::MENU . '/view/frontend/templates/unused.phtml',     // no layout renders it
            'app/code/Acme/Off/view/frontend/templates/menu.phtml',   // a disabled module's copy
        ] as $template) {
            $repo->write($template, str_replace('v1', 'v2', $repo->read($template)));
        }
        $repo->commit('templates');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame([
            'file:app/code/Acme/Menu/view/base/templates/price.phtml@head',
            'file:app/code/Acme/Menu/view/frontend/templates/account/nav.phtml@head',
            'file:app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml@head',
        ], array_column($doc['seeds'], 'id'), 'templates no layout file renders are not traced');
        self::assertSame([
            'ep:layout:frontend:catalog_product_view',
            'ep:layout:frontend:customer_account',
            'ep:layout:frontend:customer_account_index',
            'ep:layout:frontend:default',
        ], array_column($doc['entry_points'], 'id'));
        $default = $doc['entry_points'][3]['paths'][0];
        self::assertSame('inferred', $default['strength'], 'a theme override applies when the theme is in use');
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'layout_file layout handle default → app/code/Acme/Menu/view/frontend/layout/default.xml proven (module Acme_Menu layout file of handle default)',
            'template app/code/Acme/Menu/view/frontend/layout/default.xml → app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml inferred (block "acme.menu" template Acme_Menu::menu.phtml; theme frontend/Acme/shop overrides it)',
        ], self::steps($doc['entry_points'][3]));
        self::assertSame(
            'template app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml → app/code/Acme/Menu/view/base/templates/price.phtml proven (template argument of block "product.price" Acme_Menu::price.phtml)',
            self::steps($doc['entry_points'][0])[2],
        );
        self::assertSame(
            'template app/code/Acme/Menu/view/frontend/layout/customer_account.xml → app/code/Acme/Menu/view/frontend/templates/account/nav.phtml proven (block "account.nav" template Acme_Menu::account/nav.phtml)',
            self::steps($doc['entry_points'][1])[2],
        );
        self::assertSame([3, 3, 4, 3], array_column($doc['entry_points'], 'hops'));
        $modules = array_column($doc['affected_modules'], 'reasons', 'name');
        self::assertSame(['module_level_file'], $modules['Acme_Off'] ?? null);
        // A changed template that reaches no page must not read as "nothing to test".
        self::assertSame('partial', $doc['status']);
        self::assertSame([
            'app/code/Acme/Menu/view/frontend/templates/unused.phtml: no layout file, block class or other template the index knows renders this template',
            'app/code/Acme/Off/view/frontend/templates/menu.phtml: it belongs to Acme_Off, which is not enabled or not in use',
        ], array_map(static fn(array $r): string => $r['path'] . ': ' . substr($r['message'], \strlen('Changed view file reaches no entry point: '), -\strlen('. Find the pages or admin screens that show it and test them by hand.')), $doc['partial_reasons']));
    }

    public function testAThemeBlockOverrideReachesThePagesOfItsHandle(): void
    {
        $repo = LayoutFixture::create();
        // The change: the theme's subclass overrides the cache key the parent computes in _construct().
        $repo->write(self::SHOP . '/Block/Menu.php', <<<'PHP'
            <?php

            namespace Acme\ShopMenu\Block;

            class Menu extends \Acme\Menu\Block\Menu
            {
                public function getMenuCacheKey()
                {
                    return substr(parent::getMenuCacheKey(), 0, 100);
                }
            }

            PHP);
        $repo->commit('short cache key');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame(['ep:layout:frontend:default'], array_column($doc['entry_points'], 'id'), 'not the home page banner, another Template subclass');
        // The changed method belongs to the class the theme's layout creates: the page runs it.
        $path = $doc['entry_points'][0]['paths'][0];
        self::assertSame('inferred', $path['strength']);
        self::assertSame([[
            'from' => 'ep:layout:frontend:default',
            'to' => 'Acme\ShopMenu\Block\Menu::getMenuCacheKey()',
            'kind' => 'entry_point',
            'via' => 'theme frontend/Acme/outlet block "acme.menu" in default; also declared by theme frontend/Acme/shop',
            'path' => 'app/design/frontend/Acme/outlet/Acme_Menu/layout/default.xml',
            'line' => 4,
        ]], array_map(static fn(array $s): array => array_intersect_key($s, array_flip(['from', 'to', 'kind', 'via', 'path', 'line'])), $path['steps']));
    }

    public function testIncludedHandlesViewModelsAndPreferencesAreReached(): void
    {
        $repo = LayoutFixture::create();
        foreach ([self::MENU . '/Block/AccountNav.php', self::MENU . '/ViewModel/Price.php', self::SHOP . '/Block/Promo.php', self::MENU . '/Block/Shared.php'] as $file) {
            $repo->write($file, str_replace("return 'v1';", "return 'v2';", $repo->read($file)));
        }
        $repo->commit('four classes');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        self::assertSame([
            'ep:layout:adminhtml:acme_shared',
            'ep:layout:frontend:acme_shared',
            'ep:layout:frontend:catalog_product_view',
            'ep:layout:frontend:customer_account',
            'ep:layout:frontend:customer_account_index',
            'ep:layout:frontend:default',
        ], array_column($doc['entry_points'], 'id'));
    }

    public function testACatalogScenarioSelectsAPageByLayoutHandle(): void
    {
        $repo = LayoutFixture::create();
        $repo->write(self::MENU . '/ViewModel/Price.php', str_replace("return 'v1';", "return 'v2';", $repo->read(self::MENU . '/ViewModel/Price.php')));
        $repo->commit('price');
        $repo->tag('v2');
        $catalog = TempDirectory::create() . '/qa.yml';
        file_put_contents($catalog, <<<'YAML'
            version: 1
            scenarios:
              - id: PDP-001
                title: Product page shows the price
                priority: high
                entry_points:
                  - layout: "frontend:catalog_product_view"
                steps: ["Open a product page"]
                expected:
                  - outcome: "The price is shown"
                    source: { type: qa-lead, ref: "pilot" }

            YAML);

        $doc = self::analyze($repo, 'v1', 'v2', (new \QaImpact\Scenario\CatalogLoader(\dirname($catalog)))->load([$catalog]));

        self::assertSame(['scn:PDP-001'], array_column($doc['scenarios'], 'id'));
        self::assertSame([], $doc['uncovered_entry_points']);
    }

    public function testTemplatesSetInPhpAreLinkedToTheBlocksThatRenderThem(): void
    {
        $repo = LayoutFixture::create();
        $service = self::service($repo);
        $snapshot = $service->build($service->resolve('v1'))->snapshot;

        $rows = array_map(
            static fn(\QaImpact\Index\IndexedEdge $e): string => \sprintf('%s %s → %s [%s] %s (%s) %s:%d', $e->kind, $e->source->display, $e->target->display, $e->area, $e->strength->value, $e->via, $e->location->path, $e->location->startLine),
            array_values(array_filter($service->reader()->derivedEdges($snapshot, ['template', 'block_template']), static fn(\QaImpact\Index\IndexedEdge $e): bool => !str_starts_with($e->source->key, 'file:') || 'block_template' === $e->kind)),
        );

        self::assertSame([
            'block_template app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml → Acme\Menu\Block\Banner::$_template [frontend] inferred (block "home.banner" of class Acme\Menu\Block\Banner sets no template: its class\'s $_template applies) app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:4',
            'block_template app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml → Acme\ShopMenu\Block\Banner::$_template [frontend] inferred (block "shop.banner" of class Acme\ShopMenu\Block\Banner sets no template: its class\'s $_template applies) app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:5',
            'block_template app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml → Acme\ShopMenu\Block\OwnBanner::$_template [frontend] inferred (block "own.banner" of class Acme\ShopMenu\Block\OwnBanner sets no template: its class\'s $_template applies) app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:6',
            'template Acme\Menu\Block\AccountNav::$_template → app/code/Acme/Menu/view/frontend/templates/nav-default.phtml [frontend] proven ($_template = \'Acme_Menu::nav-default.phtml\' in Acme\Menu\Block\AccountNav) app/code/Acme/Menu/Block/AccountNav.php:7',
            'template Acme\Menu\Block\Banner::$_template → app/code/Acme/Menu/view/frontend/templates/banner.phtml [frontend] proven ($_template = \'Acme_Menu::banner.phtml\' in Acme\Menu\Block\Banner) app/code/Acme/Menu/Block/Banner.php:7',
            'template Acme\Menu\Block\Banner::$_template → app/design/frontend/Acme/shop/Acme_Menu/templates/banner.phtml [frontend] inferred ($_template = \'Acme_Menu::banner.phtml\' in Acme\Menu\Block\Banner; theme frontend/Acme/shop overrides it) app/code/Acme/Menu/Block/Banner.php:7',
            'template Acme\Menu\Block\Widget::_prepareLayout() → app/code/Acme/Menu/view/frontend/templates/widget.phtml [frontend] proven ($this->setTemplate(\'widget.phtml\') in Acme\Menu\Block\Widget::_prepareLayout()) app/code/Acme/Menu/Block/Widget.php:9',
            'template Acme\ShopMenu\Block\Banner::$_template → app/code/Acme/Menu/view/frontend/templates/banner.phtml [frontend] proven ($_template = \'Acme_Menu::banner.phtml\' in Acme\Menu\Block\Banner; Acme\ShopMenu\Block\Banner inherits it) app/code/Acme/Menu/Block/Banner.php:7',
            'template Acme\ShopMenu\Block\Banner::$_template → app/design/frontend/Acme/shop/Acme_Menu/templates/banner.phtml [frontend] inferred ($_template = \'Acme_Menu::banner.phtml\' in Acme\Menu\Block\Banner; Acme\ShopMenu\Block\Banner inherits it; theme frontend/Acme/shop overrides it) app/code/Acme/Menu/Block/Banner.php:7',
            'template Acme\ShopMenu\Block\OwnBanner::$_template → app/code/Acme/ShopMenu/view/frontend/templates/own.phtml [frontend] proven ($_template = \'Acme_ShopMenu::own.phtml\' in Acme\ShopMenu\Block\OwnBanner) app/code/Acme/ShopMenu/Block/OwnBanner.php:7',
        ], $rows, 'customer_account.xml sets its block\'s template, so AccountNav\'s default is linked to no page; OwnBanner declares its own');
    }

    public function testAChangedTemplateSetInPhpReachesThePagesOfItsBlocks(): void
    {
        $repo = LayoutFixture::create();
        foreach ([self::MENU . '/view/frontend/templates/widget.phtml', self::MENU . '/view/frontend/templates/nav-default.phtml', self::SHOP . '/view/frontend/templates/own.phtml'] as $template) {
            $repo->write($template, str_replace('v1', 'v2', $repo->read($template)));
        }
        $repo->commit('templates');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'v1', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        // nav-default.phtml is a seed (a class declares it) but reaches no page: the only layout of AccountNav sets another template.
        self::assertCount(3, $doc['seeds']);
        self::assertSame(['ep:layout:frontend:cms_index_index'], array_column($doc['entry_points'], 'id'));
        $paths = array_column($doc['entry_points'][0]['paths'], null, 'seed');
        self::assertSame([
            'entry_point ep:layout:frontend:cms_index_index → layout handle cms_index_index',
            'layout_file layout handle cms_index_index → app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml proven (module Acme_Menu layout file of handle cms_index_index)',
            'block_template app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml → Acme\ShopMenu\Block\OwnBanner::$_template inferred (block "own.banner" of class Acme\ShopMenu\Block\OwnBanner sets no template: its class\'s $_template applies)',
            'template Acme\ShopMenu\Block\OwnBanner::$_template → app/code/Acme/ShopMenu/view/frontend/templates/own.phtml proven ($_template = \'Acme_ShopMenu::own.phtml\' in Acme\ShopMenu\Block\OwnBanner)',
        ], self::steps(['paths' => [$paths['file:app/code/Acme/ShopMenu/view/frontend/templates/own.phtml@head']]]));
        self::assertSame([
            'entry_point ep:layout:frontend:cms_index_index → Acme\Menu\Block\Widget::_prepareLayout()',
            'template Acme\Menu\Block\Widget::_prepareLayout() → app/code/Acme/Menu/view/frontend/templates/widget.phtml proven ($this->setTemplate(\'widget.phtml\') in Acme\Menu\Block\Widget::_prepareLayout())',
        ], self::steps(['paths' => [$paths['file:app/code/Acme/Menu/view/frontend/templates/widget.phtml@head']]]));
    }

    public function testATemplateThatCreatesABlockReachesThePagesThatRenderIt(): void
    {
        $repo = LayoutFixture::create();
        $menu = self::MENU;
        $repo->write("{$menu}/Block/Widget/Dob.php", <<<'PHP'
            <?php

            namespace Acme\Menu\Block\Widget;

            class Dob extends \Magento\Framework\View\Element\Template
            {
                protected function _construct()
                {
                    parent::_construct();
                    $this->setTemplate('Acme_Menu::widget/dob.phtml');
                }
            }

            PHP)
            ->write("{$menu}/view/frontend/templates/widget/dob.phtml", "<input>v1</input>\n")
            ->write("{$menu}/view/frontend/templates/widget/note.phtml", "<p>v1</p>\n")
            ->write("{$menu}/view/frontend/web/css/source/_module.less", ".menu { color: red; }\n")
            ->write(self::THEME . '/i18n/en_US.csv', "\"Menu\",\"red\"\n")
            // customer_account renders account/nav.phtml, which creates the widget.
            ->write("{$menu}/view/frontend/templates/account/nav.phtml", "<ul>v1</ul>\n<?= \$block->getLayout()->createBlock(\\Acme\\Menu\\Block\\Widget\\Dob::class)->toHtml() ?>\n")
            // Every page renders the theme's menu.phtml, which creates a plain block with its own template.
            ->write(self::THEME . '/Acme_Menu/templates/menu.phtml', "<nav class=\"shop\">v1</nav>\n<?= \$block->getLayout()->createBlock(\\Magento\\Framework\\View\\Element\\Template::class)\n    ->setTemplate('Acme_Menu::widget/note.phtml')->toHtml() ?>\n")
            // The home page renders banner.phtml, which creates the widget's parent class: never the widget's template.
            ->write("{$menu}/view/frontend/templates/banner.phtml", "<div>v1</div>\n<?= \$block->getLayout()->createBlock(\\Magento\\Framework\\View\\Element\\Template::class)->toHtml() ?>\n");
        $repo->commit('widgets');
        $repo->tag('widgets');
        foreach (["{$menu}/view/frontend/templates/widget/dob.phtml", "{$menu}/view/frontend/templates/widget/note.phtml", "{$menu}/view/frontend/web/css/source/_module.less", self::THEME . '/i18n/en_US.csv'] as $file) {
            $repo->write($file, str_replace(['v1', 'red'], ['v2', 'blue'], $repo->read($file)));
        }
        $repo->commit('change the widgets');
        $repo->tag('v2');

        $doc = self::analyze($repo, 'widgets', 'v2');

        SchemaAssert::valid(SchemaAssert::RESULT, (string) json_encode($doc));
        self::assertSame([
            'ep:layout:frontend:customer_account',
            'ep:layout:frontend:customer_account_index',
            'ep:layout:frontend:default',
        ], array_column($doc['entry_points'], 'id'), 'not cms_index_index: banner.phtml creates a plain Template, which does not run the widget\'s _construct()');
        self::assertSame([
            'entry_point ep:layout:frontend:customer_account → layout handle customer_account',
            'layout_file layout handle customer_account → app/code/Acme/Menu/view/frontend/layout/customer_account.xml proven (module Acme_Menu layout file of handle customer_account)',
            'template app/code/Acme/Menu/view/frontend/layout/customer_account.xml → app/code/Acme/Menu/view/frontend/templates/account/nav.phtml proven (block "account.nav" template Acme_Menu::account/nav.phtml)',
            'creates_block app/code/Acme/Menu/view/frontend/templates/account/nav.phtml → Acme\Menu\Block\Widget\Dob::_construct() inferred (the template creates a Acme\Menu\Block\Widget\Dob block)',
            'template Acme\Menu\Block\Widget\Dob::_construct() → app/code/Acme/Menu/view/frontend/templates/widget/dob.phtml proven ($this->setTemplate(\'Acme_Menu::widget/dob.phtml\') in Acme\Menu\Block\Widget\Dob::_construct())',
        ], self::steps($doc['entry_points'][0]));
        $note = 'file:' . self::MENU . '/view/frontend/templates/widget/note.phtml@head';
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'layout_file layout handle default → app/code/Acme/Menu/view/frontend/layout/default.xml proven (module Acme_Menu layout file of handle default)',
            'template app/code/Acme/Menu/view/frontend/layout/default.xml → app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml inferred (block "acme.menu" template Acme_Menu::menu.phtml; theme frontend/Acme/shop overrides it)',
            'template app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml → app/code/Acme/Menu/view/frontend/templates/widget/note.phtml proven (the template creates a Magento\Framework\View\Element\Template block with template Acme_Menu::widget/note.phtml)',
        ], self::steps($doc['entry_points'][2], $note));
        $notePath = array_values(array_filter($doc['entry_points'][2]['paths'], static fn(array $p): bool => $note === $p['seed']))[0];
        self::assertSame(2, $notePath['steps'][3]['line'], 'the line of createBlock');
        // Module styles are compiled into the theme's styles, which every page loads.
        self::assertSame([
            'entry_point ep:layout:frontend:default → layout handle default',
            'theme_style layout handle default → app/code/Acme/Menu/view/frontend/web/css/source/_module.less inferred (module styles compiled into styles-m.css/styles-l.css of every frontend theme, which every page loads)',
        ], self::steps($doc['entry_points'][2], 'file:' . self::MENU . '/view/frontend/web/css/source/_module.less@head'));

        // Traced templates and styles are not partial, nor is the theme's translation file.
        self::assertSame('complete', $doc['status']);
        self::assertSame([], $doc['partial_reasons']);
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

    private static function service(TempGitRepo $repo): IndexService
    {

        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head, ?\QaImpact\Scenario\Catalog $catalog = null): array
    {
        $result = (new ImpactAnalyzer(self::service($repo)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0, catalog: $catalog);
        $doc = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($doc));

        return $doc;
    }
}
