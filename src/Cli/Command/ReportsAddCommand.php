<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\GitRunner;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Store\CommitLog;
use QaImpact\Store\ReportStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'reports:add', description: 'Add a saved qa-impact.json to a report store, for the dashboard')]
final class ReportsAddCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('json', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Result documents written by analyze (qa-impact.json)')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'The report store directory (created if missing)')
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'The project name the reports are filed under (default: the --repo directory name)')
            ->addOption('repo', 'r', InputOption::VALUE_REQUIRED, 'The analysed Git repository, to store the commit messages too (optional)');
        $this->setHelp(<<<'HELP'
            Back-fills a report store with reports kept elsewhere, e.g. downloaded CI artifacts.
            analyze --store does the same for new reports. The Markdown report is rendered again from
            the JSON. With --repo, the commit messages are stored too, so the dashboard finds the
            report by message; without it, only by commit hash and merge request title.

              <info>qa-impact reports:add artifacts/*/qa-impact.json --store=/srv/qa-impact --repo=. --project=shop</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeDir = $input->getOption('store');
        if (!\is_string($storeDir) || '' === $storeDir) {
            throw new InvalidInputException('--store=<directory> is required.');
        }
        $repo = $input->getOption('repo');
        $repo = \is_string($repo) && '' !== $repo ? $repo : null;
        $project = $input->getOption('project');
        $project = \is_string($project) && '' !== $project ? $project : (null === $repo ? null : ReportStore::projectName((string) realpath($repo)));
        if (null === $project) {
            throw new InvalidInputException('Pass --project=<name> (or --repo, whose directory name is the default).');
        }
        if (null !== $repo && !is_dir($repo)) {
            throw new InvalidInputException(\sprintf('Repository not found: %s', $repo));
        }

        $store = ReportStore::create($storeDir);
        $paths = $input->getArgument('json');
        foreach (\is_array($paths) ? $paths : [] as $path) {
            $path = (string) $path;
            $json = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
            if (false === $json) {
                throw new InvalidInputException(\sprintf('Result document not found or not readable: %s', $path));
            }
            $document = json_decode($json, true);
            if (!\is_array($document)) {
                throw new InvalidInputException(\sprintf('%s is not valid JSON.', $path));
            }
            $commits = [];
            if (null !== $repo) {
                try {
                    $commits = CommitLog::read(new GitRunner($repo), $document);
                } catch (\Throwable $e) {
                    $output->writeln(OutputFormatter::escape(\sprintf('Warning: %s: the commit messages are not stored (%s).', $path, $e->getMessage())));
                }
            }
            $report = $store->add($project, $json, (new MarkdownRenderer())->render($document), $commits);
            $output->writeln(OutputFormatter::escape(\sprintf('Stored %s as %s/%s', $path, $report->project, $report->id)));
        }

        return ExitCode::Complete->value;
    }
}
