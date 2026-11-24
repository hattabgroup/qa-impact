<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Php;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Git\BlobReader;
use QaImpact\Git\ChangeDetector;
use QaImpact\Php\ChangedSymbolMapper;
use QaImpact\Php\ChangedSymbols;
use QaImpact\Php\SymbolChange;
use QaImpact\Tests\Support\AcmePricingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[CoversClass(ChangedSymbolMapper::class)]
#[CoversClass(ChangedSymbols::class)]
#[CoversClass(SymbolChange::class)]
final class ChangedSymbolMapperTest extends TestCase
{
    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testPlanFixtureBodyChangeRemovalAndUntouchedNeighbour(): void
    {
        $repo = AcmePricingFixture::create();
        $result = $this->map($repo, 'v1', 'v2');

        self::assertSame([
            ['body_changed', 'method', 'Acme\Pricing\Calculator::total()', 'head src/Pricing/Calculator.php:11-19'],
            ['removed', 'method', 'Acme\Pricing\Calculator::legacyTotal()', 'base src/Pricing/Calculator.php:21-27'],
        ], self::summary($result), 'format() shifted up but is unchanged, so it is absent');

        [$total, $legacy] = $result->changes;
        self::assertSame($result->changeSet->head->commit, $total->head?->rev);
        self::assertSame($result->changeSet->base->commit, $total->base?->rev, 'body changes are located on both sides');
        self::assertNull($legacy->head);
        self::assertSame($result->changeSet->base->commit, $legacy->base?->rev, 'removed code is located at the base revision');
        self::assertSame([['path' => 'README.md', 'reason' => 'not_php']], $result->skipped);

        $cart = $result->analyses;
        self::assertArrayNotHasKey('head:src/Pricing/Cart.php', $cart, 'unchanged files are not analysed here');
    }

    public function testSignatureFormattingClassLevelAndFileLevel(): void
    {
        $v1 = <<<'PHP'
            <?php
            namespace Acme\Shop;

            use Acme\Old\Logger;

            class Order
            {
                public const STATUS = 'new';

                public function place(int $qty): void
                {
                    $this->log($qty);
                }

                public function cancel(): void
                {
                    $this->log(0);
                }

                public function log(int $qty): void {}
            }
            PHP;
        $v2 = <<<'PHP'
            <?php
            namespace Acme\Shop;

            use Acme\New\Logger;

            class Order
            {
                use Auditable;

                public const STATUS = 'pending';

                public function place(int $qty, bool $express = false): void
                {
                    $this->log($qty);
                }

                /**
                 * Cancel the order.
                 */
                public function cancel(): void
                {
                    $this->log( 0 ); // spacing only
                }

                public function log(int $qty): void {}
            }
            PHP;
        $repo = TempGitRepo::create()->write('src/Order.php', $v1);
        $base = $repo->commit('v1');
        $repo->write('src/Order.php', $v2);
        $head = $repo->commit('v2');

        self::assertSame([
            ['file_level', 'file', 'src/Order.php', 'head src/Order.php:4'],
            ['class_level', 'class', 'Acme\Shop\Order', 'head src/Order.php:6-26'],
            ['body_changed', 'constant', 'Acme\Shop\Order::STATUS', 'head src/Order.php:10'],
            ['signature_changed', 'method', 'Acme\Shop\Order::place()', 'head src/Order.php:12-15'],
            ['formatting_only', 'method', 'Acme\Shop\Order::cancel()', 'head src/Order.php:17-23'],
        ], self::summary($this->map($repo, $base, $head)), 'log() is untouched and absent');
    }

    public function testClassMovedToAnotherFileWithoutChangesIsMoved(): void
    {
        $code = "<?php\nnamespace Acme;\n\nfinal class Mover\n{\n    public function go(): int { return 1; }\n}\n";
        $repo = TempGitRepo::create()->write('src/Old/Mover.php', $code)->write('src/Other.php', "<?php\n// unrelated\n");
        $base = $repo->commit('v1');
        // Rewritten heavily (below Git's 50% rename threshold), so Git sees delete + add.
        $repo->delete('src/Old/Mover.php')
            ->write('src/New/Mover.php', "<?php\n\n\nnamespace Acme;\n\n/** Moved. */\nfinal class Mover\n{\n    public function go(): int\n    {\n        return 1;\n    }\n}\n");
        $head = $repo->commit('v2');

        $result = $this->map($repo, $base, $head);

        self::assertSame([
            ['moved', 'class', 'Acme\Mover', 'head src/New/Mover.php:6-13'],
            ['moved', 'method', 'Acme\Mover::go()', 'head src/New/Mover.php:9-12'],
        ], self::summary($result));
        self::assertSame('src/Old/Mover.php', $result->changes[0]->base?->path);
    }

