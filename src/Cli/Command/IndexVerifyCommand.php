<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Index\IndexService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:verify', description: 'Check that the cached snapshot of a revision equals a clean rebuild')]
final class IndexVerifyCommand extends TargetCommand
{
    private const int MAX_DIFF_LINES = 20;

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision to verify', 'HEAD');
        $this->setHelp('Rebuilds the revision from scratch in a temporary index and compares the canonical dumps. Exit 0 when equivalent, 1 when they differ (a bug: please report it).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $service = IndexService::forConfig($this->loadConfig($input));
        $revision = $service->resolve($this->stringOption($input, 'rev') ?? 'HEAD');
        $result = $service->verify($revision);

        if ($result['equal']) {
            $output->writeln(\sprintf('Snapshot %d of %s (%s) equals a clean rebuild (%d dump lines, sha1 %s).', $result['cached']->id, OutputFormatter::escape($revision->ref), $revision->short(), $result['lines_cached'], substr($result['cached_hash'], 0, 12)));

            return ExitCode::Complete->value;
        }

        $error = $output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $error->writeln(\sprintf(
            '<error>[ERROR]</error> Snapshot %d of %s differs from a clean rebuild (%d dump lines cached, %d rebuilt). First differences:',
            $result['cached']->id,
            OutputFormatter::escape($revision->ref),
            $result['lines_cached'],
            $result['lines_fresh'],
        ));
        foreach (\array_slice($result['differences'], 0, self::MAX_DIFF_LINES) as $d) {
            $error->writeln(OutputFormatter::escape(\sprintf('  line %d  cached: %s', $d['line'], $d['cached'] ?? '(end)')));
            $error->writeln(OutputFormatter::escape(\sprintf('  line %d  fresh:  %s', $d['line'], $d['fresh'] ?? '(end)')));
        }

        return ExitCode::InternalError->value;
    }
}
