<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PHPUnit\Framework\TestCase;
use QaImpact\Php\ModuleMoves;

final class ModuleMovesTest extends TestCase
{
    public function testFindsANamespaceMoveFromClassesRemovedAndAdded(): void
    {
        $moves = ModuleMoves::namespacesOf(
            ['Acme\Looks\Model\Look', 'Acme\Looks\Model\ResourceModel\Look', 'Acme\Looks\Block\LookView', 'Acme\Other\Helper\Data'],
            ['Vendorco\Looks\Model\Look', 'Vendorco\Looks\Model\ResourceModel\Look', 'Vendorco\Looks\Block\LookView', 'Vendorco\Shop\Helper\Data'],
        );

        // Helper\Data shares two segments with an added class, but one pair is chance.
        self::assertSame([['from' => 'Acme', 'to' => 'Vendorco', 'segments' => ['Looks']]], $moves);
    }

    public function testAModuleRenamedAsWellMapsEachSubNamespace(): void
    {
        $moves = ModuleMoves::namespacesOf(
            ['Acme\Looks\Model\Look', 'Acme\Looks\Model\Drop', 'Acme\Looks\Block\LookView'],
            ['Vendorco\ShopTheLook\Model\Look', 'Vendorco\ShopTheLook\Model\Drop', 'Vendorco\ShopTheLook\Block\LookView'],
        );

        self::assertSame([['from' => 'Acme\Looks', 'to' => 'Vendorco\ShopTheLook', 'segments' => ['Block', 'Model']]], $moves);
    }

    public function testNeedsTwoClassesAndADifferentPrefix(): void
    {
        self::assertSame([], ModuleMoves::namespacesOf(['Acme\Looks\Model\Look'], ['Vendorco\Looks\Model\Look']));
        self::assertSame([], ModuleMoves::namespacesOf(['Acme\Looks\Model\Look', 'Acme\Looks\Model\Drop'], ['Acme\Looks\Model\Look', 'Acme\Looks\Model\Drop']));
        self::assertSame([], ModuleMoves::namespacesOf(['Look', 'Drop'], ['Vendorco\Look', 'Vendorco\Drop']));
    }

    public function testFindsTheMovedDirectoryFromMovedFiles(): void
    {
        $directories = ModuleMoves::directoriesOf([
            ['app/code/Acme/Looks/Model/Look.php', 'vendor/vendorco/looks/Model/Look.php'],
            ['app/code/Acme/Looks/Block/LookView.php', 'vendor/vendorco/looks/Block/LookView.php'],
            ['app/code/Acme/Other/Data.php', 'app/code/Acme/Shop/Data.php'],
        ]);

        self::assertSame(['app/code/Acme/Looks' => 'vendor/vendorco/looks'], $directories);
        $moves = new ModuleMoves([], $directories);
        self::assertSame('vendor/vendorco/looks/view/frontend/templates/look.phtml', $moves->counterpart('app/code/Acme/Looks/view/frontend/templates/look.phtml'));
        self::assertNull($moves->counterpart('app/code/Acme/LooksExtra/etc/di.xml'));
    }

    public function testTranslatesCodeIntoTheHeadNamespaces(): void
    {
        $moves = new ModuleMoves([['from' => 'Acme', 'to' => 'Vendorco', 'segments' => ['Looks']]]);
        $code = <<<'PHP'
            <?php

            namespace Acme\Looks\Model;

            use Acme\Looks\Api\LookInterface;
            use Acme\LooksExtra\Thing;
            use Other\Acme\Looks\Helper;

            class Look extends \Acme\Catalog\Model\AbstractModel implements LookInterface
            {
                public const RESOURCE = 'Acme_Looks::look';
                public const CLASS_NAME = 'Acme\\Looks\\Model\\Look';

                public function resource(): string
                {
                    return \Acme\Looks\Model\ResourceModel\Look::class;
                }
            }
            PHP;

        self::assertSame(<<<'PHP'
            <?php

            namespace Vendorco\Looks\Model;

            use Vendorco\Looks\Api\LookInterface;
            use Acme\LooksExtra\Thing;
            use Other\Acme\Looks\Helper;

            class Look extends \Acme\Catalog\Model\AbstractModel implements LookInterface
            {
                public const RESOURCE = 'Acme_Looks::look';
                public const CLASS_NAME = 'Vendorco\\Looks\\Model\\Look';

                public function resource(): string
                {
                    return \Vendorco\Looks\Model\ResourceModel\Look::class;
                }
            }
            PHP, $moves->translateCode($code));
    }

    public function testTranslatesNamesInDisplayAndKeyForm(): void
    {
        $moves = new ModuleMoves([['from' => 'Acme', 'to' => 'Vendorco', 'segments' => ['Looks']]]);

        self::assertSame('Vendorco\Looks\Observer\Assign::execute()', $moves->translateName('Acme\Looks\Observer\Assign::execute()'));
        self::assertSame('vendorco\looks\observer\assign', $moves->translateName('acme\looks\observer\assign'));
        self::assertSame('Acme\LooksExtra\Observer', $moves->translateName('Acme\LooksExtra\Observer'));
        self::assertSame('event:checkout_cart_add', $moves->translateName('event:checkout_cart_add'));
    }
}
