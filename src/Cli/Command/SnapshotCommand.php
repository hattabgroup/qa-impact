<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Change\Revision;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexReader;
use QaImpact\Index\IndexService;
use QaImpact\Index\Snapshot;
use QaImpact\Support\Json;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base for read-only queries over one revision's snapshot (built first when missing).
 */
abstract class SnapshotCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision', 'HEAD')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait if the index must be built first', (string) IndexService::DEFAULT_LOCK_TIMEOUT)
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    /**
     * @return array{IndexReader, Revision, Snapshot, IndexService}
     */
    protected function openSnapshot(InputInterface $input, OutputInterface $output): array
    {
        $this->format($input); // validate before doing any work
        $timeout = IndexBuildCommand::lockTimeout($input);
        $service = $this->indexService($this->loadConfig($input), $output);
        $revision = $service->resolve($this->stringOption($input, 'rev') ?? 'HEAD');
        $snapshot = $service->snapshotFor($revision, $timeout);

        return [$service->reader(), $revision, $snapshot, $service];
    }

    protected function format(InputInterface $input): string
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }

        return $format;
    }

    protected function writeJson(OutputInterface $output, mixed $data): void
    {
        $output->write(Json::encode($data), false, OutputInterface::OUTPUT_RAW);
    }

    protected function line(OutputInterface $output, string $text): void
    {
        $output->writeln(OutputFormatter::escape($text));
    }

    protected static function header(Revision $revision): string
    {
        return \sprintf('at %s (%s)', $revision->ref, $revision->short());
    }
}
