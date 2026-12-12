<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:issues', description: 'List what adapters could not resolve or ignored at a revision')]
final class IndexIssuesCommand extends SnapshotCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('code', null, InputOption::VALUE_REQUIRED, 'Only issues with this code, e.g. module_not_found');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$reader, $revision, $snapshot] = $this->openSnapshot($input, $output);
        $issues = $reader->issues($snapshot, $this->stringOption($input, 'code'));
        $parseErrors = $reader->parseErrors($snapshot);

        if ('json' === $this->format($input)) {
            $this->writeJson($output, ['rev' => $revision, 'issues' => $issues, 'parse_errors' => $parseErrors]);

            return ExitCode::Complete->value;
        }

        $this->line($output, \sprintf('%d issue(s), %d parse error(s) %s', \count($issues), \count($parseErrors), self::header($revision)));
        foreach ($issues as $issue) {
            $this->line($output, \sprintf('  %-28s %s%s', $issue->code, $issue->message, '' === $issue->path ? '' : '  ' . $issue->path . ':' . $issue->line));
        }
        foreach ($parseErrors as $error) {
            $this->line($output, \sprintf('  %-28s %s  %s:%d', 'parse_error', $error['message'], $error['path'], $error['line']));
        }

        return ExitCode::Complete->value;
    }
}
