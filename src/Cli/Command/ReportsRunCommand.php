<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Store\ReportStore;
use QaImpact\Store\RunKind;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Runs a report the dashboard's "Run a report" page asked for (Dashboard, docs/dashboard.md): the
 * page fetched the commits and claimed the run (ReportStore::startRun()), and this command runs
 * `analyze` on them, then stores the report. A branch is compared in merge-request mode; one commit
 * and a range are compared as an explicit pair.
 */
#[AsCommand(name: 'reports:run', description: 'Run a report the dashboard asked for: a branch, one commit or a range, kept in the store')]
final class ReportsRunCommand extends Command
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';

    protected function configure(): void
    {
        $this
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'The report store directory')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'The run, as <project>/<run id>');
        $this->setHelp(<<<'HELP'
            The dashboard's "Run a report" page starts this command in the background. It runs
            analyze on the commits the page recorded, in the project's folder: a branch against its
            target branch, one commit against its first parent, or a range between two commits. It
            keeps the report in the store with what was compared. Its output goes to the run's
            run.log.

              <info>qa-impact reports:run --store=/srv/qa-impact --run=shop/20261216T104200Z-44b6088ba0da</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeDir = $input->getOption('store');
        $name = $input->getOption('run');
        if (!\is_string($storeDir) || '' === $storeDir || !\is_string($name) || 1 !== preg_match('#^([^/]+)/([^/]+)$#', $name, $m)) {
            throw new InvalidInputException('--store=<directory> and --run=<project>/<run id> are required.');
        }
        [, $project, $id] = $m;
        $store = ReportStore::open($storeDir);
        $run = $store->runStatus($project, $id);
        if (null === $run || 'running' !== $run['state']) {
            throw new InvalidInputException(\sprintf('No running run %s in %s.', $name, $store->directory));
        }

        try {
            $output->writeln(OutputFormatter::escape(\sprintf('Running the report for %s (%s..%s) in %s…', $run['label'], substr($run['base'], 0, 7), substr($run['head'], 0, 7), $run['repository'])));
            $analyze = new Process([
                \PHP_BINARY, (string) realpath(self::BIN), 'analyze',
                '--repo=' . $run['repository'],
                ...(RunKind::Branch === $run['kind'] ? ['--mr', '--target=' . $run['target_head']] : ['--base=' . $run['base']]),
                '--head=' . $run['head'],
                '--out=' . $store->runFile($project, $id, 'out'),
                '--store=' . $store->directory, '--project=' . $project,
            ], $run['repository'], timeout: null);
            $analyze->run(static function (string $type, string $buffer) use ($output): void {
                $output->write(OutputFormatter::escape($buffer));
            });
            $code = $analyze->getExitCode() ?? ExitCode::InternalError->value;
            if (ExitCode::Complete->value !== $code && ExitCode::Partial->value !== $code) {
                $lines = array_values(array_filter(explode("\n", trim($analyze->getErrorOutput() . "\n" . $analyze->getOutput()))));
                throw new InvalidInputException(\sprintf('analyze exited with %d%s', $code, [] === $lines ? '.' : ': ' . end($lines)));
            }
            $report = $store->findRange($project, $run['kind']->mode()->value, $run['base'], $run['head'])
                ?? throw new InvalidInputException('analyze finished, but the report is not in the store; see the log.');
            $store->finishRun($project, $id, $report);
        } catch (\Throwable $e) {
            $store->failRun($project, $id, $e->getMessage());
            throw $e;
        }
        $output->writeln(OutputFormatter::escape(\sprintf('Stored as %s/%s.', $report->project, $report->id)));

        return ExitCode::Complete->value;
    }
}
