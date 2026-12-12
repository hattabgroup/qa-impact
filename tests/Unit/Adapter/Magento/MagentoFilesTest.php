<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter\Magento;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoFiles;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexDatabase;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Tests\Support\TempDirectory;

final class MagentoFilesTest extends TestCase
{
    private const string ROOT = 'app/code/Acme/Cart';

    public function testModuleCodeLivesInTheCodeDirectories(): void
    {
        self::assertSame(['app/code/', 'app/design/', 'app/i18n/', 'lib/internal/'], (new MagentoFiles())->codeDirectories());
    }

    public function testTemplatesAndScriptsStayModuleLevel(): void
    {
        $files = new MagentoFiles();
        $module = self::module(Component::ENABLED);

        self::assertTrue($files->isComponentLevel(self::ROOT . '/view/frontend/templates/cart.phtml', $module));
        self::assertTrue($files->isComponentLevel(self::ROOT . '/view/frontend/web/js/cart.JS', $module));
        self::assertFalse($files->isComponentLevel(self::ROOT . '/view/frontend/requirejs-config.js', $module));
        self::assertFalse($files->isComponentLevel(self::ROOT . '/etc/di.xml', $module));
    }

    public function testExplainsWhyAViewFileIsNotTraced(): void
    {
        $files = new MagentoFiles();
        $reader = new IndexReader(IndexDatabase::open(TempDirectory::create()));
        $snapshot = new Snapshot(1, 'abc', '', '', 'complete', 'none', 0, 0, 0);
        $enabled = self::module(Component::ENABLED);

        self::assertNull($files->untracedViewFile($reader, $snapshot, self::ROOT . '/etc/di.xml', $enabled));
        self::assertStringContainsString('no layout file, block class or other template', (string) $files->untracedViewFile($reader, $snapshot, self::ROOT . '/view/frontend/templates/cart.phtml', $enabled));
        self::assertStringContainsString('no page loads this layout file', (string) $files->untracedViewFile($reader, $snapshot, self::ROOT . '/view/frontend/layout/cart.xml', $enabled));
        self::assertStringContainsString('it belongs to Acme_Cart, which is not enabled', (string) $files->untracedViewFile($reader, $snapshot, self::ROOT . '/view/frontend/web/js/cart.js', self::module(Component::DISABLED)));

        $theme = new Component('frontend/Acme/shop', 'theme', 'app/design/frontend/Acme/shop', Component::REGISTERED, -1, '', 0);
        self::assertStringContainsString('e-mail styles', (string) $files->untracedViewFile($reader, $snapshot, $theme->root . '/web/css/source/_email.less', $theme));
        self::assertNull($files->untracedViewFile($reader, $snapshot, $theme->root . '/i18n/en_US.csv', $theme));
    }

    private static function module(string $status): Component
    {
        return new Component('Acme_Cart', 'module', self::ROOT, $status, 0, self::ROOT . '/registration.php', 1);
    }
}
