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
use QaImpact\Tests\Support\FrontendFixture;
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
    private const string MENU = FrontendFixture::MENU;
    private const string PRODUCTS = FrontendFixture::PRODUCTS;
    private const string THEME = FrontendFixture::THEME;

    public function testAThemeMixinOfAComponentATemplateLoadsByItsAliasReachesEveryPage(): void
    {
        $repo = FrontendFixture::create();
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
        $repo = FrontendFixture::create();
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
        $repo = FrontendFixture::create();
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
        $repo = FrontendFixture::create();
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
        $repo->write(self::PRODUCTS . '/view/frontend/layout/cms_index_index.xml', FrontendFixture::layout("    <body>\n        <block class=\"Acme\\Products\\Block\\ProductsList\" name=\"home.products\"/>\n    </body>\n"));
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
        $repo = FrontendFixture::create();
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
