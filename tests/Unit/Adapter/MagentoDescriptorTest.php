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
use QaImpact\Scenario\Selector;

/**
 * The Magento descriptor says exactly what v0.1 hard-coded. Labels, report order and scenario
 * selectors (v0.2 stage L1.2) and the tracer's edge roles and areas (L1.3) read it, so their v0.1
 * values are pinned here. Until the result schema reads it too (L1.8), these tests keep the two in
 * agreement; the parity goldens guard the behaviour.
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

    public function testEntryPointKindsKeepTheV01ReportOrderAndLabels(): void
    {
        $registry = new KindRegistry([$this->descriptor]);

        self::assertSame(
            ['rest' => 'REST', 'soap' => 'SOAP', 'graphql' => 'GraphQL', 'http' => 'HTTP', 'layout' => 'page layout', 'consumer' => 'consumer', 'cron' => 'cron', 'cli' => 'bin/magento command'],
            array_column(array_map(static fn(EntryPointKind $k): array => [$k->id, $k->label], $registry->entryPointKinds()), 1, 0),
        );
        self::assertSame(['rest', 'http', 'layout'], array_keys(array_filter($this->descriptor->entryPointKinds, static fn(EntryPointKind $k): bool => $k->twoPartName)));
        self::assertSame(['default' => 'every page'], $this->descriptor->entryPointKinds['layout']->specialNames);
    }

    public function testEntryPointKindsAreTheResultSchemaKinds(): void
    {
        // The 1.1 kinds, and cli (0.2.4), which a 1.2 document may use (ADR 0005).
        $ids = array_values(array_diff(array_keys($this->descriptor->entryPointKinds), ['cli']));
        sort($ids);

        $schema = json_decode((string) file_get_contents(self::RESULT_SCHEMA), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($schema));
        $enum = $schema['then']['properties']['entry_points']['items']['properties']['kind']['enum'];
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

    public function testEdgeRolesKeepWhatTheV01TracerHardCoded(): void
    {
        $registry = new KindRegistry([$this->descriptor]);

        // Not followed as callers, with PHP's extends, implements and uses_trait.
        self::assertSame(['di_preference', 'virtual_type'], $registry->edgeKindsWith(EdgeRole::Binding, EdgeRole::Alias));
        // Lifted to the bound type (dispatch mode), with PHP's extends and implements.
        self::assertSame(['di_preference'], $registry->edgeKindsWith(EdgeRole::Binding));
        self::assertSame(['plugin'], $registry->edgeKindsWith(EdgeRole::Interception));
        self::assertSame(['observer'], $registry->edgeKindsWith(EdgeRole::Subscription));
        self::assertSame(['creates_block', 'ui_data_provider'], $registry->edgeKindsWith(EdgeRole::Creates));
        self::assertSame(['di_preference', 'observer', 'plugin', 'virtual_type'], $registry->configurationEdgeKinds());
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
}
