<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * The neutral Stage 5 fixture: a Magento-shaped repository (no Magento code) tagged `v1`.
 *
 *   Acme_Greeting          GreeterInterface, DefaultGreeter (global preference, etc/di.xml:4),
 *                          LoggingPlugin::aroundGreet (enabled globally, disabled in adminhtml),
 *                          REST GET /V1/acme/greeting, frontend + admin controllers, a cron job,
 *                          a queue consumer, a GraphQL resolver, an event dispatch
 *   Acme_GreetingFriendly  frontend-only preference → FriendlyGreeter (etc/frontend/di.xml:4)
 *   Acme_Legacy            disabled in app/etc/config.php: its preference and route must not appear
 *   Acme_Audit             Composer package in a tracked vendor/: observer of acme_greeting_sent
 *   Acme/default           a frontend theme
 */
final class AcmeGreetingFixture
{
    public const string GREETING = 'app/code/Acme/Greeting';
    public const string FRIENDLY = 'app/code/Acme/GreetingFriendly';
    public const string LEGACY = 'app/code/Acme/Legacy';
    public const string AUDIT = 'vendor/acme/module-audit';

    public const string CONFIG_PHP = <<<'PHP'
        <?php
        return [
            'modules' => [
                'Acme_Greeting' => 1,
                'Acme_GreetingFriendly' => 1,
                'Acme_Legacy' => 0,
                'Acme_Audit' => 1,
            ],
        ];

        PHP;

    private const string XML_HEAD = <<<'XML'
        <?xml version="1.0"?>
        <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
        XML;

    public static function create(): TempGitRepo
    {
        $repo = TempGitRepo::create();
        self::writeTo($repo);
        $repo->commit('v1');
        $repo->tag('v1');

        return $repo;
    }