    public function testAddedAndDeletedFilesAndScriptFiles(): void
    {
        $repo = TempGitRepo::create()
            ->write('src/Gone.php', "<?php\nnamespace Acme;\nclass Gone { public function x(): void {} }\n");
        $base = $repo->commit('v1');
        $repo->delete('src/Gone.php')
            ->write('src/Fresh.php', "<?php\nnamespace Acme;\nfunction fresh(): void {}\n")
            ->write('app/code/Acme/Shop/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register('module', 'Acme_Shop', __DIR__);\n");
        $head = $repo->commit('v2');

        self::assertSame([
            ['added', 'file', 'app/code/Acme/Shop/registration.php', 'head app/code/Acme/Shop/registration.php:1-2'],
            ['added', 'function', 'Acme\fresh()', 'head src/Fresh.php:3'],
            ['removed', 'class', 'Acme\Gone', 'base src/Gone.php:3'],
            ['removed', 'method', 'Acme\Gone::x()', 'base src/Gone.php:3'],
        ], self::summary($this->map($repo, $base, $head)));
    }

    public function testParseErrorIsReportedAndOtherFilesStillAnalyse(): void
    {
        $repo = TempGitRepo::create()
            ->write('src/Ok.php', "<?php\nfunction ok(): int { return 1; }\n")
            ->write('src/Broken.php', "<?php\nfunction broken(): int { return 1; }\n");
        $base = $repo->commit('v1');
        $repo->write('src/Ok.php', "<?php\nfunction ok(): int { return 2; }\n")
            ->write('src/Broken.php', "<?php\nfunction broken(): int { return 1 }\n}\n")
            ->write('docs/logo.png', "\x89PNG\x00\x01");
        $head = $repo->commit('v2');

        $result = $this->map($repo, $base, $head);

        self::assertSame([['body_changed', 'function', 'ok()', 'head src/Ok.php:2']], self::summary($result));
        self::assertCount(1, $result->parseErrors);
        self::assertSame('src/Broken.php', $result->parseErrors[0]['location']->path);
        self::assertSame($head, $result->parseErrors[0]['location']->rev);
        self::assertSame(2, $result->parseErrors[0]['location']->startLine);
        self::assertSame([['path' => 'docs/logo.png', 'reason' => 'binary']], $result->skipped);
    }

    public function testRenamedFileWithEditedMethodKeepsBothLocations(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->move(AcmePricingFixture::CALCULATOR, 'src/Pricing/Math/Calculator.php')
            ->write('src/Pricing/Math/Calculator.php', str_replace('max(0.0, $item)', 'abs($item)', AcmePricingFixture::CALCULATOR_V2));
        $head = $repo->commit('v3');

        $result = $this->map($repo, 'v2', $head);

        self::assertSame([['body_changed', 'method', 'Acme\Pricing\Calculator::total()', 'head src/Pricing/Math/Calculator.php:11-19']], self::summary($result));
        self::assertSame('src/Pricing/Calculator.php', $result->changes[0]->base?->path);
    }

    public function testEveryFindingHasRevisionPathAndLine(): void
    {
        $result = $this->map(AcmePricingFixture::create(), 'v1', 'v2');

        foreach ($result->changes as $change) {
            foreach ([$change->base, $change->head] as $location) {
                if (null !== $location) {
                    self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $location->rev);
                    self::assertNotSame('', $location->path);
                    self::assertGreaterThanOrEqual(1, $location->startLine);
                }
            }
        }
    }

    private function map(TempGitRepo $repo, string $base, string $head): ChangedSymbols
    {
        $changes = ChangeDetector::forRepository($repo->path)->explicit($base, $head);

        return (new ChangedSymbolMapper(new BlobReader($repo->path)))->map($changes);
    }

    /**
     * @return list<array{string, string, string, string}>
     */
    private static function summary(ChangedSymbols $result): array
    {
        return array_map(
            static fn(SymbolChange $c): array => [
                $c->change->value,
                $c->kind->value,
                $c->symbol->display,
                $c->side() . ' ' . $c->primaryLocation()->path . ':' . $c->primaryLocation()->lines(),
            ],
            $result->changes,
        );
    }
}
