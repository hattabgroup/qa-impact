<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * The neutral Stage 3 fixture: `Acme\Pricing\Calculator` across two tagged commits.
 *
 *   v1 → v2:  total()        body changed
 *             legacyTotal()  removed
 *             format()       untouched, same file (shifts up because legacyTotal() is gone)
 *   Cart::checkout() calls $this->calculator->total() through a promoted constructor property.
 */
final class AcmePricingFixture
{
    public const string CALCULATOR = 'src/Pricing/Calculator.php';
    public const string CART = 'src/Pricing/Cart.php';

    public const string CALCULATOR_V1 = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Acme\Pricing;

        final class Calculator
        {
            public const SCALE = 2;

            public function total(array $items): float
            {
                $sum = 0.0;
                foreach ($items as $item) {
                    $sum += $item;
                }

                return round($sum, self::SCALE);
            }

            /**
             * @deprecated use total()
             */
            public function legacyTotal(array $items): float
            {
                return $this->total($items);
            }

            public function format(float $amount): string
            {
                return number_format($amount, self::SCALE);
            }
        }

        PHP;

    public const string CALCULATOR_V2 = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Acme\Pricing;

        final class Calculator
        {
            public const SCALE = 2;

            public function total(array $items): float
            {
                $sum = 0.0;
                foreach ($items as $item) {
                    $sum += max(0.0, $item);
                }

                return round($sum, self::SCALE);
            }

            public function format(float $amount): string
            {
                return number_format($amount, self::SCALE);
            }
        }

        PHP;

    public const string CART_CODE = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Acme\Pricing;

        final class Cart
        {
            /** @var list<float> */
            private array $items = [];

            public function __construct(private readonly Calculator $calculator) {}

            public function checkout(): string
            {
                $total = $this->calculator->total($this->items);

                return $this->calculator->format($total);
            }
        }

        PHP;

    public static function create(): TempGitRepo
    {
        $repo = TempGitRepo::create()
            ->write(self::CALCULATOR, self::CALCULATOR_V1)
            ->write(self::CART, self::CART_CODE)
            ->write('README.md', "# Acme pricing\n");
        $repo->commit('v1');
        $repo->tag('v1');

        $repo->write(self::CALCULATOR, self::CALCULATOR_V2)
            ->write('README.md', "# Acme pricing\n\nNow ignores negative items.\n");
        $repo->commit('v2');
        $repo->tag('v2');

        return $repo;
    }
}
