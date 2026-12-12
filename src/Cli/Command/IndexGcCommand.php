<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:gc', description: 'Delete old snapshots and the facts only they used')]
final class IndexGcCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('keep', 'k', InputOption::VALUE_REQUIRED, 'Number of most recently used snapshots to keep', '10')
            ->addOption('vacuum', null, InputOption::VALUE_NONE, 'Compact the database file afterwards')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for another process writing the index', (string) IndexService::DEFAULT_LOCK_TIMEOUT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $keep = $input->getOption('keep');
        if (!\is_string($keep) || 1 !== preg_match('/^\d+$/', $keep)) {
            throw new InvalidInputException('--keep must be a whole number (0 or more).');
        }
        $timeout = IndexBuildCommand::lockTimeout($input);

        $result = $this->indexService($this->loadConfig($input), $output)->collectGarbage((int) $keep, true === $input->getOption('vacuum'), $timeout);

        $output->writeln(\sprintf('Kept %d snapshot(s); deleted %d snapshot(s) and %d unused fact set(s).', $result['kept'], $result['snapshots'], $result['fact_sets']));

        return ExitCode::Complete->value;
    }
}
