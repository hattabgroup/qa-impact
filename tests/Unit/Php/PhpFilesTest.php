<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PHPUnit\Framework\TestCase;
use QaImpact\Php\PhpFiles;

final class PhpFilesTest extends TestCase
{
    public function testPhpFilesAreTheDotPhpFiles(): void
    {
        $php = new PhpFiles();

        self::assertTrue($php->isPhp('app/code/Acme/Cart/Model/Adder.php'));
        self::assertTrue($php->isPhp('Upper.PHP'));
        self::assertFalse($php->isPhp('view/frontend/templates/cart.phtml'));
        self::assertFalse($php->isPhp('composer.json'));
        self::assertTrue($php->isPhp('resources/views/welcome.blade.php'));
    }

    public function testAnAdapterNamesDotPhpFilesThatAreNotPhp(): void
    {
        $php = new PhpFiles(['.blade.php']);

        self::assertFalse($php->isPhp('resources/views/welcome.blade.php'));
        self::assertFalse($php->isPhp('resources/views/Welcome.BLADE.php'));
        self::assertTrue($php->isPhp('app/Http/Controllers/BladeController.php'));
    }
}
