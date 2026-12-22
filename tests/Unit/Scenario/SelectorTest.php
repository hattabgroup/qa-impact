<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Scenario;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Scenario\Selector;

final class SelectorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>, list<string>}>
     */
    public static function selectors(): iterable
    {
        yield 'rest with method' => ['rest', 'GET /V1/acme/greeting', ['ep:rest:GET:/V1/acme/greeting'], ['ep:rest:POST:/V1/acme/greeting', 'ep:rest:GET:/V1/acme/greeting/x']];
        yield 'rest any method, lower case' => ['rest', 'post /V1/carts/*', ['ep:rest:POST:/V1/carts/mine/items', 'ep:rest:POST:/V1/carts/:cartId'], ['ep:rest:PUT:/V1/carts/mine']];
        yield 'rest without method' => ['rest', '/V1/carts/mine', ['ep:rest:GET:/V1/carts/mine', 'ep:rest:PUT:/V1/carts/mine'], ['ep:soap:x']];
        yield 'soap' => ['soap', '\Acme\Cart\Api\CartItemManagementInterface::add', ['ep:soap:Acme\Cart\Api\CartItemManagementInterface::add'], ['ep:soap:Acme\Cart\Api\CartItemManagementInterface::addAll']];
        yield 'soap written with ()' => ['soap', 'Acme\Cart\Api\CartItemManagementInterface::add()', ['ep:soap:Acme\Cart\Api\CartItemManagementInterface::add'], []];
        yield 'soap wildcard' => ['soap', 'Acme\Cart\Api\*::add', ['ep:soap:Acme\Cart\Api\CartItemManagementInterface::add'], ['ep:rest:POST:/V1/carts']];
        yield 'http with area' => ['http', 'frontend:acme_cart/index/add', ['ep:http:frontend:acme_cart/index/add'], ['ep:http:adminhtml:acme_cart/index/add']];
        yield 'layout with area' => ['layout', 'frontend:catalog_product_view', ['ep:layout:frontend:catalog_product_view'], ['ep:layout:adminhtml:catalog_product_view', 'ep:layout:frontend:catalog_product_view_type_simple']];
        yield 'layout any area' => ['layout', 'customer_account*', ['ep:layout:frontend:customer_account', 'ep:layout:frontend:customer_account_index'], ['ep:layout:frontend:default', 'ep:http:frontend:customer_account']];
        yield 'http any area' => ['http', 'acme_cart/*', ['ep:http:frontend:acme_cart/index/add', 'ep:http:adminhtml:acme_cart/x/y'], ['ep:http:frontend:checkout/cart/add']];
        yield 'graphql' => ['graphql', 'Query.acmeGreeting', ['ep:graphql:Query.acmeGreeting'], ['ep:graphql:Query.acmeGreetings']];
        yield 'cron' => ['cron', 'acme_checkout_reminder', ['ep:cron:acme_checkout_reminder'], ['ep:cron:acme_checkout_reminder_2']];
        yield 'consumer glob' => ['consumer', 'acme.*', ['ep:consumer:acme.greeting.send'], ['ep:consumer:other']];
        yield 'raw entry point id' => ['entry_point', 'ep:cron:acme_*', ['ep:cron:acme_reports_daily'], []];
        yield 'method' => ['symbol', 'Acme\Cart\Model\Adder::add', ['Acme\Cart\Model\Adder::add()', 'acme\cart\model\adder::ADD()'], ['Acme\Cart\Model\Adder::addAll()', 'Acme\Cart\Model\Adder']];
        yield 'class means the class and its members' => ['symbol', 'Acme\Cart\Model\Adder', ['Acme\Cart\Model\Adder', 'Acme\Cart\Model\Adder::add()', 'Acme\Cart\Model\Adder::$x'], ['Acme\Cart\Model\AdderFactory', 'Acme\Cart\Model\AdderFactory::create()']];
        yield 'namespace glob' => ['symbol', 'Acme\Cart\*', ['Acme\Cart\Model\Adder::add()'], ['Acme\Checkout\Cron\Reminder::execute()']];
        yield 'event' => ['event', 'acme_greeting_greeted', ['event:acme_greeting_greeted', 'event:ACME_GREETING_GREETED'], ['event:acme_greeting']];
        yield 'module' => ['module', 'Acme_Cart', ['Acme_Cart', 'acme_cart'], ['Acme_CartX']];
    }

    /**
     * @param list<string> $matching
     * @param list<string> $notMatching
     */
    #[DataProvider('selectors')]
    public function testMatching(string $kind, string $value, array $matching, array $notMatching): void
    {
        $selector = Selector::parse($kind, $value, 1);
        foreach ($matching as $subject) {
            self::assertTrue($selector->matches($subject), $subject);
        }
        foreach ($notMatching as $subject) {
            self::assertFalse($selector->matches($subject), $subject);
        }
    }

    public function testOnlyEntryPointSelectorsCoverEntryPoints(): void
    {
        self::assertTrue(Selector::parse('cron', 'x', 1)->selectsEntryPoints());
        self::assertFalse(Selector::parse('symbol', 'X', 1)->selectsEntryPoints());
        self::assertFalse(Selector::parse('module', 'A_B', 1)->selectsEntryPoints());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown kind' => ['page', 'checkout', 'unknown selector "page"'];
        yield 'rest without a path' => ['rest', 'GET V1/carts', 'must be "METHOD /path"'];
        yield 'empty' => ['cron', ' ', 'empty value'];
        yield 'cron with spaces' => ['cron', 'a b', 'must not contain spaces'];
        yield 'module without vendor' => ['module', 'Cart', 'module name'];
        yield 'symbol with spaces' => ['symbol', 'Acme\X add', 'class or Class::method'];
        yield 'raw id without ep:' => ['entry_point', 'cron:x', 'starting with "ep:"'];
    }

    #[DataProvider('invalid')]
    public function testInvalidSelectorsAreExplained(string $kind, string $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        Selector::parse($kind, $value, 1);
    }

    public function testEntryPointSelectorsAreTheAdaptersKinds(): void
    {
        self::assertSame(['rest', 'route', 'route_group', 'soap', 'filament', 'graphql', 'livewire', 'http', 'layout', 'command', 'consumer', 'job', 'cron', 'schedule', 'cli', 'entry_point', 'event', 'symbol', 'view', 'module'], Selector::kinds());

        $kinds = new KindRegistry([new AdapterDescriptor('shop', [
            new EntryPointKind('route', 'route', 10, true, SelectorSyntax::MethodPath, '"METHOD /path", e.g. "GET /orders"'),
            new EntryPointKind('page', 'page', 20, true, SelectorSyntax::AreaPath, '"[area:]path", e.g. "web:orders/list"'),
            new EntryPointKind('job', 'job', 30, false, SelectorSyntax::Name, 'nightly'),
        ], [], ['web'], 'package', '^[a-z]+$', 'shop')]);

        self::assertSame(['route', 'page', 'job', 'entry_point', 'event', 'symbol', 'view', 'module'], Selector::kinds($kinds));
        self::assertSame('ep:route:*:/orders/*', Selector::parse('route', '/orders/*', 1, $kinds)->glob);
        self::assertSame('ep:page:web:orders/list', Selector::parse('page', 'web:orders/list', 1, $kinds)->glob);
        self::assertTrue(Selector::parse('job', 'nightly', 1, $kinds)->selectsEntryPoints());
        self::assertTrue(Selector::parse('entry_point', 'ep:job:x', 1, $kinds)->selectsEntryPoints());

        foreach ([['route', 'orders', 'route "orders" must be "METHOD /path", e.g. "GET /orders"'], ['rest', '/V1/x', 'unknown selector "rest"; use one of: route, page, job, entry_point']] as [$kind, $value, $message]) {
            try {
                Selector::parse($kind, $value, 1, $kinds);
                self::fail('Expected: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAViewIsANameInTheAdaptersViewPathsOrAPath(): void
    {
        $shop = static fn(array $viewPaths): KindRegistry => new KindRegistry([new AdapterDescriptor('shop', [], [], [], 'package', '^[a-z]+$', 'shop', viewPaths: array_values(array_map(strval(...), $viewPaths)))]);
        $kinds = $shop(['views/{name}.html', 'pages/{name}.*', 'vendor/{namespace}/{name}.html']);

        $view = Selector::parse('view', 'posts.show', 3, $kinds);
        self::assertSame('views/posts/show.html|pages/posts/show.*', $view->glob);
        self::assertFalse($view->selectsEntryPoints());
        self::assertTrue($view->matches('views/posts/show.html'));
        self::assertTrue($view->matches('Pages/Posts/Show.vue'), 'matching ignores case');
        self::assertFalse($view->matches('views/posts/show.html.bak'));
        self::assertTrue(Selector::parse('view', 'posts.*', 1, $kinds)->matches('views/posts/partials/meta.html'));
        self::assertSame('vendor/blog/post.html', Selector::parse('view', 'blog::post', 1, $kinds)->glob);
        self::assertSame('views/a/b.html', Selector::parse('view', '/views/a/b.html', 1, $kinds)->glob, 'a path is taken as it is');
        self::assertSame('views/a/b.html', Selector::parse('view', 'views/a/b.html', 1, $shop([]))->glob);

        foreach ([['posts.show', 'view "posts.show" must be a file path'], ['blog::post', 'view "blog::post" must be a file path'], ['a b', 'must not contain spaces']] as [$value, $message]) {
            try {
                Selector::parse('view', $value, 1, $shop([]));
                self::fail('Expected: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
