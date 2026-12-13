<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EdgeKind;
use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\SelectorSyntax;

final class KindRegistryTest extends TestCase
{
    public function testMergesAdaptersInReportOrder(): void
    {
        $registry = new KindRegistry([
            self::descriptor('one', [self::kind('job', 70), self::kind('api', 10)], [new EdgeKind('binding', EdgeRole::Binding, true)], ['web', 'console']),
            self::descriptor('two', [self::kind('page', 40), self::kind('task', 70)], [new EdgeKind('binding', EdgeRole::Binding, true), new EdgeKind('listener', EdgeRole::Subscription)], ['console', 'queue']),
        ]);

        self::assertSame(['api', 'page', 'job', 'task'], array_map(static fn(EntryPointKind $k): string => $k->id, $registry->entryPointKinds()));
        self::assertSame('page', $registry->entryPointKind('page')?->id);
        self::assertNull($registry->entryPointKind('unknown'));
        self::assertSame(['binding', 'listener'], $registry->edgeKindsWith(EdgeRole::Binding, EdgeRole::Subscription));
        self::assertSame(['binding'], $registry->configurationEdgeKinds());
        self::assertSame(EdgeRole::Subscription, $registry->edgeKind('listener')?->role);
        self::assertSame(['web', 'console', 'queue'], $registry->areas());
    }

    public function testTwoAdaptersCannotShareAnEntryPointKind(): void
    {
        $this->expectExceptionMessage('The adapters one and two both declare the entry point kind "job".');
        new KindRegistry([self::descriptor('one', [self::kind('job', 1)]), self::descriptor('two', [self::kind('job', 2)])]);
    }

    public function testTwoAdaptersShareAnEdgeKindOnlyWithTheSameRole(): void
    {
        $this->expectExceptionMessage('The adapter two declares the edge kind "binding" differently from another adapter.');
        new KindRegistry([
            self::descriptor('one', [], [new EdgeKind('binding', EdgeRole::Binding)]),
            self::descriptor('two', [], [new EdgeKind('binding', EdgeRole::Alias)]),
        ]);
    }

    public function testRejectsInvalidDescriptions(): void
    {
        foreach ([
            'Entry point kind "Job" must match' => static fn() => self::kind('Job', 1),
            'Edge kind "my-edge" must match' => static fn() => new EdgeKind('my-edge', EdgeRole::Call),
            'one declares the entry point kind "job" twice' => static fn() => self::descriptor('one', [self::kind('job', 1), self::kind('job', 2)]),
            'one lists "*" as an area' => static fn() => self::descriptor('one', [], [], ['*']),
            'one declares the entry point kind "symbol", a name scenario catalogs keep' => static fn() => self::descriptor('one', [self::kind('symbol', 1)]),
        ] as $message => $make) {
            try {
                $make();
                self::fail('Expected: ' . $message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testTheBuiltInRegistryKnowsEveryShippedAdapter(): void
    {
        $registry = KindRegistry::builtIn();

        self::assertSame(['magento', 'laravel'], array_map(static fn(AdapterDescriptor $d): string => $d->adapter, $registry->descriptors));
        self::assertSame('REST', $registry->entryPointKind('rest')?->label);
        self::assertSame('route', $registry->entryPointKind('route')?->label);
        self::assertSame($registry, KindRegistry::builtIn());
    }

    private static function kind(string $id, int $rank): EntryPointKind
    {
        return new EntryPointKind($id, strtoupper($id), $rank, false, SelectorSyntax::Name, 'name');
    }

    /**
     * @param list<EntryPointKind> $kinds
     * @param list<EdgeKind>       $edges
     * @param list<string>         $areas
     */
    private static function descriptor(string $adapter, array $kinds, array $edges = [], array $areas = []): AdapterDescriptor
    {
        return new AdapterDescriptor($adapter, $kinds, $edges, $areas, 'package', '^[a-z*]+$', 'shop');
    }
}
