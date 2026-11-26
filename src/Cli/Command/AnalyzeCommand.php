<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Scenario\CatalogLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'analyze', description: 'Trace a change to the entry points it can affect, with evidence')]
final class AnalyzeCommand extends ComparisonCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Write qa-impact.json and qa-impact.md into this directory')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for another process writing the index', (string) IndexService::DEFAULT_LOCK_TIMEOUT);
        $this->getDefinition()->getOption('format')->setDefault('markdown');
        $this->setHelp(<<<'HELP'
            Maps the change to PHP symbols and configuration, then traces backwards through the index
            (calls, di.xml preferences per area, plugins, observers …) to REST routes, controllers,
            cron jobs, consumers and GraphQL fields. Every hop cites rev, path and line.

              <info>qa-impact analyze --repo=. --base=v1 --head=v2 --out=qa-impact-out</info>
              <info>qa-impact analyze --repo=. --mr --target=origin/main --format=json</info>

            Scenario catalogs (scenarios.catalogs in qa-impact.yml, or --set scenarios.catalogs=qa/a.yml,qa/b.yml)
            turn the result into a QA checklist: scenarios to run, and a question for every reached
            entry point no scenario covers. Without a catalog every entry point gets a question.

            Without --out, the report is printed (--format=markdown, the default, or json).
            Exit code 3: the result is partial (see "partial_reasons"); the files are still written.
            HELP);
    }

    protected function format(InputInterface $input): string
    {
        $format = $this->stringOption($input, 'format') ?? 'markdown';
        if (!\in_array($format, ['markdown', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use markdown or json.', $format));
        }

        return $format;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->format($input);
        $timeout = IndexBuildCommand::lockTimeout($input);
        $config = $this->loadConfig($input);
        // An invalid catalog fails before any analysis work (exit 2, every error as file:line).
        $catalog = CatalogLoader::fromConfig($config);
        $changes = $this->detectChanges($input, $config);
        $depth = $config->get('analysis.max_depth');
        $fanout = $config->get('analysis.max_fanout');
        \assert(\is_int($depth) && \is_int($fanout));

        $result = (new ImpactAnalyzer(IndexService::forConfig($config), $depth, $fanout))->analyze($changes, $timeout, catalog: $catalog);
        $exit = $result->isPartial() ? ExitCode::Partial->value : ExitCode::Complete->value;

        $out = $this->stringOption($input, 'out');
        if (null !== $out) {
            $paths = JsonWriter::write($result, $out);
            $output->writeln(OutputFormatter::escape(\sprintf(
                'QA Impact %s..%s: %s, %d entry point(s), %d changed symbol(s), %d scenario(s) to run, %d entry point(s) without a scenario',
                $changes->base->short(),
                $changes->head->short(),
                $result->isPartial() ? 'PARTIAL' : 'complete',
                \count(array_unique(array_map(static fn($r): string => $r->entryPoint->id, $result->reached))),
                \count($result->symbols),
                \count($result->scenarios),
                \count($result->uncovered),
            )));
            $output->writeln(OutputFormatter::escape('Wrote ' . $paths['json']));
            $output->writeln(OutputFormatter::escape('Wrote ' . $paths['markdown']));

            return $exit;
        }

        $json = JsonWriter::encode($result);
        if ('json' === $format) {
            $output->write($json, false, OutputInterface::OUTPUT_RAW);
        } else {
            $document = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
            \assert(\is_array($document));
            $output->write((new MarkdownRenderer())->render($document), false, OutputInterface::OUTPUT_RAW);
        }

        return $exit;
    }
}
