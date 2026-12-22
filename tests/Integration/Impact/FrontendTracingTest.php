<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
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

    public function testScriptsADataMageInitWithPhpOrABlockClassNamesReachTheirPage(): void
    {
        $repo = FrontendFixture::create();
        $repo->write(self::MENU . '/Block/Look.php', <<<'PHP'
            <?php

            namespace Acme\Menu\Block;

            class Look extends \Magento\Framework\View\Element\Template
            {
                public function getJsLayout(): string
                {
                    return json_encode(['components' => ['look' => ['component' => 'Acme_Menu/js/view/look', 'config' => ['template' => 'Acme_Menu/look']]]]);
                }
            }

            PHP)
            ->write(self::MENU . '/view/frontend/layout/acme_look_view.xml', FrontendFixture::layout("    <body>\n        <block class=\"Acme\\Menu\\Block\\Look\" name=\"look\" template=\"Acme_Menu::look.phtml\"/>\n    </body>\n"))
            ->write(self::MENU . '/view/frontend/templates/look.phtml', "<ul data-mage-init='{\"Acme_Menu/js/load-more\": {\"pageSize\": <?= (int) \$pageSize ?>}}'></ul>\n")
            ->write(self::MENU . '/view/frontend/web/js/load-more.js', "define(['Acme_Menu/js/tracker'], function (tracker) {\n    return tracker;\n});\n")
            ->write(self::MENU . '/view/frontend/web/js/tracker.js', "define([], function () {\n    return 'v1';\n});\n")
            ->write(self::MENU . '/view/frontend/web/js/view/look.js', "define(['uiComponent'], function (Component) {\n    return Component.extend({v: 'v1'});\n});\n")
            ->write(self::MENU . '/view/frontend/web/template/look.html', "<div>v1</div>\n");
        $base = $repo->commit('look page');
        foreach (['web/js/tracker.js', 'web/js/view/look.js', 'web/template/look.html'] as $file) {
            $repo->write(self::MENU . '/view/frontend/' . $file, str_replace('v1', 'v2', $repo->read(self::MENU . '/view/frontend/' . $file)));
        }
        $head = $repo->commit('look scripts');

        $doc = self::analyze($repo, $base, $head);

        self::assertSame('complete', $doc['status'], 'no untraced_view_file');
        self::assertSame(['ep:layout:frontend:acme_look_view'], array_column($doc['entry_points'], 'id'));
        $page = $doc['entry_points'][0];
        self::assertSame([
            'entry_point ep:layout:frontend:acme_look_view → layout handle acme_look_view',
            'layout_file layout handle acme_look_view → app/code/Acme/Menu/view/frontend/layout/acme_look_view.xml proven (module Acme_Menu layout file of handle acme_look_view)',
            'template app/code/Acme/Menu/view/frontend/layout/acme_look_view.xml → app/code/Acme/Menu/view/frontend/templates/look.phtml proven (block "look" template Acme_Menu::look.phtml)',
            'js_component app/code/Acme/Menu/view/frontend/templates/look.phtml → app/code/Acme/Menu/view/frontend/web/js/load-more.js proven (template data-mage-init Acme_Menu/js/load-more)',
            'js_dependency app/code/Acme/Menu/view/frontend/web/js/load-more.js → app/code/Acme/Menu/view/frontend/web/js/tracker.js proven (script requires Acme_Menu/js/tracker)',
        ], self::steps($page, 'file:' . self::MENU . '/view/frontend/web/js/tracker.js@head'));
        self::assertSame([
            'entry_point ep:layout:frontend:acme_look_view → Acme\Menu\Block\Look',
            'js_component Acme\Menu\Block\Look → app/code/Acme/Menu/view/frontend/web/js/view/look.js inferred (class Acme\Menu\Block\Look names component Acme_Menu/js/view/look)',
        ], self::steps($page, 'file:' . self::MENU . '/view/frontend/web/js/view/look.js@head'));
        self::assertSame([
            'entry_point ep:layout:frontend:acme_look_view → Acme\Menu\Block\Look',
            'ko_template Acme\Menu\Block\Look → app/code/Acme/Menu/view/frontend/web/template/look.html inferred (class Acme\Menu\Block\Look names Knockout template Acme_Menu/look)',
        ], self::steps($page, 'file:' . self::MENU . '/view/frontend/web/template/look.html@head'));
    }

    public function testTheScriptsOfTheProjectsOwnPackageAndTheirThemeOverridesReachTheirPage(): void
    {
        $looks = 'vendor/acme/module-looks';
        $override = FrontendFixture::THEME . '/Acme_Looks/web/js/view/look.js';
        $repo = FrontendFixture::create();
        $repo->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Menu' => 1, 'Acme_Products' => 1, 'Acme_Looks' => 1]];\n")
            ->write('vendor/autoload.php', "<?php\n")
            ->write("{$looks}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Looks'))
            ->write("{$looks}/etc/module.xml", AcmeGreetingFixture::module('Acme_Looks'))
            ->write("{$looks}/Block/Look.php", "<?php\n\nnamespace Acme\\Looks\\Block;\n\nclass Look extends \\Magento\\Framework\\View\\Element\\Template\n{\n    public function getJsLayout(): string\n    {\n        return json_encode(['components' => ['look' => ['component' => 'Acme_Looks/js/view/look']]]);\n    }\n}\n")
            ->write("{$looks}/view/frontend/layout/acme_look_view.xml", FrontendFixture::layout("    <body>\n        <block class=\"Acme\\Looks\\Block\\Look\" name=\"look\" template=\"Acme_Looks::look.phtml\"/>\n    </body>\n"))
            ->write("{$looks}/view/frontend/templates/look.phtml", "<ul data-mage-init='{\"Acme_Looks/js/load-more\": {}}'></ul>\n")
            ->write("{$looks}/view/frontend/web/js/load-more.js", "define(['Acme_Looks/js/tracker'], function (tracker) {\n    return tracker;\n});\n")
            ->write("{$looks}/view/frontend/web/js/tracker.js", "define([], function () {\n    return 'v1';\n});\n")
            ->write("{$looks}/view/frontend/web/js/view/look.js", "define(['uiComponent'], function (Component) {\n    return Component.extend({});\n});\n")
            ->write($override, "define(['uiComponent'], function (Component) {\n    return Component.extend({v: 'v1'});\n});\n");
        $base = $repo->commit('looks package');
        foreach (["{$looks}/view/frontend/web/js/tracker.js", $override] as $file) {
            $repo->write($file, str_replace('v1', 'v2', $repo->read($file)));
        }
        $head = $repo->commit('looks scripts');

        $listedOnly = self::analyze($repo, $base, $head);
        self::assertSame([$override, $looks . '/view/frontend/web/js/tracker.js'], array_column(array_filter($listedOnly['partial_reasons'], static fn(array $r): bool => 'untraced_view_file' === $r['code']), 'path'), 'other vendor scripts are listed, not read');

        $doc = self::analyze($repo, $base, $head, ['acme/*']);

        self::assertSame('complete', $doc['status'], 'no untraced_view_file');
        self::assertSame(['ep:layout:frontend:acme_look_view'], array_column($doc['entry_points'], 'id'));
        $page = $doc['entry_points'][0];
        self::assertSame(
            'js_dependency vendor/acme/module-looks/view/frontend/web/js/load-more.js → vendor/acme/module-looks/view/frontend/web/js/tracker.js proven (script requires Acme_Looks/js/tracker)',
            \array_slice(self::steps($page, 'file:' . $looks . '/view/frontend/web/js/tracker.js@head'), -1)[0],
        );
        self::assertSame([
            'entry_point ep:layout:frontend:acme_look_view → Acme\Looks\Block\Look',
            'js_component Acme\Looks\Block\Look → app/design/frontend/Acme/shop/Acme_Looks/web/js/view/look.js inferred (class Acme\Looks\Block\Look names component Acme_Looks/js/view/look; theme frontend/Acme/shop overrides it)',
        ], self::steps($page, 'file:' . $override . '@head'));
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

    /** @param list<string> $diffPackages */
    private static function service(TempGitRepo $repo, array $diffPackages = []): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new MagentoAdapter()], $diffPackages));
    }

    /**
     * @param list<string> $diffPackages
     *
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head, array $diffPackages = []): array
    {
        $result = (new ImpactAnalyzer(self::service($repo, $diffPackages)))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0);
        $doc = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($doc));

        return $doc;
    }
}
