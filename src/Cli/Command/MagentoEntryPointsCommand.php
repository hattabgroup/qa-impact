<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Index\Derived\EntryPoint;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'magento:entry-points', description: 'List the technical entry points (REST, controllers, cron, consumers, GraphQL) at a revision')]
final class MagentoEntryPointsCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'Only one kind: rest, soap, http, graphql, cron, consumer')
            ->addOption('module', null, InputOption::VALUE_REQUIRED, 'Only entry points declared by this module');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$reader, $revision, $snapshot] = $this->openSnapshot($input, $output);
        $module = $this->stringOption($input, 'module');
        $entryPoints = array_values(array_filter(
            $reader->entryPoints($snapshot, $this->stringOption($input, 'kind')),
            static fn(EntryPoint $ep): bool => null === $module || $module === $ep->module,
        ));

        if ('json' === $this->format($input)) {
            $this->writeJson($output, ['rev' => $revision, 'entry_points' => $entryPoints]);

            return ExitCode::Complete->value;
        }

        $this->line($output, \sprintf('%d entry point(s) %s', \count($entryPoints), self::header($revision)));
        foreach ($entryPoints as $ep) {
            $this->line($output, \sprintf('  %-50s %-8s %s  %s:%d%s', $ep->id, $ep->strength->value, $ep->target->display, $ep->location->path, $ep->location->startLine, null === $ep->via ? '' : '  (' . $ep->via . ')'));
        }

        return ExitCode::Complete->value;
    }
}
