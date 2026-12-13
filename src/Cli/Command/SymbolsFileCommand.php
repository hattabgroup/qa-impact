<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Git\RevisionResolver;
use QaImpact\Php\FileAnalysis;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'symbols:file', description: 'Show the symbols, references and unresolved calls of one PHP file at a revision')]
final class SymbolsFileCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument('path', InputArgument::REQUIRED, 'Repository-relative path of the PHP file')
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision to read the file from (never the working tree)', 'HEAD')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }
        $path = ltrim((string) $input->getArgument('path'), '/');
        $config = $this->loadConfig($input);
        $revision = (new RevisionResolver(new GitRunner($config->repository->root)))->resolve($this->stringOption($input, 'rev') ?? 'HEAD');

        $blobs = new BlobReader($config->repository->root);
        $code = str_contains($path, "\n") ? null : $blobs->read($revision->commit . ':' . $path);
        $blobs->close();
        if (null === $code) {
            throw new InvalidInputException(\sprintf('No file "%s" at %s (%s).', $path, $revision->ref, $revision->short()));
        }

        $analysis = $this->indexSettings($config, $output, $revision->commit)->phpAnalyzer()->analyze($code, $revision->commit, $path);

        if ('json' === $format) {
            $output->write(Json::encode($analysis), false, OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($analysis, $output);
        }

        return ExitCode::Complete->value;
    }

    private function writeText(FileAnalysis $analysis, OutputInterface $output): void
    {
        $output->writeln(OutputFormatter::escape(\sprintf('%s at %s', $analysis->path, substr($analysis->rev, 0, 7))));

        foreach ($analysis->parseErrors as $error) {
            $output->writeln(OutputFormatter::escape(\sprintf('  parse error  line %d  %s', $error->line, $error->message)));
        }

        $output->writeln('Symbols:');
        foreach ($analysis->symbols as $symbol) {
            $output->writeln(OutputFormatter::escape(\sprintf('  %-10s %s  :%d-%d', $symbol->kind->value, $symbol->id->display, $symbol->startLine, $symbol->endLine)));
        }

        $output->writeln('References:');
        foreach ($analysis->references as $ref) {
            $output->writeln(OutputFormatter::escape(\sprintf(
                '  :%-4d %-13s %-8s %s -> %s%s',
                $ref->line,
                $ref->kind->value,
                $ref->strength->value,
                $ref->source->display,
                $ref->target->display,
                null === $ref->via ? '' : '  (via ' . $ref->via . ')',
            )));
        }

        $output->writeln('Unresolved:');
        foreach ($analysis->unresolved as $item) {
            $output->writeln(OutputFormatter::escape(\sprintf('  :%-4d %-22s %s  in %s', $item->line, $item->reason->value, $item->expression, $item->source->display)));
        }
    }
}
