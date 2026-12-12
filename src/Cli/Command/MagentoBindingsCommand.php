<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Php\SymbolId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'magento:bindings', description: 'Show the effective DI configuration of a class or interface per area')]
final class MagentoBindingsCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument('type', InputArgument::REQUIRED, 'Class or interface, e.g. "Magento\Catalog\Api\ProductRepositoryInterface"')
            ->addOption('area', null, InputOption::VALUE_REQUIRED, 'Only this area: ' . implode(', ', Area::AREAS));
        $this->setHelp(<<<'HELP'
            The preference, plugins, virtual types and entry points of a type, after merging di.xml of
            every enabled module in load order: global first, then each area's own di.xml on top.
            "inherited" marks an area that uses the global declaration.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = SymbolId::classLike((string) $input->getArgument('type'));
        $onlyArea = $this->stringOption($input, 'area');
        if (null !== $onlyArea && !\in_array($onlyArea, Area::AREAS, true)) {
            throw new InvalidInputException(\sprintf('Unknown --area "%s"; use one of %s.', $onlyArea, implode(', ', Area::AREAS)));
        }
        $areas = null === $onlyArea ? Area::AREAS : [$onlyArea];
        [$reader, $revision, $snapshot] = $this->openSnapshot($input, $output);

        $around = $reader->derivedEdges($snapshot, null, $type->key);
        $methods = $reader->derivedEdges($snapshot, ['plugin'], null, $type->key . '::');

        $preferences = self::perArea(array_filter($around, static fn(IndexedEdge $e): bool => 'di_preference' === $e->kind && $e->source->key === $type->key), $areas);
        $implements = self::grouped(array_filter($around, static fn(IndexedEdge $e): bool => 'di_preference' === $e->kind && $e->target->key === $type->key), static fn(IndexedEdge $e): string => $e->source->display, $areas);
        $virtualTypes = self::grouped(array_filter($around, static fn(IndexedEdge $e): bool => 'virtual_type' === $e->kind), static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display, $areas);
        $plugins = self::grouped(array_filter($around, static fn(IndexedEdge $e): bool => 'plugin' === $e->kind && $e->source->key === $type->key), static fn(IndexedEdge $e): string => $e->target->display . '  ' . self::pluginName($e), $areas);
        $usedAsPlugin = self::grouped(array_filter($around, static fn(IndexedEdge $e): bool => 'plugin' === $e->kind && $e->target->key === $type->key), static fn(IndexedEdge $e): string => $e->source->display . '  ' . self::pluginName($e), $areas);
        $intercepted = self::grouped($methods, static fn(IndexedEdge $e): string => $e->source->display . ' → ' . $e->target->display . ('inferred' === $e->strength->value ? ' (inherited by subtype)' : ''), $areas);
        $arguments = $reader->configFacts($snapshot, ['argument'], $type->display);
        $entryPoints = array_values(array_filter($reader->entryPoints($snapshot), static fn(EntryPoint $ep): bool => str_starts_with($ep->target->key, $type->key . '::')));

        if ('json' === $this->format($input)) {
            $this->writeJson($output, [
                'rev' => $revision,
                'type' => $type->display,
                'preferences' => (object) array_map(static fn(?IndexedEdge $e): ?array => null === $e ? null : ['type' => $e->target->display, 'location' => $e->location, 'via' => $e->via], $preferences),
                'preferred_for' => $implements,
                'virtual_types' => $virtualTypes,
                'plugins' => $plugins,
                'intercepted_methods' => $intercepted,
                'used_as_plugin_on' => $usedAsPlugin,
                'object_arguments' => array_map(static fn(array $a): array => ['argument' => $a['fact']->name, 'class' => $a['fact']->value, 'area' => $a['fact']->area, 'location' => $a['location']], $arguments),
                'entry_points' => $entryPoints,
            ]);

            return ExitCode::Complete->value;
        }

        $this->line($output, \sprintf('%s %s', $type->display, self::header($revision)));
        $this->line($output, 'Preference per area:');
        foreach ($preferences as $area => $edge) {
            $this->line($output, null === $edge
                ? \sprintf('  %-12s (none)', $area)
                : \sprintf('  %-12s → %s  %s:%d%s', $area, $edge->target->display, $edge->location->path, $edge->location->startLine, null === $edge->via ? '' : '  (' . $edge->via . ')'));
        }
        $sections = [
            'Preferred for' => $implements,
            'Virtual types' => $virtualTypes,
            'Plugins on this type' => $plugins,
            'Intercepted methods' => $intercepted,
            'Used as a plugin on' => $usedAsPlugin,
        ];
        foreach ($sections as $title => $rows) {
            if ([] === $rows) {
                continue;
            }
            $this->line($output, $title . ':');
            foreach ($rows as $row) {
                $this->line($output, \sprintf('  %s  [%s]  %s', $row['label'], implode(', ', $row['areas']), $row['location']));
            }
        }
        if ([] !== $arguments) {
            $this->line($output, 'Object arguments (evidence only, not traced):');
            foreach ($arguments as $a) {
                $this->line($output, \sprintf('  %s = %s  [%s]  %s:%d', $a['fact']->name, $a['fact']->value, $a['fact']->area, $a['location']->path, $a['location']->startLine));
            }
        }
        if ([] !== $entryPoints) {
            $this->line($output, 'Entry points targeting it:');
            foreach ($entryPoints as $ep) {
                $this->line($output, \sprintf('  %s → %s  %s:%d', $ep->id, $ep->target->display, $ep->location->path, $ep->location->startLine));
            }
        }

        return ExitCode::Complete->value;
    }

    /**
     * The edge effective in each area ("*" rows apply to every area); null when none.
     *
     * @param array<IndexedEdge> $edges
     * @param list<string>       $areas
     *
     * @return array<string, IndexedEdge|null>
     */
    private static function perArea(array $edges, array $areas): array
    {
        $result = array_fill_keys($areas, null);
        foreach ($edges as $edge) {
            foreach (Area::ALL === $edge->area ? $areas : [$edge->area] as $area) {
                if (\array_key_exists($area, $result)) {
                    $result[$area] = $edge;
                }
            }
        }

        return $result;
    }

    /**
     * Groups equal facts across areas: one row per label with the areas it applies in.
     *
     * @param array<IndexedEdge>             $edges
     * @param callable(IndexedEdge): string  $label
     * @param list<string>                   $areas
     *
     * @return list<array{label: string, areas: list<string>, location: string}>
     */
    private static function grouped(array $edges, callable $label, array $areas): array
    {
        $rows = [];
        foreach ($edges as $edge) {
            $applies = Area::ALL === $edge->area ? $areas : array_values(array_intersect([$edge->area], $areas));
            if ([] === $applies) {
                continue;
            }
            $key = $label($edge);
            $rows[$key] ??= ['label' => $key, 'areas' => [], 'location' => $edge->location->path . ':' . $edge->location->startLine];
            $rows[$key]['areas'] = array_values(array_unique([...$rows[$key]['areas'], ...$applies]));
        }
        foreach ($rows as &$row) {
            $row['areas'] = \count($row['areas']) === \count(Area::AREAS) ? ['all areas'] : array_values(array_intersect(Area::AREAS, $row['areas']));
        }
        unset($row);
        ksort($rows, \SORT_STRING);

        return array_values($rows);
    }

    private static function pluginName(IndexedEdge $edge): string
    {
        return 1 === preg_match('/plugin ([^,;( ]+)/', (string) $edge->via, $m) ? '(' . $m[1] . ')' : '';
    }
}
