<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexService;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:build', description: 'Build or update the dependency index for a revision')]
final class IndexBuildCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision to index', 'HEAD')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Discard the cached index and build from scratch')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for another process writing the index', (string) IndexService::DEFAULT_LOCK_TIMEOUT)
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
        $this->setHelp(<<<'HELP'
            Indexes the PHP files and framework configuration of a revision (read from Git, never
            the working tree) into <cache-dir>/index.sqlite. Unchanged files reuse the facts of
            earlier builds, and an identical revision reuses its whole snapshot. Adapters (Magento)
            then derive modules, the effective DI configuration per area and entry points.

              <info>qa-impact index:build --repo=. --rev=HEAD</info>
              <info>qa-impact index:build --repo=. --rev=origin/main --rebuild</info>

            Exit code 5: another process held the index lock longer than --lock-timeout.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->formatOption($input);
        $timeout = self::lockTimeout($input);
        $service = $this->indexService($config = $this->loadConfig($input), $output);
        $revision = $service->resolve($this->stringOption($input, 'rev') ?? 'HEAD');

        $result = $service->build($revision, $timeout, true === $input->getOption('rebuild'));

        if ('json' === $format) {
            $output->write(Json::encode($result), false, OutputInterface::OUTPUT_RAW);

            return ExitCode::Complete->value;
        }

        $output->writeln(OutputFormatter::escape(\sprintf(
            'Snapshot %s of %s (%s) complete: %d files, %d PHP (%d parsed, %d reused%s%s), %d symbols, %d edges, %d unresolved, vendor: %s, %.2f s',
            $result->snapshot->id,
            $revision->ref,
            $revision->short(),
            $result->files,
            $result->extracted,
            $result->parsed,
            $result->reused,
            $result->parseErrorFiles > 0 ? ', ' . $result->parseErrorFiles . ' with parse errors' : '',
            $result->skippedFiles > 0 ? ', ' . $result->skippedFiles . ' skipped as too large' : '',
            $result->symbols,
            $result->edges,
            $result->unresolved,
            $result->snapshot->vendorState . ([] === $result->snapshot->vendorSkipped ? '' : \sprintf(' (%d package(s) at another version not indexed)', \count($result->snapshot->vendorSkipped))),
            $result->seconds,
        )));
        foreach ($result->adapters as $id => $summary) {
            if (0 === $summary->moduleCount() && [] === $summary->components) {
                continue;
            }
            $list = static fn(array $counts): string => implode(', ', array_map(static fn(string $k, int $n): string => "{$n} {$k}", array_keys($counts), $counts)) ?: 'none';
            $output->writeln(OutputFormatter::escape(\sprintf(
                '%s: %d modules (%s)%s; relations: %s; entry points: %s; %d issue(s)%s',
                $id,
                $summary->moduleCount(),
                $list($summary->modules),
                [] === $summary->components ? '' : ', ' . $list($summary->components),
                $list($summary->edges),
                $list($summary->entryPoints),
                array_sum($summary->issues),
                $result->reusedSnapshot ? '' : \sprintf(' (derived in %.2f s)', $result->deriveSeconds),
            )));
        }
        if ($result->reusedSnapshot) {
            $output->writeln('An identical snapshot was already indexed; nothing was parsed.');
        }
        $output->writeln(OutputFormatter::escape(\sprintf('Index: %s, peak memory %.1f MB', $config->cacheDir(), $result->peakMemoryMb)), OutputInterface::VERBOSITY_VERBOSE);

        return ExitCode::Complete->value;
    }

    public static function lockTimeout(InputInterface $input): float
    {
        $raw = $input->getOption('lock-timeout');
        if (!is_numeric($raw) || (float) $raw < 0) {
            throw new InvalidInputException('--lock-timeout must be a number of seconds (0 or more).');
        }

        return (float) $raw;
    }

    private function formatOption(InputInterface $input): string
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }

        return $format;
    }
}
