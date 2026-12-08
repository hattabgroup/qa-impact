<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\Store\StoredReport;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'reports:list', description: 'List or search the reports in a report store')]
final class ReportsListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'The report store directory')
            ->addOption('search', null, InputOption::VALUE_REQUIRED, 'Commit hash prefix, commit message, merge request title or reference, project, environment (every word must match)', '')
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'Only this project')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Only this environment')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Only complete or partial reports')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many reports, newest first', '20')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'table or json', 'table');
        $this->setHelp(<<<'HELP'
            The same search as the dashboard's:

              <info>qa-impact reports:list --store=/srv/qa-impact --search=44b6088</info>
              <info>qa-impact reports:list --store=/srv/qa-impact --search="cart price" --environment=dev --format=json</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $string = static fn(string $name): ?string => \is_string($input->getOption($name)) && '' !== $input->getOption($name) ? $input->getOption($name) : null;
        $storeDir = $string('store') ?? throw new InvalidInputException('--store=<directory> is required.');
        $format = $string('format') ?? 'table';
        if (!\in_array($format, ['table', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use table or json.', $format));
        }
        $limit = $string('limit') ?? '20';
        if (1 !== preg_match('/^[1-9]\d*$/', $limit) || (int) $limit > ReportQuery::MAX_LIMIT) {
            throw new InvalidInputException(\sprintf('--limit must be a whole number from 1 to %d.', ReportQuery::MAX_LIMIT));
        }

        $found = ReportStore::open($storeDir)->search(new ReportQuery(
            search: $string('search') ?? '',
            project: $string('project'),
            environment: $string('environment'),
            status: $string('status'),
            limit: (int) $limit,
        ));

        if ('json' === $format) {
            $output->write(Json::encode([
                'total' => $found['total'],
                'reports' => array_map(static fn(StoredReport $r): array => $r->toArray(), $found['reports']),
            ]), false, OutputInterface::OUTPUT_RAW);

            return ExitCode::Complete->value;
        }
        if ([] === $found['reports']) {
            $output->writeln('No report matches.');

            return ExitCode::Complete->value;
        }
        $table = new Table($output);
        $table->setHeaders(['Report', 'Environment', 'Commits', 'Status', 'Entry points', 'Scenarios', 'Without scenario']);
        foreach ($found['reports'] as $report) {
            $table->addRow([
                OutputFormatter::escape($report->project . '/' . $report->id),
                OutputFormatter::escape($report->environment ?? '-'),
                substr($report->base, 0, 7) . '..' . substr($report->head, 0, 7),
                $report->status,
                $report->entryPoints,
                $report->scenarios,
                $report->uncovered,
            ]);
        }
        $table->render();
        $output->writeln(\sprintf('%d of %d report(s)', \count($found['reports']), $found['total']));

        return ExitCode::Complete->value;
    }
}
