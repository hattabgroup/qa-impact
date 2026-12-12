<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Parity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\Application;
use QaImpact\Config\ConfigLoader;
use QaImpact\Index\CanonicalDump;
use QaImpact\Index\IndexService;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\AcmePricingFixture;
use QaImpact\Tests\Support\AcmeShopFixture;
use QaImpact\Tests\Support\FrontendFixture;
use QaImpact\Tests\Support\LayoutFixture;
use QaImpact\Tests\Support\ShapesFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use QaImpact\Tests\Unit\Scenario\CatalogLoaderTest;
use Symfony\Component\Process\Process;

/**
 * Magento output stays byte-identical while the core becomes adapter-neutral (v0.2, stage L1).
 *
 * Each case builds a Magento fixture, makes one change, and runs `qa-impact analyze` on it as a user
 * would. The JSON result, the Markdown report, the exit code, the index settings hash and the
 * canonical index dump of both revisions must equal the goldens in tests/Fixtures/parity, which were
 * generated with v0.1.4. Only the tool's own version is masked.
 *
 * To regenerate the goldens on purpose, run with QA_IMPACT_UPDATE_PARITY=1 and explain the change
 * in the pull request: a golden change means Magento users see a different report.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class MagentoParityTest extends TestCase
{
    private const string GOLDENS = __DIR__ . '/../../Fixtures/parity';
    private const string TOOL_ROOT = __DIR__ . '/../../..';
    private const string SOURCE_DATE_EPOCH = '1767225600';
    private const string VERSION_MASK = '@QA_IMPACT_VERSION@';

    /**
     * @return iterable<string, array{string}>
     */
    public static function cases(): iterable
    {
        foreach ([
            // The shop fixture (Stages 5-7): REST, SOAP, GraphQL, controllers, cron, consumers, plugins, observers.
            'shop-greeter-body', 'shop-plugin-method', 'shop-vendor-observer', 'shop-graphql-resolver', 'shop-consumer',
            'shop-admin-controller', 'shop-frontend-preference', 'shop-preference-changed', 'shop-webapi-route-changed',
            'shop-cron-removed', 'shop-plugin-disabled', 'shop-observer-removed', 'shop-module-disabled', 'shop-module-enabled',
            'shop-theme-template', 'shop-parse-error', 'shop-file-moved', 'shop-composer-lock', 'shop-with-catalogs',
            'pricing',
            // Precision rules (hierarchy lifts, plugin classes).
            'shapes-square', 'shapes-plugin-property',
            // Layout and templates.
            'layout-handle-changed', 'layout-deleted', 'layout-templates',
            // Front-end files (0.1.2).
            'frontend-mixin', 'frontend-styles', 'frontend-knockout', 'frontend-widget', 'frontend-requirejs',
        ] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testTheMagentoOutputEqualsTheGolden(string $case): void
    {
        [$repo, $base, $head] = self::build($case);
        $actual = self::analyze($repo, $base, $head);

        $dir = self::GOLDENS . '/' . $case;
        if ('1' === getenv('QA_IMPACT_UPDATE_PARITY')) {
            self::writeGolden($dir, $actual);
        }

        foreach (['qa-impact.json', 'qa-impact.md', 'meta.json'] as $file) {
            self::assertFileExists($dir . '/' . $file, 'No golden for ' . $case . '; see the class comment.');
            self::assertSame((string) file_get_contents($dir . '/' . $file), $actual[$file], \sprintf('%s/%s differs from the v0.1.4 golden.', $case, $file));
        }
        foreach ($actual['dumps'] as $commit => $dump) {
            $golden = self::GOLDENS . '/index/' . $commit . '.txt';
            self::assertFileExists($golden, 'No index golden for ' . $commit . ' (' . $case . ').');
            self::assertSame((string) file_get_contents($golden), $dump, \sprintf('The index of %s (%s) differs from the v0.1.4 golden.', $commit, $case));
        }
    }

    /**
     * @return array{TempGitRepo, string, string}
     */
    private static function build(string $case): array
    {
        $greeting = AcmeGreetingFixture::GREETING;
        $cart = AcmeShopFixture::CART;

        return match ($case) {
            'shop-greeter-body' => [AcmeShopFixture::create(), 'v1', 'v2'],
            'shop-plugin-method' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, "{$greeting}/Plugin/LoggingPlugin.php", 'aroundGreet')),
            'shop-vendor-observer' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, AcmeGreetingFixture::AUDIT . '/Observer/LogGreeting.php', 'execute')),
            'shop-graphql-resolver' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, "{$greeting}/Model/Resolver/Greeting.php", 'resolve')),
            'shop-consumer' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, "{$greeting}/Model/SendConsumer.php", 'process')),
            'shop-admin-controller' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, "{$greeting}/Controller/Adminhtml/Message/Index.php", 'execute')),
            'shop-frontend-preference' => self::shop(static fn(TempGitRepo $r) => self::touchMethod($r, AcmeGreetingFixture::FRIENDLY . '/Model/FriendlyGreeter.php', 'greet')),
            'shop-preference-changed' => self::shop(static fn(TempGitRepo $r) => self::edit($r, "{$cart}/etc/di.xml", 'type="Acme\Cart\Model\Adder"', 'type="Acme\Cart\Model\Notifier"')),
            'shop-webapi-route-changed' => self::shop(static fn(TempGitRepo $r) => self::edit($r, "{$cart}/etc/webapi.xml", '/V1/acme/cart/items', '/V1/acme/cart/lines')),
            'shop-cron-removed' => self::shop(static fn(TempGitRepo $r) => $r->delete(AcmeShopFixture::CHECKOUT . '/etc/crontab.xml')),
            'shop-plugin-disabled' => self::shop(static fn(TempGitRepo $r) => self::edit($r, "{$greeting}/etc/di.xml", 'type="Acme\Greeting\Plugin\SenderAuditPlugin"', 'type="Acme\Greeting\Plugin\SenderAuditPlugin" disabled="true"')),
            'shop-observer-removed' => self::shop(static fn(TempGitRepo $r) => $r->delete(AcmeGreetingFixture::AUDIT . '/etc/events.xml')),
            'shop-module-disabled' => self::shop(static fn(TempGitRepo $r) => self::edit($r, 'app/etc/config.php', "'Acme_Reports' => 1", "'Acme_Reports' => 0")),
            'shop-module-enabled' => self::shop(static fn(TempGitRepo $r) => self::edit($r, 'app/etc/config.php', "'Acme_Legacy' => 0", "'Acme_Legacy' => 1")),
            'shop-theme-template' => self::shop(static fn(TempGitRepo $r) => self::append($r, 'app/design/frontend/Acme/default/Magento_Theme/templates/html/header.phtml', "<p>parity</p>\n")),
            'shop-parse-error' => self::shop(static fn(TempGitRepo $r) => $r->write("{$cart}/Model/Notifier.php", "<?php\n\nnamespace Acme\\Cart\\Model;\n\nclass Notifier\n{\n    public function notify(\$greeter): string\n    {\n        return \$greeter->greet(\n    }\n}\n")),
            'shop-file-moved' => self::shop(static fn(TempGitRepo $r) => $r->move("{$cart}/Model/Loop.php", "{$cart}/Model/Cycle.php")),
            'shop-composer-lock' => self::shop(static fn(TempGitRepo $r) => $r->write('composer.lock', "{\"packages\": [{\"name\": \"acme/module-audit\", \"version\": \"1.1.0\"}]}\n")),
            'shop-with-catalogs' => self::shopWithCatalogs(),
            'pricing' => [AcmePricingFixture::create(), 'v1', 'v2'],
            'shapes-square' => self::change(ShapesFixture::create(), static fn(TempGitRepo $r) => self::edit($r, ShapesFixture::MODULE . '/Model/Square.php', ['return 1.0;', '$this->sides = 4;'], ['return 2.0;', '$this->sides = 4 * 1;'])),
            'shapes-plugin-property' => self::change(ShapesFixture::create(), static fn(TempGitRepo $r) => self::edit($r, ShapesFixture::MODULE . '/Plugin/ReportLogger.php', "'report: '", "'Report: '")),
            'layout-handle-changed' => self::change(LayoutFixture::create(), static fn(TempGitRepo $r) => self::edit($r, LayoutFixture::MENU . '/view/frontend/layout/customer_account.xml', '<body>', "<body>\n        <referenceBlock name=\"sidebar.compare\" remove=\"true\"/>")),
            'layout-deleted' => self::change(LayoutFixture::create(), static fn(TempGitRepo $r) => $r->delete(LayoutFixture::MENU . '/view/frontend/layout/cms_index_index.xml')),
            'layout-templates' => self::change(LayoutFixture::create(), static function (TempGitRepo $r): void {
                foreach ([LayoutFixture::THEME . '/Acme_Menu/templates/menu.phtml', LayoutFixture::MENU . '/view/frontend/templates/account/nav.phtml', LayoutFixture::MENU . '/view/base/templates/price.phtml', LayoutFixture::MENU . '/view/frontend/templates/unused.phtml'] as $file) {
                    self::append($r, $file, "<!-- parity -->\n");
                }
            }),
            'frontend-mixin' => self::change(FrontendFixture::create(), static fn(TempGitRepo $r) => self::edit($r, FrontendFixture::THEME . '/Acme_Menu/web/js/menu-mixin.js', 'v1', 'v2')),
            'frontend-styles' => self::change(FrontendFixture::create(), static function (TempGitRepo $r): void {
                foreach ([FrontendFixture::THEME . '/web/css/source/_extend.less', FrontendFixture::MENU . '/view/frontend/web/css/source/_module.less', FrontendFixture::THEME . '/web/css/source/_email-extend.less'] as $file) {
                    self::edit($r, $file, 'red', 'blue');
                }
            }),
            'frontend-knockout' => self::change(FrontendFixture::create(), static function (TempGitRepo $r): void {
                self::edit($r, FrontendFixture::MENU . '/view/frontend/web/template/summary.html', 'v1', 'v2');
                self::edit($r, FrontendFixture::MENU . '/view/frontend/web/js/model/totals.js', 'v1', 'v2');
            }),
            'frontend-widget' => self::change(FrontendFixture::create(), static function (TempGitRepo $r): void {
                self::edit($r, FrontendFixture::THEME . '/Acme_Products/templates/product/widget/grid.phtml', 'v1', 'v2');
                self::edit($r, FrontendFixture::THEME . '/Acme_Products/web/js/product-grid.js', 'v1', 'v2');
            }),
            'frontend-requirejs' => self::change(FrontendFixture::create(), static function (TempGitRepo $r): void {
                $r->write(FrontendFixture::THEME . '/requirejs-config.js', "var config = {\n    deps: ['js/theme']\n};\n")
                    ->write(FrontendFixture::MENU . '/view/frontend/requirejs-config.js', "// Built at runtime\nwindow.acmeConfig = build();\n");
            }),
            default => throw new \LogicException('Unknown parity case ' . $case),
        };
    }

    /**
     * The shop fixture at v2, changed by $change and committed as v3.
     *
     * @param \Closure(TempGitRepo): mixed $change
     *
     * @return array{TempGitRepo, string, string}
     */
    private static function shop(\Closure $change): array
    {
        $repo = AcmeShopFixture::create();
        $change($repo);
        $repo->commit('v3');
        $repo->tag('v3');

        return [$repo, 'v2', 'v3'];
    }

    /**
     * A fixture at v1, changed by $change and committed as v2.
     *
     * @param \Closure(TempGitRepo): mixed $change
     *
     * @return array{TempGitRepo, string, string}
     */
    private static function change(TempGitRepo $repo, \Closure $change): array
    {
        $change($repo);
        $repo->commit('v2');
        $repo->tag('v2');

        return [$repo, 'v1', 'v2'];
    }

    /**
     * The shop with a configuration file naming two scenario catalogs, then the v2 greeter change.
     *
     * @return array{TempGitRepo, string, string}
     */
    private static function shopWithCatalogs(): array
    {
        $repo = TempGitRepo::create();
        AcmeShopFixture::writeTo($repo);
        $repo->write(ConfigLoader::DEFAULT_FILE_NAME, "scenarios:\n  catalogs: [qa/greeting.yml, qa/cart.yml]\n")
            ->write('qa/greeting.yml', CatalogLoaderTest::TEAM_CATALOG)
            ->write('qa/cart.yml', <<<'YAML'
                version: 1
                scenarios:
                  - id: CART-ADD-001
                    title: Add an item to the cart over REST
                    priority: critical
                    entry_points:
                      - rest: "POST /V1/acme/cart/*"
                  - id: CART-MODULE-001
                    title: Cart smoke test
                    priority: medium
                    entry_points:
                      - module: Acme_Cart
                  - id: CHECKOUT-CRON-001
                    title: Checkout reminder
                    priority: high
                    entry_points:
                      - cron: acme_checkout_reminder

                YAML);
        $repo->commit('v1');
        $repo->tag('v1');

        return self::change($repo, static fn(TempGitRepo $r) => self::edit($r, AcmeShopFixture::DEFAULT_GREETER, "return 'Hello ' . \$name;", "return 'Hello, ' . \$name . '.';"));
    }

    private static function touchMethod(TempGitRepo $repo, string $path, string $method): void
    {
        $source = $repo->read($path);
        $changed = preg_replace('/(function ' . preg_quote($method, '/') . '\([^)]*\)[^{]*\{\n)/', "\$1        \$parity = true;\n", $source, 1, $count);
        self::assertSame(1, $count, \sprintf('No method %s() in %s.', $method, $path));
        $repo->write($path, (string) $changed);
    }

    /**
     * @param string|list<string> $search
     * @param string|list<string> $replace
     */
    private static function edit(TempGitRepo $repo, string $path, string|array $search, string|array $replace): void
    {
        $source = $repo->read($path);
        foreach ((array) $search as $needle) {
            self::assertStringContainsString($needle, $source, $path);
        }
        $repo->write($path, str_replace($search, $replace, $source));
    }

    private static function append(TempGitRepo $repo, string $path, string $text): void
    {
        $repo->write($path, $repo->read($path) . $text);
    }

    /**
     * @return array{'qa-impact.json': string, 'qa-impact.md': string, 'meta.json': string, dumps: array<string, string>}
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head): array
    {
        $cache = TempDirectory::create('qa-impact-cache-');
        $out = TempDirectory::create() . '/report';
        $analyze = new Process(
            [\PHP_BINARY, self::TOOL_ROOT . '/bin/qa-impact', 'analyze', '--repo=' . $repo->path, '--cache-dir=' . $cache, '--base=' . $base, '--head=' . $head, '--out=' . $out],
            env: ['SOURCE_DATE_EPOCH' => self::SOURCE_DATE_EPOCH],
        );
        $analyze->run();
        self::assertContains($analyze->getExitCode(), [0, 3], $analyze->getErrorOutput() . $analyze->getOutput());

        $config = (new ConfigLoader(self::TOOL_ROOT))->load($repo->path, $repo->path, [], cacheDirFlag: $cache);
        $service = IndexService::forConfig($config);
        $dumps = [];
        $commits = [];
        foreach ([$base, $head] as $ref) {
            $revision = $service->resolve($ref);
            $snapshot = $service->reader()->latestComplete($revision->commit, $service->settings()->inputHash());
            self::assertNotNull($snapshot, 'analyze indexed ' . $ref);
            $dumps[$revision->commit] = implode("\n", (new CanonicalDump($service->database()))->lines($snapshot)) . "\n";
            $commits[] = $revision->commit;
        }

        $meta = [
            'exit_code' => $analyze->getExitCode(),
            'base' => $commits[0],
            'head' => $commits[1],
            'index_settings' => $service->settings()->inputHash(),
        ];

        return [
            'qa-impact.json' => self::mask((string) file_get_contents($out . '/qa-impact.json')),
            'qa-impact.md' => self::mask((string) file_get_contents($out . '/qa-impact.md')),
            'meta.json' => json_encode($meta, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n",
            'dumps' => $dumps,
        ];
    }

    private static function mask(string $text): string
    {
        return str_replace(Application::VERSION, self::VERSION_MASK, $text);
    }

    /**
     * @param array{'qa-impact.json': string, 'qa-impact.md': string, 'meta.json': string, dumps: array<string, string>} $actual
     */
    private static function writeGolden(string $dir, array $actual): void
    {
        foreach ([$dir, self::GOLDENS . '/index'] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o777, true);
            }
        }
        foreach (['qa-impact.json', 'qa-impact.md', 'meta.json'] as $file) {
            file_put_contents($dir . '/' . $file, $actual[$file]);
        }
        foreach ($actual['dumps'] as $commit => $dump) {
            file_put_contents(self::GOLDENS . '/index/' . $commit . '.txt', $dump);
        }
    }
}
