<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexService;
use QaImpact\Php\SymbolId;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'index:callers', description: 'List the direct callers and references of a symbol at a revision')]
final class IndexCallersCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument('symbol', InputArgument::REQUIRED, 'e.g. "Acme\Pricing\Calculator::total()", "Acme\Pricing\Calculator", "Acme\f()"')
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Revision', 'HEAD')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait if the index must be built first', (string) IndexService::DEFAULT_LOCK_TIMEOUT)
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
        $this->setHelp('Builds the snapshot first when the revision is not indexed yet. Direct callers only; transitive impact comes with `analyze` (Stage 6).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }
        $symbol = SymbolId::fromDisplay((string) $input->getArgument('symbol'));
        $timeout = IndexBuildCommand::lockTimeout($input);

        $service = $this->indexService($this->loadConfig($input), $output);
        $revision = $service->resolve($this->stringOption($input, 'rev') ?? 'HEAD');
        $snapshot = $service->snapshotFor($revision, $timeout);
        $reader = $service->reader();
        $declarations = $reader->findSymbol($snapshot, $symbol->key);
        $callers = $reader->callersOf($snapshot, $symbol->key);

        if ('json' === $format) {
            $output->write(Json::encode(['rev' => $revision, 'symbol' => $symbol->display, 'declared_at' => $declarations, 'callers' => $callers]), false, OutputInterface::OUTPUT_RAW);

            return ExitCode::Complete->value;
        }

        $output->writeln(OutputFormatter::escape(\sprintf('%s at %s (%s)', $symbol->display, $revision->ref, $revision->short())));
        $output->writeln([] === $declarations ? 'Declared: not found in the index' : OutputFormatter::escape('Declared: ' . implode(', ', array_map(static fn($d): string => $d->location->path . ':' . $d->location->lines(), $declarations))));
        $output->writeln(\sprintf('%d direct caller(s)/reference(s):', \count($callers)));
        foreach ($callers as $edge) {
            $output->writeln(OutputFormatter::escape(\sprintf(
                '  %-13s %-8s %s%s  %s:%d%s',
                $edge->kind,
                $edge->strength->value,
                '*' === $edge->area ? '' : '[' . $edge->area . '] ',
                $edge->source->display,
                $edge->location->path,
                $edge->location->startLine,
                null === $edge->via ? '' : '  (via ' . $edge->via . ')',
            )));
        }

        return ExitCode::Complete->value;
    }
}
