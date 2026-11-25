<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Php;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Model\Strength;
use QaImpact\Php\FileAnalysis;
use QaImpact\Php\Internal\ReferenceCollector;
use QaImpact\Php\Internal\SymbolCollector;
use QaImpact\Php\Internal\TokenHasher;
use QaImpact\Php\Internal\TypeResolver;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\Reference;
use QaImpact\Php\SymbolId;
use QaImpact\Php\SymbolKind;
use QaImpact\Php\UnresolvedReason;
use QaImpact\Php\UnresolvedReference;
use QaImpact\Tests\Support\AcmePricingFixture;

#[CoversClass(PhpFileAnalyzer::class)]
#[CoversClass(SymbolCollector::class)]
#[CoversClass(ReferenceCollector::class)]
#[CoversClass(TokenHasher::class)]
#[CoversClass(TypeResolver::class)]
#[CoversClass(SymbolId::class)]
#[CoversClass(FileAnalysis::class)]
final class PhpFileAnalyzerTest extends TestCase
{
    private const string REV = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testSymbolsKindsAndSpans(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace Acme\Shop;

            interface Greeter { public function greet(): string; }

            trait Loggable { private ?string $channel = null; }

            enum Status: string
            {
                case Open = 'open';
                public function label(): string { return $this->value; }
            }

            /**
             * Docblock lines belong to the class.
             */
            #[\Attribute]
            abstract class Base implements Greeter
            {
                public const A = 1, B = 2;
                protected int $x = 0, $y = 1;

                /** Doc. */
                public function greet(): string
                {
                    $anon = new class {
                        public function inner(): void {}
                    };

                    return 'hi';
                }
            }

            function helper(): void {}
            PHP);

        $symbols = [];
        foreach ($analysis->symbols as $symbol) {
            $symbols[$symbol->id->display] = [$symbol->kind, $symbol->startLine, $symbol->endLine];
        }