    public static function writeTo(TempGitRepo $repo): void
    {
        $g = self::GREETING;
        $repo
            ->write('app/etc/config.php', self::CONFIG_PHP)
            ->write('composer.json', "{\"name\": \"acme/shop\"}\n")
            ->write('vendor/autoload.php', "<?php\n")
            ->write('app/design/frontend/Acme/default/registration.php', self::registration('THEME', 'frontend/Acme/default'))
            ->write('app/design/frontend/Acme/default/Magento_Theme/templates/html/header.phtml', "<header></header>\n")

            // --- Acme_Greeting ---------------------------------------------------------------
            ->write("{$g}/registration.php", self::registration('MODULE', 'Acme_Greeting'))
            ->write("{$g}/etc/module.xml", self::module('Acme_Greeting'))
            ->write("{$g}/Api/GreeterInterface.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Api;

                interface GreeterInterface
                {
                    public function greet(string $name): string;
                }

                PHP)
            ->write("{$g}/Model/DefaultGreeter.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Model;

                use Acme\Greeting\Api\GreeterInterface;
                use Magento\Framework\Event\ManagerInterface;

                class DefaultGreeter implements GreeterInterface
                {
                    private string $eventPrefix = 'acme_greeting';

                    public function __construct(private ManagerInterface $eventManager)
                    {
                    }

                    public function greet(string $name): string
                    {
                        $this->eventManager->dispatch('acme_greeting_sent', ['name' => $name]);
                        $this->eventManager->dispatch($this->eventPrefix . '_after', ['name' => $name]);

                        return 'Hello ' . $name;
                    }
                }

                PHP)
            ->write("{$g}/Model/Sender.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Model;

                class Sender
                {
                    public function __construct(private DefaultGreeterFactory $greeterFactory)
                    {
                    }

                    public function send(string $name): string
                    {
                        return $this->greeterFactory->create()->greet($name);
                    }
                }

                PHP)
            ->write("{$g}/Model/SendConsumer.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Model;

                class SendConsumer
                {
                    public function __construct(private Sender $sender)
                    {
                    }

                    public function process(string $name): void
                    {
                        $this->sender->send($name);
                    }
                }

                PHP)
            ->write("{$g}/Model/Resolver/Greeting.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Model\Resolver;

                class Greeting
                {
                    public function resolve($field, $context, $info, ?array $value = null, ?array $args = null): string
                    {
                        return '';
                    }
                }

                PHP)
            ->write("{$g}/Plugin/LoggingPlugin.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Plugin;

                use Acme\Greeting\Api\GreeterInterface;

                class LoggingPlugin
                {
                    public function aroundGreet(GreeterInterface $subject, callable $proceed, string $name): string
                    {
                        return $this->log($proceed($name));
                    }

                    private function log(string $message): string
                    {
                        return $message;
                    }
                }

                PHP)
            ->write("{$g}/Plugin/AbstractAuditPlugin.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Plugin;

                abstract class AbstractAuditPlugin
                {
                    public function afterSend($subject, string $result): string
                    {
                        return $result;
                    }
                }

                PHP)
            ->write("{$g}/Plugin/SenderAuditPlugin.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Plugin;

                class SenderAuditPlugin extends AbstractAuditPlugin
                {
                }

                PHP)
            ->write("{$g}/Cron/Cleanup.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Cron;

                class Cleanup
                {
                    public function execute(): void
                    {
                    }
                }

                PHP)
            ->write("{$g}/Controller/Index/Index.php", self::controller('Acme\Greeting\Controller\Index', 'Index'))
            ->write("{$g}/Controller/Greeting/AbstractAction.php", <<<'PHP'
                <?php

                namespace Acme\Greeting\Controller\Greeting;

                abstract class AbstractAction
                {
                    abstract public function execute();
                }

                PHP)
            ->write("{$g}/Controller/Message/Bulk/Send.php", self::controller('Acme\Greeting\Controller\Message\Bulk', 'Send'))
            ->write("{$g}/Controller/Adminhtml/Message/Index.php", self::controller('Acme\Greeting\Controller\Adminhtml\Message', 'Index'))
            ->write("{$g}/etc/di.xml", self::XML_HEAD . "\n" . <<<'XML'
                    <preference for="Acme\Greeting\Api\GreeterInterface" type="Acme\Greeting\Model\DefaultGreeter"/>
                    <type name="Acme\Greeting\Api\GreeterInterface">
                        <plugin name="acme_logging" type="Acme\Greeting\Plugin\LoggingPlugin" sortOrder="10"/>
                    </type>
                    <virtualType name="Acme\Greeting\Model\FormalGreeter" type="Acme\Greeting\Model\DefaultGreeter"/>
                    <type name="Acme\Greeting\Model\Sender">
                        <plugin name="acme_sender_audit" type="Acme\Greeting\Plugin\SenderAuditPlugin"/>
                        <arguments>
                            <argument name="greeter" xsi:type="object">Acme\Greeting\Model\FormalGreeter</argument>
                        </arguments>
                    </type>
                </config>

                XML)
            ->write("{$g}/etc/adminhtml/di.xml", self::XML_HEAD . "\n" . <<<'XML'
                    <type name="Acme\Greeting\Api\GreeterInterface">
                        <plugin name="acme_logging" disabled="true"/>
                    </type>
                </config>

                XML)
            ->write("{$g}/etc/webapi.xml", <<<'XML'
                <?xml version="1.0"?>
                <routes xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Webapi:etc/webapi.xsd">
                    <route url="/V1/acme/greeting" method="GET">
                        <service class="Acme\Greeting\Api\GreeterInterface" method="greet"/>
                        <resources>
                            <resource ref="anonymous"/>
                        </resources>
                    </route>
                </routes>

                XML)
            ->write("{$g}/etc/frontend/routes.xml", self::routes('standard', 'greeting', 'greeting'))
            ->write("{$g}/etc/adminhtml/routes.xml", self::routes('admin', 'acme_greeting', 'acme_greeting'))
            ->write("{$g}/etc/crontab.xml", <<<'XML'
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Cron:etc/crontab.xsd">
                    <group id="default">
                        <job name="acme_greeting_cleanup" instance="Acme\Greeting\Cron\Cleanup" method="execute">
                            <schedule>0 3 * * *</schedule>
                        </job>
                    </group>
                </config>

                XML)
            ->write("{$g}/etc/queue_consumer.xml", <<<'XML'
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:noNamespaceSchemaLocation="urn:magento:framework-message-queue:etc/consumer.xsd">
                    <consumer name="acme.greeting.send" queue="acme.greeting.send" handler="Acme\Greeting\Model\SendConsumer::process"/>
                </config>

                XML)
            ->write("{$g}/etc/schema.graphqls", <<<'GRAPHQL'
                # Greeting API
                type Query {
                    acmeGreeting (
                        name: String! @doc(description: "Who to greet")
                    ): String @resolver(class: "Acme\\Greeting\\Model\\Resolver\\Greeting") @doc(description: "A greeting")
                }

                GRAPHQL)

            // --- Acme_GreetingFriendly: frontend-only preference -------------------------------
            ->write(self::FRIENDLY . '/registration.php', self::registration('MODULE', 'Acme_GreetingFriendly'))
            ->write(self::FRIENDLY . '/etc/module.xml', self::module('Acme_GreetingFriendly', ['Acme_Greeting']))
            ->write(self::FRIENDLY . '/etc/frontend/di.xml', self::XML_HEAD . "\n" . <<<'XML'
                    <preference for="Acme\Greeting\Api\GreeterInterface" type="Acme\GreetingFriendly\Model\FriendlyGreeter"/>
                </config>

                XML)
            ->write(self::FRIENDLY . '/Model/FriendlyGreeter.php', <<<'PHP'
                <?php

                namespace Acme\GreetingFriendly\Model;

                use Acme\Greeting\Api\GreeterInterface;

                class FriendlyGreeter implements GreeterInterface
                {
                    public function greet(string $name): string
                    {
                        return 'Hi ' . $name . '!';
                    }
                }

                PHP)

            // --- Acme_Legacy: disabled -------------------------------------------------------------
            ->write(self::LEGACY . '/registration.php', self::registration('MODULE', 'Acme_Legacy'))
            ->write(self::LEGACY . '/etc/module.xml', self::module('Acme_Legacy'))
            ->write(self::LEGACY . '/etc/di.xml', self::XML_HEAD . "\n" . <<<'XML'
                    <preference for="Acme\Greeting\Api\GreeterInterface" type="Acme\Legacy\Model\LegacyGreeter"/>
                </config>

                XML)
            ->write(self::LEGACY . '/etc/webapi.xml', <<<'XML'
                <?xml version="1.0"?>
                <routes>
                    <route url="/V1/acme/legacy" method="GET">
                        <service class="Acme\Greeting\Api\GreeterInterface" method="greet"/>
                    </route>
                </routes>

                XML)

            // --- Acme_Audit: a Composer package in vendor/ ------------------------------------------
            ->write(self::AUDIT . '/registration.php', <<<'PHP'
                <?php
                \Magento\Framework\Component\ComponentRegistrar::register(
                    \Magento\Framework\Component\ComponentRegistrar::MODULE,
                    'Acme_Audit',
                    __DIR__
                );

                PHP)
            ->write(self::AUDIT . '/etc/module.xml', self::module('Acme_Audit'))
            ->write(self::AUDIT . '/etc/events.xml', <<<'XML'
                <?xml version="1.0"?>
                <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                        xsi:noNamespaceSchemaLocation="urn:magento:framework:Event/etc/events.xsd">
                    <event name="acme_greeting_sent">
                        <observer name="acme_audit_greeting" instance="Acme\Audit\Observer\LogGreeting"/>
                    </event>
                </config>

                XML)
            ->write(self::AUDIT . '/Observer/LogGreeting.php', <<<'PHP'
                <?php

                namespace Acme\Audit\Observer;

                class LogGreeting
                {
                    public function execute($observer): void
                    {
                    }
                }

                PHP);
    }

