<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Report\Labels;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The entry points of any framework, grouped by kind in report order, with the labels of the
 * adapters in use (v0.2 stage L1.9). `magento:entry-points` stays as it was.
 */
#[AsCommand(name: 'entry-points', description: 'List the entry points (routes, API endpoints, jobs, commands …) of the adapters in use at a revision')]
final class EntryPointsCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'Only one entry point kind of the adapters in use, e.g. rest or cron')
            ->addOption('component', null, InputOption::VALUE_REQUIRED, 'Only entry points declared by this component, e.g. a Magento module');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$reader, $revision, $snapshot, $service] = $this->openSnapshot($input, $output);
        $kinds = KindRegistry::of($service->settings()->adapters);
        $kind = $this->stringOption($input, 'kind');
        if (null !== $kind && null === $kinds->entryPointKind($kind)) {
            throw new InvalidInputException(\sprintf(
                'Unknown --kind "%s". The adapters in use (%s) declare: %s.',
                $kind,
                implode(', ', array_map(static fn($d): string => $d->adapter, $kinds->descriptors)),
                implode(', ', array_map(static fn(EntryPointKind $k): string => $k->id, $kinds->entryPointKinds())),
            ));
        }
        $component = $this->stringOption($input, 'component');
        $labels = new Labels($kinds);
        $entryPoints = array_values(array_filter(
            $reader->entryPoints($snapshot, $kind),
            static fn(EntryPoint $ep): bool => null === $component || $component === $ep->module,
        ));
        usort($entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$labels->kindRank($a->kind), $a->id] <=> [$labels->kindRank($b->kind), $b->id]);

        if ('json' === $this->format($input)) {
            $this->writeJson($output, [
                'rev' => $revision,
                'kinds' => array_map(static fn(EntryPointKind $k): array => ['id' => $k->id, 'label' => $k->label], $kinds->entryPointKinds()),
                'entry_points' => $entryPoints,
            ]);

            return ExitCode::Complete->value;
        }

        $this->line($output, \sprintf('%d entry point(s) %s', \count($entryPoints), self::header($revision)));
        $groups = [];
        foreach ($entryPoints as $ep) {
            $groups[$ep->kind][] = $ep;
        }
        foreach ($groups as $group) {
            $this->line($output, '');
            $this->line($output, \sprintf('%s (%d)', $labels->entryPoint($group[0]->id)[0], \count($group)));
            foreach ($group as $ep) {
                $this->line($output, \sprintf('  %-50s %-8s %s  %s:%d%s', $ep->id, $ep->strength->value, $ep->target->display, $ep->location->path, $ep->location->startLine, null === $ep->via ? '' : '  (' . $ep->via . ')'));
            }
        }

        return ExitCode::Complete->value;
    }
}
