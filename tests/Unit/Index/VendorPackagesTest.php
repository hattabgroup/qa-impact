<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Index;

use PHPUnit\Framework\TestCase;
use QaImpact\Index\VendorPackages;

final class VendorPackagesTest extends TestCase
{
    public function testPackagesAreTheSameOnlyAtTheSameVersionAndReference(): void
    {
        $revision = self::lock([
            ['name' => 'acme/same', 'version' => '1.0.0', 'source' => ['reference' => 'aaa']],
            ['name' => 'Acme/Case', 'version' => '1.0.0', 'dist' => ['reference' => 'bbb']],
            ['name' => 'acme/newer', 'version' => '1.0.0', 'source' => ['reference' => 'ccc']],
            ['name' => 'acme/moved-branch', 'version' => 'dev-main', 'source' => ['reference' => 'ddd']],
            ['name' => 'acme/path', 'version' => 'dev-main'],
            ['name' => 'acme/gone', 'version' => '3.0.0'],
            ['name' => 'acme/bundle', 'version' => '1.0.0', 'type' => 'metapackage'],
        ], [['name' => 'acme/dev-tool', 'version' => '2.0.0']]);
        $installed = self::lock([
            ['name' => 'acme/same', 'version' => '1.0.0', 'source' => ['reference' => 'aaa']],
            ['name' => 'acme/case', 'version' => '1.0.0', 'dist' => ['reference' => 'bbb']],
            ['name' => 'acme/newer', 'version' => '1.1.0', 'source' => ['reference' => 'eee']],
            ['name' => 'acme/moved-branch', 'version' => 'dev-main', 'source' => ['reference' => 'fff']],
            ['name' => 'acme/path', 'version' => 'dev-main'],
        ], [['name' => 'acme/dev-tool', 'version' => '2.0.0']]);

        self::assertSame([
            'same' => ['acme/case', 'acme/dev-tool', 'acme/same'],
            'different' => [
                ['name' => 'acme/gone', 'version' => '3.0.0', 'installed' => null],
                ['name' => 'acme/moved-branch', 'version' => 'dev-main', 'installed' => 'dev-main'],
                ['name' => 'acme/newer', 'version' => '1.0.0', 'installed' => '1.1.0'],
                ['name' => 'acme/path', 'version' => 'dev-main', 'installed' => 'dev-main'],
            ],
        ], $revision->compareWith($installed));
    }

    public function testRejectsContentThatIsNotALockFile(): void
    {
        self::assertNull(VendorPackages::fromLock('not json'));
        self::assertNull(VendorPackages::fromLock('{"packages": ["acme/lib"]}'));
        self::assertNull(VendorPackages::fromLock('{"content-hash": "x"}'));
        self::assertNotNull(VendorPackages::fromLock('{"packages": []}'));
    }

    /**
     * @param list<array<string, mixed>> $packages
     * @param list<array<string, mixed>> $dev
     */
    private static function lock(array $packages, array $dev = []): VendorPackages
    {
        $lock = VendorPackages::fromLock((string) json_encode(['packages' => $packages, 'packages-dev' => $dev]));
        self::assertNotNull($lock);

        return $lock;
    }
}