    public static function registration(string $type, string $name): string
    {
        return <<<PHP
            <?php

            use Magento\\Framework\\Component\\ComponentRegistrar;

            ComponentRegistrar::register(ComponentRegistrar::{$type}, '{$name}', __DIR__);

            PHP;
    }

    /**
     * @param list<string> $sequence
     */
    public static function module(string $name, array $sequence = []): string
    {
        $after = implode('', array_map(static fn(string $m): string => "\n            <module name=\"{$m}\"/>", $sequence));
        $sequenceXml = [] === $sequence ? '' : "\n        <sequence>{$after}\n        </sequence>\n    ";

        return <<<XML
            <?xml version="1.0"?>
            <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
                <module name="{$name}">{$sequenceXml}</module>
            </config>

            XML;
    }

    private static function routes(string $router, string $id, string $frontName): string
    {
        return <<<XML
            <?xml version="1.0"?>
            <config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:App/etc/routes.xsd">
                <router id="{$router}">
                    <route id="{$id}" frontName="{$frontName}">
                        <module name="Acme_Greeting"/>
                        <module name="Acme_Legacy"/>
                    </route>
                </router>
            </config>

            XML;
    }

    private static function controller(string $namespace, string $class): string
    {
        return <<<PHP
            <?php

            namespace {$namespace};

            class {$class}
            {
                public function execute()
                {
                }
            }

            PHP;
    }
}
