<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Git\BlobReader;
use QaImpact\Php\ChangedSymbolMapper;
use QaImpact\Php\ChangedSymbols;
use QaImpact\Php\SymbolChangeKind;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'symbols:changed', description: 'List the PHP classes, methods and functions that changed between two revisions')]
final class SymbolsChangedCommand extends ComparisonCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->setHelp(<<<'HELP'
            Maps changed lines to the PHP symbols that contain them, on the correct side of the diff
            (removed code is located at the base revision, new code at the head revision).

              <info>qa-impact symbols:changed --repo=. --base=v1 --head=v2</info>
              <info>qa-impact symbols:changed --repo=. --mr --target=origin/main --format=json</info>

            Changes: added, removed, signature_changed, body_changed, formatting_only,
            class_level, file_level, moved. Files that fail to parse are listed, not guessed.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $config = $this->loadConfig($input);
        $changeSet = $this->detectChanges($input, $config);
        $blobs = new BlobReader($config->repository->root);

        try {
            $settings = $this->indexSettings($config, $output, $changeSet->head->commit);
            $result = (new ChangedSymbolMapper($blobs, $settings->php, $settings->phpAnalyzer()))->map($changeSet);
        } finally {
            $blobs->close();
        }

        if ('json' === $format) {
            $output->write(Json::encode($result), false, OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($result, $output);
        }

        return ExitCode::Complete->value;
    }

    private function writeText(ChangedSymbols $result, OutputInterface $output): void
    {
        $this->writeHeader($result->changeSet, $output);

        if ([] === $result->changes) {
            $output->writeln('No PHP symbols changed.');
        }

        $rows = [];
        foreach ($result->changes as $change) {
            $where = SymbolChangeKind::Moved === $change->change && null !== $change->base && null !== $change->head
                ? \sprintf('base %s  ->  head %s', $change->base, $change->head)
                : $change->side() . ' ' . $change->primaryLocation();
            $rows[] = [$change->change->value, $change->kind->value, $change->symbol->display, $where];
        }
        $widths = [0, 0, 0];
        foreach ($rows as $row) {
            for ($i = 0; $i < 3; ++$i) {
                $widths[$i] = max($widths[$i], mb_strlen($row[$i]));
            }
        }
        foreach ($rows as $row) {
            $line = '';
            for ($i = 0; $i < 3; ++$i) {
                $line .= $row[$i] . str_repeat(' ', $widths[$i] - mb_strlen($row[$i]) + 2);
            }
            $output->writeln(OutputFormatter::escape($this->printable($line . $row[3])));
        }

        if ([] !== $result->parseErrors) {
            $output->writeln(\sprintf('<comment>Not classified, parse errors (%d):</comment>', \count($result->parseErrors)));
            foreach ($result->parseErrors as $error) {
                $output->writeln(OutputFormatter::escape('  ' . $this->printable((string) $error['location']) . '  ' . $error['message']));
            }
        }

        if ([] !== $result->skipped) {
            $output->writeln(OutputFormatter::escape(\sprintf(
                'Not analysed as PHP (%d): %s',
                \count($result->skipped),
                implode(', ', array_map(fn(array $s): string => $this->printable($s['path']) . ' (' . $s['reason'] . ')', $result->skipped)),
            )));
        }

        foreach ($result->changeSet->warnings as $warning) {
            $output->writeln('<comment>Warning:</comment> ' . OutputFormatter::escape($warning));
        }
    }
}