        self::assertSame([
            'src/File.php' => [SymbolKind::File, 1, 34],
            'Acme\Shop\Greeter' => [SymbolKind::Interface_, 4, 4],
            'Acme\Shop\Greeter::greet()' => [SymbolKind::Method, 4, 4],
            'Acme\Shop\Loggable' => [SymbolKind::Trait_, 6, 6],
            'Acme\Shop\Loggable::$channel' => [SymbolKind::Property, 6, 6],
            'Acme\Shop\Status' => [SymbolKind::Enum_, 8, 12],
            'Acme\Shop\Status::Open' => [SymbolKind::EnumCase, 10, 10],
            'Acme\Shop\Status::label()' => [SymbolKind::Method, 11, 11],
            'Acme\Shop\Base' => [SymbolKind::Class_, 14, 32],
            'Acme\Shop\Base::A' => [SymbolKind::Constant, 20, 20],
            'Acme\Shop\Base::B' => [SymbolKind::Constant, 20, 20],
            'Acme\Shop\Base::$x' => [SymbolKind::Property, 21, 21],
            'Acme\Shop\Base::$y' => [SymbolKind::Property, 21, 21],
            'Acme\Shop\Base::greet()' => [SymbolKind::Method, 23, 31],
            'Acme\Shop\helper()' => [SymbolKind::Function_, 34, 34],
        ], $symbols, 'anonymous-class members are not symbols; docblocks start the span');
    }

    public function testSymbolKeysAreCaseInsensitiveWhereVerbatimDisplayIsKept(): void
    {
        self::assertSame('acme\shop\base::greet()', SymbolId::method('\Acme\Shop\Base', 'greet')->key);
        self::assertSame('Acme\Shop\Base::greet()', SymbolId::method('\Acme\Shop\Base', 'greet')->display);
        self::assertSame('acme\shop\base::MAX', SymbolId::constant('Acme\Shop\Base', 'MAX')->key);
        self::assertSame('acme\shop\base::$Total', SymbolId::property('Acme\Shop\Base', 'Total')->key);
        self::assertSame('acme\shop\helper()', SymbolId::function('Acme\Shop\Helper')->key);
    }

    public function testFormattingDoesNotChangeTokenHashButCodeDoes(): void
    {
        $a = $this->analyze("<?php\nfunction f() { return 1 + 2; }\n");
        $b = $this->analyze("<?php\n// comment\nfunction f()\n{\n    /* note */ return 1+2;\n}\n");
        $c = $this->analyze("<?php\nfunction f() { return 1 + 3; }\n");
        $d = $this->analyze("<?php\nfunction f(int \$x) { return 1 + 2; }\n");

        $hash = static fn(FileAnalysis $x): array => [$x->symbols[1]->signatureHash, $x->symbols[1]->tokenHash];
        self::assertSame($hash($a), $hash($b), 'whitespace and comments only');
        self::assertSame($hash($a)[0], $hash($c)[0], 'same signature');
        self::assertNotSame($hash($a)[1], $hash($c)[1], 'different body');
        self::assertNotSame($hash($a)[0], $hash($d)[0], 'different signature');
    }

    public function testFixtureCartReferencesCalculatorThroughPromotedProperty(): void
    {
        $analysis = $this->analyze(AcmePricingFixture::CART_CODE, AcmePricingFixture::CART);

        self::assertSame([
            ['Acme\Pricing\Cart::checkout()', 'Acme\Pricing\Calculator::total()', 'call', 'inferred', 16, 'property $calculator'],
            ['Acme\Pricing\Cart::checkout()', 'Acme\Pricing\Calculator::format()', 'call', 'inferred', 18, 'property $calculator'],
        ], self::refs($analysis));
        self::assertSame([], $analysis->unresolved);
    }

    public function testResolvedReferenceKinds(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace Acme\Shop;

            use Acme\Tax\TaxInterface as Tax;
            use function Acme\Util\money;

            class Cart extends AbstractCart implements \Countable
            {
                use Loggable;

                /** @var \Acme\Shop\Formatter */
                private $formatter;

                public function __construct(private Tax $tax) {}

                /** @param Coupon|null $coupon */
                public function total(Item $item, $coupon): Money
                {
                    $this->tax->apply($item);            // 19 typed promoted property
                    $this->formatter->format();          // 20 @var property
                    $item->price();                      // 21 typed parameter
                    $coupon->redeem();                   // 22 @param docblock
                    $d = new Discount();                 // 23 new
                    $d->apply();                         // 24 variable assigned with new
                    /** @var Rule $rule */
                    $rule = $this->rules();
                    $rule->check();                      // 27 inline @var
                    self::log();                         // 27
                    parent::boot();                      // 28
                    static::make();                      // 30 late static binding
                    money(1);                            // 31 use function
                    helper();                            // 32 namespace fallback
                    strlen('x');                         // 33 internal: ignored
                    $this->me()->again();                // 34 return type of me()
                    fn (Item $i) => $i->price();         // 35 arrow fn parameter
                    return Money::ZERO;                  // 36 const fetch
                }

                public function me(): self { return $this; }
                public function count(): int { return 0; }
            }
            PHP);

        $refs = self::refs($analysis);
        $expected = [
            ['Acme\Shop\Cart', 'Acme\Shop\AbstractCart', 'extends', 'proven', 7, null],
            ['Acme\Shop\Cart', 'Countable', 'implements', 'proven', 7, null],
            ['Acme\Shop\Cart', 'Acme\Shop\Loggable', 'uses_trait', 'proven', 9, null],
            ['Acme\Shop\Cart::total()', 'Acme\Tax\TaxInterface::apply()', 'call', 'inferred', 19, 'property $tax'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Formatter::format()', 'call', 'inferred', 20, 'property $formatter'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Item::price()', 'call', 'inferred', 21, 'variable $item'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Coupon::redeem()', 'call', 'inferred', 22, 'variable $coupon'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Discount::__construct()', 'new', 'proven', 23, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Discount::apply()', 'call', 'inferred', 24, 'variable $d'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Cart::rules()', 'call', 'proven', 26, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Rule::check()', 'call', 'inferred', 27, 'variable $rule'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Cart::log()', 'static_call', 'proven', 28, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\AbstractCart::boot()', 'static_call', 'proven', 29, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Cart::make()', 'static_call', 'inferred', 30, 'late static binding'],
            ['Acme\Shop\Cart::total()', 'Acme\Util\money()', 'function_call', 'proven', 31, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\helper()', 'function_call', 'inferred', 32, 'namespace fallback'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Cart::again()', 'call', 'inferred', 34, 'return type of me()'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Cart::me()', 'call', 'proven', 34, null],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Item::price()', 'call', 'inferred', 35, 'variable $i'],
            ['Acme\Shop\Cart::total()', 'Acme\Shop\Money::ZERO', 'const_fetch', 'proven', 36, null],
        ];
        self::assertSame($expected, $refs);
        self::assertSame([], $analysis->unresolved);
    }

    public function testUnresolvedReasonsAreRecordedWithLocationAndNoEdge(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace Acme\Shop;

            class Product
            {
                public function __call($name, $args) {}

                public function run(A|B $either, $unknown, string $cls, callable $fn): void
                {
                    $this->$name();                     // 10
                    $unknown->save();                   // 11
                    $either->save();                    // 12
                    $this->getPrice();                  // 13 magic: own __call, no parent
                    call_user_func([$this, 'x']);       // 14
                    $fn();                              // 15
                    new $cls();                         // 16
                    $cls::create();                     // 17
                    $x = new class {
                        public function go(): void { $this->other(); }   // 19
                    };
                }
            }
            PHP);

        $unresolved = array_map(
            static fn(UnresolvedReference $u): array => [$u->reason, $u->line, $u->member, $u->expression, $u->candidates],
            $analysis->unresolved,
        );

        self::assertSame([
            [UnresolvedReason::DynamicMethodName, 10, null, '$this->$name()', []],
            [UnresolvedReason::UnknownReceiverType, 11, 'save', '$unknown->save()', []],
            [UnresolvedReason::UnionReceiverType, 12, 'save', '$either->save()', ['Acme\Shop\A', 'Acme\Shop\B']],
            [UnresolvedReason::MagicCall, 13, 'getPrice', '$this->getPrice()', ['Acme\Shop\Product']],
            [UnresolvedReason::CallUserFunc, 14, null, "call_user_func([\$this, 'x'])", []],
            [UnresolvedReason::DynamicFunction, 15, null, '$fn()', []],
            [UnresolvedReason::VariableClass, 16, '__construct', 'new $cls()', []],
            [UnresolvedReason::VariableClass, 17, 'create', '$cls::create()', []],
            [UnresolvedReason::AnonymousClass, 19, 'other', '$this->other()', []],
        ], $unresolved);

        foreach ($analysis->unresolved as $item) {
            self::assertSame('Acme\Shop\Product::run()', $item->source->display, 'attributed to the enclosing named method');
        }
        self::assertSame([], array_filter($analysis->references, static fn(Reference $r): bool => 'call' === $r->kind->value));
    }

    public function testThisInsideTraitIsInferred(): void
    {
        $analysis = $this->analyze("<?php\nnamespace A;\ntrait T {\n    public function a(): void { \$this->b(); }\n}\n");

        self::assertSame([['A\T::a()', 'A\T::b()', 'call', 'inferred', 4, '$this inside trait']], self::refs($analysis));
    }

    public function testParseErrorYieldsIssueAndNoSymbols(): void
    {
        $analysis = $this->analyze("<?php\nclass Broken {\n    public function x( {\n}\n");

        self::assertTrue($analysis->hasParseErrors());
        self::assertSame([], $analysis->symbols);
        self::assertSame([], $analysis->references);
        self::assertSame(3, $analysis->parseErrors[0]->line);
    }

    public function testPhp85SyntaxParses(): void
    {
        $analysis = $this->analyze("<?php\nfunction f(string \$s): string { return \$s |> trim(...) |> strtoupper(...); }\n");

        self::assertFalse($analysis->hasParseErrors());
    }

    public function testEveryRecordCanBeLocated(): void
    {
        $analysis = $this->analyze(AcmePricingFixture::CALCULATOR_V1, AcmePricingFixture::CALCULATOR);

        foreach ($analysis->symbols as $symbol) {
            $location = $analysis->location($symbol->startLine, $symbol->endLine);
            self::assertSame([self::REV, AcmePricingFixture::CALCULATOR], [$location->rev, $location->path]);
        }
        foreach ($analysis->references as $reference) {
            self::assertGreaterThan(0, $analysis->location($reference->line)->startLine);
        }
        self::assertSame(Strength::Proven, $analysis->references[0]->strength, '$this->total() inside the same class');
    }

    public function testEventDispatchLinksToTheEventPseudoSymbol(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace Acme;

            use Magento\Framework\Event\ManagerInterface;

            class Saver
            {
                public function __construct(private ManagerInterface $events, private Router $router) {}

                public function save(string $suffix): void
                {
                    $this->events->dispatch('Acme_Saved', ['id' => 1]);
                    $this->events->dispatch('acme_' . $suffix);
                    $this->_eventManager->dispatch($this->prefix . '_after');
                    $this->router->dispatch($suffix);
                }
            }
            PHP);

        $dispatch = array_values(array_filter(self::refs($analysis), static fn(array $r): bool => 'dispatch' === $r[2]));
        self::assertSame([['Acme\Saver::save()', 'event:Acme_Saved', 'dispatch', 'inferred', 12, 'event name literal']], $dispatch);
        self::assertSame('event:acme_saved', SymbolId::event('Acme_Saved')->key, 'event names are case-insensitive');

        $dynamic = array_values(array_filter($analysis->unresolved, static fn(UnresolvedReference $u): bool => UnresolvedReason::DynamicEventName === $u->reason));
        self::assertSame([13, 14], array_map(static fn(UnresolvedReference $u): int => $u->line, $dynamic), 'typed event manager and $_eventManager; Router::dispatch() is an ordinary call');
    }

    public function testGeneratedFactoryCreateIsTypedAsItsProduct(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            namespace Acme;

            use Magento\Catalog\Model\ProductFactory;

            class Loader
            {
                public function __construct(private ProductFactory $productFactory, private \Acme\Factory $factory) {}

                public function load(int $id): void
                {
                    $this->productFactory->create()->load($id);
                    $this->factory->create()->load($id);
                }
            }
            PHP);

        $calls = array_values(array_filter(self::refs($analysis), static fn(array $r): bool => str_ends_with($r[1], '::load()')));
        self::assertSame([['Acme\Loader::load()', 'Magento\Catalog\Model\Product::load()', 'call', 'inferred', 12, 'factory create() on property $productFactory']], $calls);
        self::assertSame(['load'], array_map(static fn(UnresolvedReference $u): ?string => $u->member, $analysis->unresolved), 'a class named just "Factory" is not a generated factory');
    }

    public function testSymbolFlags(): void
    {
        $analysis = $this->analyze(<<<'PHP'
            <?php
            abstract class Base
            {
                abstract protected function run(): void;
                final public static function make(): static { return new static(); }
                private function hidden(): void {}
                function legacy() {}
            }
            final class Leaf extends Base { protected function run(): void {} }
            PHP);

        $flags = [];
        foreach ($analysis->symbols as $symbol) {
            if (SymbolKind::File !== $symbol->kind) {
                $flags[$symbol->id->display] = $symbol->flags;
            }
        }

        self::assertSame([
            'Base' => 'abstract',
            'Base::run()' => 'abstract protected',
            'Base::make()' => 'final static public',
            'Base::hidden()' => 'private',
            'Base::legacy()' => 'public',
            'Leaf' => 'final',
            'Leaf::run()' => 'protected',
        ], $flags);
    }

    private function analyze(string $code, string $path = 'src/File.php'): FileAnalysis
    {
        return (new PhpFileAnalyzer())->analyze($code, self::REV, $path);
    }

    /**
     * @return list<array{string, string, string, string, int, ?string}>
     */
    private static function refs(FileAnalysis $analysis): array
    {
        return array_map(
            static fn(Reference $r): array => [$r->source->display, $r->target->display, $r->kind->value, $r->strength->value, $r->line, $r->via],
            $analysis->references,
        );
    }
}
