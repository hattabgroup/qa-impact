<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Report;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Report\Labels;

final class LabelsTest extends TestCase
{
    public function testNamesMagentoEntryPoints(): void
    {
        $labels = Labels::builtIn();

        self::assertSame(['REST', 'GET /V1/carts/:cartId'], $labels->entryPoint('ep:rest:GET:/V1/carts/:cartId'));
        self::assertSame(['SOAP', 'Acme\Api\CartInterface::save'], $labels->entryPoint('ep:soap:Acme\Api\CartInterface::save'));
        self::assertSame(['HTTP', 'frontend checkout/cart/add'], $labels->entryPoint('ep:http:frontend:checkout/cart/add'));
        self::assertSame(['page layout', 'frontend default (every page)'], $labels->entryPoint('ep:layout:frontend:default'));
        self::assertSame(['cron', 'a:b'], $labels->entryPoint('ep:cron:a:b'));
    }

    public function testAKindNoAdapterDeclaresKeepsItsIdAndSortsLast(): void
    {
        $labels = Labels::builtIn();

        self::assertSame(['webhook', 'GET:/x'], $labels->entryPoint('ep:webhook:GET:/x'));
        self::assertSame([0, 11, 13], [$labels->kindRank('rest'), $labels->kindRank('cron'), $labels->kindRank('webhook')]);
    }

    public function testReadsLabelsNamesAndOrderFromTheDescriptors(): void
    {
        $labels = new Labels(new KindRegistry([new AdapterDescriptor('shop', [
            new EntryPointKind('job', 'scheduled job', 20, false, SelectorSyntax::Name, 'nightly', ['*' => 'every job']),
            new EntryPointKind('route', 'route', 10, true, SelectorSyntax::MethodPath, '"GET /x"'),
        ], [], [], 'package', '^[a-z]+$', 'shop')]));

        self::assertSame(['route', 'GET /orders/:id'], $labels->entryPoint('ep:route:GET:/orders/:id'));
        self::assertSame(['scheduled job', '* (every job)'], $labels->entryPoint('ep:job:*'));
        // Magento is not in this registry.
        self::assertSame(['rest', 'GET:/V1/x'], $labels->entryPoint('ep:rest:GET:/V1/x'));
        self::assertSame([0, 1, 2], [$labels->kindRank('route'), $labels->kindRank('job'), $labels->kindRank('rest')]);
    }

    public function testShortensSymbols(): void
    {
        self::assertSame('Adder::add()', Labels::shortSymbol('Acme\Cart\Model\Adder::add()'));
        self::assertSame('Adder', Labels::shortSymbol('Acme\Cart\Model\Adder'));
        self::assertSame('event:x', Labels::shortSymbol('event:x'));
    }
}
