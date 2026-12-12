<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Git\RevisionResolver;
use QaImpact\Git\TreeLister;
use QaImpact\Index\IndexSettings;
use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Parses every PHP file of a revision and reports totals. Used to evaluate the parser on a real
 * code base (Stage 3 spike) and to measure how much of it static analysis can resolve.
 */
#[AsCommand(name: 'symbols:scan', description: 'Parse every PHP file at a revision and report symbol, reference and parse-error totals')]
final class SymbolsScanCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision to scan', 'HEAD')
            ->addOption('path', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these path prefixes, e.g. --path=app/code')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }
        $paths = array_values(array_filter((array) $input->getOption('path'), 'is_string'));

        $config = $this->loadConfig($input);
        $git = new GitRunner($config->repository->root);
        $revision = (new RevisionResolver($git))->resolve($this->stringOption($input, 'rev') ?? 'HEAD');

        $php = IndexSettings::fromConfig($config)->php;
        $started = hrtime(true);
        $files = array_values(array_filter(
            (new TreeLister($git))->files($revision->commit, $paths),
            static fn(array $f): bool => '120000' !== $f['mode'] && $php->isPhp($f['path']),
        ));

        $analyzer = new PhpFileAnalyzer();
        $blobs = new BlobReader($config->repository->root);
        $stats = ['files' => 0, 'bytes' => 0, 'symbols' => [], 'references' => [], 'strength' => [], 'unresolved' => []];
        $errors = [];

        foreach ($files as $file) {
            $code = $blobs->read($file['blob']) ?? '';
            $analysis = $analyzer->analyze($code, $revision->commit, $file['path']);
            ++$stats['files'];
            $stats['bytes'] += \strlen($code);
            foreach ($analysis->parseErrors as $error) {
                $errors[] = ['path' => $file['path'], 'line' => $error->line, 'message' => $error->message];
            }
            foreach ($analysis->symbols as $symbol) {
                $stats['symbols'][$symbol->kind->value] = ($stats['symbols'][$symbol->kind->value] ?? 0) + 1;
            }
            foreach ($analysis->references as $reference) {
                $stats['references'][$reference->kind->value] = ($stats['references'][$reference->kind->value] ?? 0) + 1;
                $stats['strength'][$reference->strength->value] = ($stats['strength'][$reference->strength->value] ?? 0) + 1;
            }
            foreach ($analysis->unresolved as $item) {
                $stats['unresolved'][$item->reason->value] = ($stats['unresolved'][$item->reason->value] ?? 0) + 1;
            }
        }
        $blobs->close();

        foreach (['symbols', 'references', 'strength', 'unresolved'] as $group) {
            ksort($stats[$group]);
        }
        $report = [
            'rev' => $revision,
            'paths' => $paths,
            'files' => $stats['files'],
            'bytes' => $stats['bytes'],
            'files_with_parse_errors' => \count(array_unique(array_column($errors, 'path'))),
            'symbols' => $stats['symbols'],
            'references' => $stats['references'],
            'reference_strength' => $stats['strength'],
            'unresolved' => $stats['unresolved'],
            'parse_errors' => $errors,
            'seconds' => round((hrtime(true) - $started) / 1e9, 2),
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ];

        if ('json' === $format) {
            $output->write(Json::encode($report), false, OutputInterface::OUTPUT_RAW);

            return ExitCode::Complete->value;
        }

        $output->writeln(OutputFormatter::escape(\sprintf(
            'Scanned %d PHP files (%.1f MB) at %s (%s) in %.2f s, peak memory %.1f MB',
            $report['files'],
            $report['bytes'] / 1048576,
            $revision->ref,
            $revision->short(),
            $report['seconds'],
            $report['peak_memory_mb'],
        )));
        foreach (['symbols' => 'Symbols', 'references' => 'References', 'reference_strength' => 'Strength', 'unresolved' => 'Unresolved'] as $key => $label) {
            $counts = $report[$key];
            $output->writeln(\sprintf('%-11s %d  %s', $label . ':', array_sum($counts), OutputFormatter::escape(json_encode($counts, \JSON_THROW_ON_ERROR))));
        }
        $output->writeln(\sprintf('Parse errors: %d file(s)', $report['files_with_parse_errors']));
        foreach ($errors as $error) {
            $output->writeln(OutputFormatter::escape(\sprintf('  %s:%d  %s', $error['path'], $error['line'], $error['message'])));
        }

        return ExitCode::Complete->value;
    }
}
