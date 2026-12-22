<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Index;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Index\IndexSettings;

final class IndexSettingsTest extends TestCase
{
    public function testTheAdaptersDecideExtensionsExcludesAndVendorConfiguration(): void
    {
        $settings = new IndexSettings(null, 'xml-only', 1024, [new MagentoAdapter()]);

        // v0.1's lists, in v0.1's order: the input hash of a Magento index stays the same.
        self::assertSame(['php', 'phtml', 'xml', 'graphqls', 'json', 'js', 'html', 'less', 'css'], $settings->extensions);
        self::assertSame([
            'generated/', 'var/', 'pub/static/', 'pub/media/', 'node_modules/', 'dev/tests/',
            'vendor/*/*/Test/', 'vendor/*/*/tests/', 'vendor/bin/',
            'vendor/magento/magento2-base/', 'vendor/magento/magento2-ee-base/',
        ], $settings->exclude);
        self::assertTrue($settings->isIndexed('app/code/Acme/Cart/etc/di.xml'));
        self::assertFalse($settings->isIndexed('generated/code/Acme/Factory.php'));
        self::assertFalse($settings->isIndexed('README.md'));
        self::assertTrue($settings->isVendorConfiguration('vendor/acme/cart/etc/di.xml'));
        self::assertTrue($settings->isVendorConfiguration('vendor/acme/cart/registration.php'));
        self::assertFalse($settings->isVendorConfiguration('vendor/acme/cart/Model/Adder.php'));
    }

    public function testAConfiguredExcludeListReplacesTheAdaptersDefaults(): void
    {
        $settings = new IndexSettings(['legacy/'], 'all', 1024, [new MagentoAdapter()]);

        self::assertSame(['legacy/'], $settings->exclude);
        self::assertTrue($settings->isIndexed('generated/code/Acme/Factory.php'));
        self::assertFalse($settings->isIndexed('legacy/a.php'));
    }

    public function testWithoutAdaptersOnlyPhpIsIndexed(): void
    {
        $settings = new IndexSettings(null, 'all');

        self::assertSame(['php'], $settings->extensions);
        self::assertSame([], $settings->exclude);
        self::assertFalse($settings->isIndexed('etc/di.xml'));
    }

    public function testProjectCodeExtractorsReadTheProjectsOwnPackagesOnly(): void
    {
        $ids = static fn(IndexSettings $s, string $path): ?string => $s->extractorIdFor($path);
        $plain = new IndexSettings(null, 'all', 1024, [new MagentoAdapter()]);
        $own = new IndexSettings(null, 'all', 1024, [new MagentoAdapter()], ['acme/*']);
        $installed = new IndexSettings(null, 'all', 1024, [new MagentoAdapter()], useInstalled: ['acme/*']);
        $script = 'view/frontend/web/js/menu.js';

        self::assertSame('magento-js-module@1', $ids($plain, 'app/code/Acme/Menu/' . $script));
        self::assertNull($ids($plain, 'vendor/acme/module-menu/' . $script), 'vendor scripts are listed, not read');
        self::assertSame('magento-js-module@1', $ids($own, 'vendor/acme/module-menu/' . $script), 'a package vendor.diff_packages names');
        self::assertSame('magento-js-module@1', $ids($installed, 'vendor/acme/module-menu/' . $script), 'a package vendor.use_installed names');
        self::assertNull($ids($own, 'vendor/other/module-menu/' . $script));
        self::assertStringNotContainsString('magento-php-js-layout', (string) $ids($plain, 'vendor/acme/module-menu/Block/Look.php'));
        self::assertStringContainsString('magento-php-js-layout', (string) $ids($own, 'vendor/acme/module-menu/Block/Look.php'));

        self::assertSame($plain->inputHash(), (new IndexSettings(null, 'all', 1024, [new MagentoAdapter()]))->inputHash());
        self::assertNotSame($plain->inputHash(), $own->inputHash(), 'own packages change what is extracted');
    }
}
