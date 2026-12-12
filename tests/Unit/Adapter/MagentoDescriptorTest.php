<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Adapter\Magento\Area;
use QaImpact\Adapter\Magento\MagentoDescriptor;
use QaImpact\Impact\ImpactGraph;
use QaImpact\Impact\ImpactTracer;
use QaImpact\Impact\SeedBuilder;
use QaImpact\Report\Labels;
use QaImpact\Scenario\Selector;

/**
 * The Magento descriptor says exactly what the core hard-codes in v0.1. Until the core reads the
 * descriptor (v0.2 stages L1.2 and L1.3), these tests keep the two in agreement; the parity goldens
 * then guard the behaviour.
 */
final class MagentoDescriptorTest extends TestCase
{
    private const string GOLDEN_INDEX = __DIR__ . '/../../Fixtures/parity/index';
    private const string RESULT_SCHEMA = __DIR__ . '/../../../resources/schema/qa-impact-result.v1.json';

    private AdapterDescriptor $descriptor;

    protected function setUp(): void
    {
        $this->descriptor = MagentoDescriptor::create();
    }

    public function testEntryPointKindsFollowTheReportOrderAndLabels(): void
    {
        $registry = new KindRegistry([$this->descriptor]);

        self::assertSame(Labels::KIND_ORDER, array_map(static fn(EntryPointKind $k): string => $k->id, $registry->entryPointKinds()));
        foreach ($registry->entryPointKinds() as $kind) {
            self::assertSame($kind->label, Labels::entryPoint('ep:' . $kind->id . ':a:b')[0], $kind->id);
            self::assertSame($kind->twoPartName ? 'a b' : 'a:b', Labels::entryPoint('ep:' . $kind->id . ':a:b')[1], $kind->id);
            foreach ($kind->specialNames as $name => $explanation) {
                self::assertSame(\sprintf('frontend %s (%s)', $name, $explanation), Labels::entryPoint('ep:' . $kind->id . ':frontend:' . $name)[1]);
            }
        }
    }

    public function testEntryPointKindsAreTheSelectorsAndTheResultSchemaKinds(): void
    {
        $ids = array_keys($this->descriptor->entryPointKinds);
        sort($ids);

        $selectors = array_values(array_diff(Selector::ENTRY_POINT_KINDS, ['entry_point']));
        sort($selectors);
        self::assertSame($selectors, $ids);

        $schema = json_decode((string) file_get_contents(self::RESULT_SCHEMA), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($schema));
        $enum = $schema['properties']['entry_points']['items']['properties']['kind']['enum'];
        \assert(\is_array($enum));
        sort($enum);
        self::assertSame($enum, $ids);
    }

    public function testEachKindsSelectorExampleIsAccepted(): void
    {
        foreach ($this->descriptor->entryPointKinds as $kind) {
            // The last quoted value of the hint, or the hint itself when it is a bare value.
            $example = preg_match_all('/"([^"]+)"/', $kind->selectorExample, $m) > 0 ? $m[1][\count($m[1]) - 1] : $kind->selectorExample;
            self::assertSame($kind->id, Selector::parse($kind->id, $example, 1)->kind);
        }
        self::assertSame(1, preg_match('/' . $this->descriptor->componentPattern . '/', $this->descriptor->componentExample));
        self::assertSame('module', Selector::parse('module', $this->descriptor->componentExample, 1)->kind);
    }

    public function testOnlyLayoutPagesTargetAClass(): void
    {
        self::assertSame(['layout'], array_keys(array_filter($this->descriptor->entryPointKinds, static fn(EntryPointKind $k): bool => $k->targetsClass)));
        self::assertSame([], array_keys(array_filter($this->descriptor->entryPointKinds, static fn(EntryPointKind $k): bool => $k->compareDefinition)));
    }

    public function testEdgeRolesAreWhatTheTracerHardCodes(): void
    {
        $registry = new KindRegistry([$this->descriptor]);
        $structural = self::constant(ImpactGraph::class, 'STRUCTURAL');
        $lifts = self::constant(ImpactTracer::class, 'LIFTS');

        // Not followed as callers: bindings and aliases (the rest of STRUCTURAL is PHP: extends, implements, uses_trait).
        self::assertSame(['di_preference', 'virtual_type'], $registry->edgeKindsWith(EdgeRole::Binding, EdgeRole::Alias));
        self::assertSame(['extends', 'implements', 'uses_trait'], array_values(array_diff($structural, $registry->edgeKindsWith(EdgeRole::Binding, EdgeRole::Alias))));
        // Lifted to the type (dispatch mode): bindings, with PHP's extends and implements.
        self::assertSame(['di_preference'], array_values(array_intersect($lifts, $registry->edgeKindsWith(EdgeRole::Binding))));
        self::assertSame(['plugin'], $registry->edgeKindsWith(EdgeRole::Interception));
        self::assertSame(['observer'], $registry->edgeKindsWith(EdgeRole::Subscription));
        self::assertSame(['creates_block'], $registry->edgeKindsWith(EdgeRole::Creates));

        $configuration = self::constant(SeedBuilder::class, 'CONFIG_KINDS');
        sort($configuration);
        self::assertSame($configuration, $registry->configurationEdgeKinds());
    }

    public function testEveryKindInTheParityGoldensIsDeclared(): void
    {
        $edges = [];
        $entryPoints = [];
        foreach (glob(self::GOLDEN_INDEX . '/*.txt') ?: [] as $file) {
            foreach (file($file, \FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $fields = explode("\t", $line);
                match ($fields[0]) {
                    'derived_edge' => $edges[$fields[2]] = true,
                    'entry_point' => $entryPoints[$fields[4]] = true,
                    default => null,
                };
            }
        }

        self::assertNotEmpty($edges);
        self::assertSame([], array_values(array_diff(array_keys($edges), array_keys($this->descriptor->edgeKinds))));
        self::assertSame([], array_values(array_diff(array_keys($entryPoints), array_keys($this->descriptor->entryPointKinds))));
    }

    public function testAreasAreMagentosAreas(): void
    {
        self::assertSame(Area::AREAS, $this->descriptor->areas);
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function constant(string $class, string $name): array
    {
        $value = (new \ReflectionClassConstant($class, $name))->getValue();
        \assert(\is_array($value));

        return array_values(array_map('strval', $value));
    }
}
