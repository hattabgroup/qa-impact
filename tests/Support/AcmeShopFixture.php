<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * The neutral Stage 6 fixture: the Stage 5 greeting modules plus
 *
 *   Acme_Cart      Adder::add() calls GreeterInterface::greet() directly (typed property) and has a
 *                  dynamic call `$this->$handler()`; Notifier::notify() calls ->greet() on an untyped
 *                  parameter (a possible caller the index cannot prove); REST POST /V1/acme/cart/items and a frontend
 *                  controller acme_cart/index/add reach Adder::add(); Loop::ping()/pong() form a cycle
 *   Acme_Checkout  cron acme_checkout_reminder → Reminder::execute() → Adder::add()  (indirect)
 *   Acme_Reports   cron acme_reports_daily → Daily::execute() → Report::build()      (unrelated)
 *
 * Tags: v1, then v2 changes DefaultGreeter::greet()'s body.
 */
final class AcmeShopFixture
{
    public const string CART = 'app/code/Acme/Cart';
    public const string CHECKOUT = 'app/code/Acme/Checkout';
    public const string REPORTS = 'app/code/Acme/Reports';
    public const string DEFAULT_GREETER = AcmeGreetingFixture::GREETING . '/Model/DefaultGreeter.php';

    public static function create(): TempGitRepo
    {
        $repo = TempGitRepo::create();
        self::writeTo($repo);
        $repo->commit('v1');
        $repo->tag('v1');

        $repo->write(self::DEFAULT_GREETER, str_replace("return 'Hello ' . \$name;", "return 'Hello, ' . \$name . '.';", $repo->read(self::DEFAULT_GREETER)));
        $repo->commit('v2: friendlier punctuation');
        $repo->tag('v2');

        return $repo;
    }

    public static function writeTo(TempGitRepo $repo): void
    {
        AcmeGreetingFixture::writeTo($repo);
        $c = self::CART;
        $repo
            ->write('app/etc/config.php', str_replace("        'Acme_Audit' => 1,\n", "        'Acme_Audit' => 1,\n        'Acme_Cart' => 1,\n        'Acme_Checkout' => 1,\n        'Acme_Reports' => 1,\n", AcmeGreetingFixture::CONFIG_PHP))

            // --- Acme_Cart -------------------------------------------------------------------------
            ->write("{$c}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Cart'))
            ->write("{$c}/etc/module.xml", AcmeGreetingFixture::module('Acme_Cart', ['Acme_Greeting']))
            ->write("{$c}/Api/CartItemManagementInterface.php", <<<'PHP'
                <?php

                namespace Acme\Cart\Api;

                interface CartItemManagementInterface
                {
                    public function add(string $sku): string;
                }

                PHP)
            ->write("{$c}/Model/Adder.php", <<<'PHP'
                <?php

                namespace Acme\Cart\Model;

                use Acme\Cart\Api\CartItemManagementInterface;
                use Acme\Greeting\Api\GreeterInterface;

                class Adder implements CartItemManagementInterface
                {
                    public function __construct(private GreeterInterface $greeter)
                    {
                    }

                    public function add(string $sku): string
                    {
                        $handler = 'after' . ucfirst($sku);
                        $this->$handler();

                        return $this->greeter->greet($sku);
                    }
                }

                PHP)
            ->write("{$c}/Model/Notifier.php", <<<'PHP'
                <?php

                namespace Acme\Cart\Model;

                class Notifier
                {
                    public function notify($greeter, string $name): string
                    {
                        return $greeter->greet($name);
                    }
                }

                PHP)
            ->write("{$c}/Model/Loop.php", <<<'PHP'
                <?php

                namespace Acme\Cart\Model;

                class Loop
                {
                    public function ping(int $n): int
                    {
                        return $n > 0 ? $this->pong($n - 1) : 0;
                    }

                    public function pong(int $n): int
                    {
                        return $n > 0 ? $this->ping($n - 1) : 1;
                    }
                }

                PHP)
            ->write("{$c}/Controller/Index/Add.php", <<<'PHP'
                <?php

                namespace Acme\Cart\Controller\Index;

                use Acme\Cart\Model\Adder;

                class Add
                {
                    public function __construct(private Adder $adder)
                    {
                    }

                    public function execute()
                    {
                        return $this->adder->add('sku');
                    }
                }

                PHP)
            ->write("{$c}/etc/di.xml", <<<'XML'
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
                    <preference for="Acme\Cart\Api\CartItemManagementInterface" type="Acme\Cart\Model\Adder"/>
                </config>

                XML)
            ->write("{$c}/etc/webapi.xml", <<<'XML'
                <?xml version="1.0"?>
                <routes>
                    <route url="/V1/acme/cart/items" method="POST">
                        <service class="Acme\Cart\Api\CartItemManagementInterface" method="add"/>
                    </route>
                </routes>

                XML)
            ->write("{$c}/etc/frontend/routes.xml", <<<'XML'
                <?xml version="1.0"?>
                <config>
                    <router id="standard">
                        <route id="acme_cart" frontName="acme_cart">
                            <module name="Acme_Cart"/>
                        </route>
                    </router>
                </config>

                XML)

            // --- Acme_Checkout: reaches the greeter indirectly ---------------------------------------
            ->write(self::CHECKOUT . '/registration.php', AcmeGreetingFixture::registration('MODULE', 'Acme_Checkout'))
            ->write(self::CHECKOUT . '/etc/module.xml', AcmeGreetingFixture::module('Acme_Checkout', ['Acme_Cart']))
            ->write(self::CHECKOUT . '/Cron/Reminder.php', <<<'PHP'
                <?php

                namespace Acme\Checkout\Cron;

                use Acme\Cart\Model\Adder;

                class Reminder
                {
                    public function __construct(private Adder $adder)
                    {
                    }

                    public function execute(): void
                    {
                        $this->adder->add('reminder');
                    }
                }

                PHP)
            ->write(self::CHECKOUT . '/etc/crontab.xml', self::crontab('acme_checkout_reminder', 'Acme\Checkout\Cron\Reminder'))

            // --- Acme_Reports: unrelated -------------------------------------------------------------
            ->write(self::REPORTS . '/registration.php', AcmeGreetingFixture::registration('MODULE', 'Acme_Reports'))
            ->write(self::REPORTS . '/etc/module.xml', AcmeGreetingFixture::module('Acme_Reports'))
            ->write(self::REPORTS . '/Model/Report.php', <<<'PHP'
                <?php

                namespace Acme\Reports\Model;

                class Report
                {
                    public function build(): array
                    {
                        return ['rows' => 0];
                    }
                }

                PHP)
            ->write(self::REPORTS . '/Cron/Daily.php', <<<'PHP'
                <?php

                namespace Acme\Reports\Cron;

                use Acme\Reports\Model\Report;

                class Daily
                {
                    public function __construct(private Report $report)
                    {
                    }

                    public function execute(): void
                    {
                        $this->report->build();
                    }
                }

                PHP)
            ->write(self::REPORTS . '/etc/crontab.xml', self::crontab('acme_reports_daily', 'Acme\Reports\Cron\Daily'));
    }

    private static function crontab(string $job, string $class): string
    {
        return <<<XML
            <?xml version="1.0"?>
            <config>
                <group id="default">
                    <job name="{$job}" instance="{$class}" method="execute">
                        <schedule>0 * * * *</schedule>
                    </job>
                </group>
            </config>

            XML;
    }
}
