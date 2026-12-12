<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Index;

use PHPUnit\Framework\TestCase;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\ComponentMap;

final class ComponentMapTest extends TestCase
{
    public function testTheLongestRootOwnsAFile(): void
    {
        $map = new ComponentMap([
            self::component('Acme_Cart', 'module', 'app/code/Acme/Cart'),
            self::component('Acme_CartGift', 'module', 'app/code/Acme/Cart/Gift'),
            self::component('frontend/Acme/shop', 'theme', 'app/design/frontend/Acme/shop'),
            self::component('Acme_Missing', 'module', ''),
        ]);

        self::assertSame('Acme_Cart', $map->ownerOf('app/code/Acme/Cart/Model/Adder.php')?->name);
        self::assertSame('Acme_CartGift', $map->ownerOf('app/code/Acme/Cart/Gift/etc/di.xml')?->name);
        self::assertSame('frontend/Acme/shop', $map->ownerOf('app/design/frontend/Acme/shop/web/css/a.less')?->name);
        self::assertNull($map->ownerOf('app/code/Acme/CartX/a.php'));
        self::assertNull($map->ownerOf('composer.json'));
    }

    public function testFindsAComponentByName(): void
    {
        $map = new ComponentMap([self::component('Acme_Cart', 'module', 'app/code/Acme/Cart'), self::component('Acme_Missing', 'module', '')]);

        self::assertSame('app/code/Acme/Cart', $map->named('Acme_Cart')?->root);
        self::assertSame('', $map->named('Acme_Missing')?->root);
        self::assertNull($map->named('Acme_Other'));
    }

    private static function component(string $name, string $type, string $root): Component
    {
        return new Component($name, $type, $root, 'module' === $type ? Component::ENABLED : Component::REGISTERED, -1, '', 0);
    }
}
