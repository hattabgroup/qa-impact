<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Impact;

use PHPUnit\Framework\TestCase;
use QaImpact\Impact\DevCode;

final class DevCodeTest extends TestCase
{
    private const string LOCK = '{"packages": [{"name": "symfony/console", "version": "v6.4.0"}, {"name": "magento/module-catalog", "version": "104.0.0"}], "packages-dev": [{"name": "friendsofphp/php-cs-fixer", "version": "v3.64.0"}, {"name": "psy/psysh", "version": "v0.12.0"}]}';

    public function testDevOnlyPackagesAndTestDirectories(): void
    {
        $dev = DevCode::fromComposer('{"require": {}}', self::LOCK);

        self::assertTrue($dev->contains('vendor/friendsofphp/php-cs-fixer/src/Console/Application.php'));
        self::assertTrue($dev->contains('vendor/psy/psysh/src/Shell.php'));
        self::assertTrue($dev->contains('setup/src/Magento/Setup/Test/Unit/Console/Command/BackupCommandTest.php'));
        self::assertTrue($dev->contains('vendor/magento/module-catalog/Test/Unit/Model/ProductTest.php'));
        self::assertTrue($dev->contains('dev/tests/integration/testsuite/Magento/Catalog/ProductTest.php'));
        self::assertTrue($dev->contains('tests/Feature/CheckoutTest.php'));

        self::assertFalse($dev->contains('vendor/symfony/console/Application.php'), 'bin/magento runs Symfony Console');
        self::assertFalse($dev->contains('vendor/magento/module-catalog/Model/Product.php'));
        self::assertFalse($dev->contains('vendor/psy/psysh-extra/src/Shell.php'), 'another package whose name starts alike');
        self::assertFalse($dev->contains('app/code/Acme/Testimonials/Model/Testimonial.php'));
    }

    public function testTheVendorDirectoryComesFromComposerJson(): void
    {
        $dev = DevCode::fromComposer('{"config": {"vendor-dir": "lib/vendor/"}}', self::LOCK);

        self::assertTrue($dev->contains('lib/vendor/psy/psysh/src/Shell.php'));
        self::assertFalse($dev->contains('vendor/psy/psysh/src/Shell.php'));
    }

    public function testWithoutComposerFilesOnlyTestDirectoriesCount(): void
    {
        $dev = DevCode::fromComposer(null, null);

        self::assertFalse($dev->contains('vendor/psy/psysh/src/Shell.php'));
        self::assertTrue($dev->contains('app/code/Acme/Shop/Test/Unit/ShopTest.php'));
    }
}
