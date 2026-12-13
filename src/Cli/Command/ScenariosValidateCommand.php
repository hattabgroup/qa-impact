<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Config\TargetRepository;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexReader;
use QaImpact\Index\IndexService;
use QaImpact\Index\Snapshot;
use QaImpact\Php\SymbolId;
use QaImpact\Scenario\Catalog;
use QaImpact\Scenario\CatalogIssue;
use QaImpact\Scenario\CatalogLoader;
use QaImpact\Scenario\Selector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'scenarios:validate', description: 'Check scenario catalogs (qa-scenarios.yml) for errors and for selectors that match nothing')]
final class ScenariosValidateCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument('catalogs', InputArgument::IS_ARRAY, 'Catalog files (default: scenarios.catalogs from the configuration)')
            ->addOption('rev', null, InputOption::VALUE_REQUIRED, 'Check selectors against the index of this revision', 'HEAD')
            ->addOption('syntax-only', null, InputOption::VALUE_NONE, 'Only check the files; do not build or read the index')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for another process writing the index', (string) IndexService::DEFAULT_LOCK_TIMEOUT);
        $this->setHelp(<<<'HELP'
            Errors (exit code 2, each as file:line): invalid YAML, unknown or missing keys, duplicate
            ids, unknown or malformed selectors, an expected outcome without an approved source.

            Warnings (exit code 0): a scenario without steps or expected outcomes, and a selector that
            matches nothing indexed at --rev (an entry point, symbol, event, view or module), which usually
            means a typo or code that moved.

              <info>qa-impact scenarios:validate --repo=. qa/checkout.yml qa/catalog.yml</info>
              <info>qa-impact scenarios:validate --repo=. --syntax-only</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->loadConfig($input);
        $cwd = (string) getcwd();
        $arguments = $input->getArgument('catalogs');
        $paths = \is_array($arguments) && [] !== $arguments
            ? array_map(static fn(mixed $p): string => TargetRepository::absolutize((string) $p, $cwd), $arguments)
            : array_values(array_filter((array) $config->get('scenarios.catalogs'), 'is_string'));
        if ([] === $paths) {
            throw new InvalidInputException('No scenario catalog: pass the files, or set scenarios.catalogs in qa-impact.yml.');
        }

        $catalog = (new CatalogLoader($config->repository->root))->load(array_values($paths));
        $warnings = $catalog->warnings;
        $checked = null;
        if (true !== $input->getOption('syntax-only')) {
            $service = $this->indexService($config, $output);
            $revision = $service->resolve($this->stringOption($input, 'rev') ?? 'HEAD');
            $snapshot = $service->build($revision, IndexBuildCommand::lockTimeout($input))->snapshot;
            $warnings = [...$warnings, ...$this->unmatchedSelectors($catalog, $service->reader(), $snapshot)];
            $checked = $revision->ref . ' (' . $revision->short() . ')';
        }
        usort($warnings, static fn(CatalogIssue $a, CatalogIssue $b): int => strcmp($a->sortKey(), $b->sortKey()));

        $retired = \count($catalog->scenarios) - \count($catalog->active());
        $output->writeln(OutputFormatter::escape(\sprintf(
            'Catalog OK: %d scenario(s)%s in %d file(s)%s, %d warning(s)',
            \count($catalog->scenarios),
            $retired > 0 ? \sprintf(' (%d retired)', $retired) : '',
            \count($catalog->files),
            null === $checked ? '' : ', selectors checked against ' . $checked,
            \count($warnings),
        )));
        foreach ($warnings as $warning) {
            $output->writeln(OutputFormatter::escape('warning: ' . $warning));
        }

        return ExitCode::Complete->value;
    }

    /**
     * @return list<CatalogIssue>
     */
    private function unmatchedSelectors(Catalog $catalog, IndexReader $reader, Snapshot $snapshot): array
    {
        $entryPoints = array_map(static fn($ep): string => $ep->id, $reader->entryPoints($snapshot));
        $modules = array_map(static fn($c): string => $c->name, $reader->components($snapshot));
        $paths = null;
        $warnings = [];
        foreach ($catalog->active() as $scenario) {
            foreach ($scenario->selectors as $selector) {
                $found = match (true) {
                    $selector->selectsEntryPoints() => [] !== array_filter($entryPoints, $selector->matches(...)),
                    'module' === $selector->kind => [] !== array_filter($modules, $selector->matches(...)),
                    'event' === $selector->kind => self::eventExists($selector, $reader, $snapshot),
                    'view' === $selector->kind => [] !== array_filter($paths ??= $reader->paths($snapshot), $selector->matches(...)),
                    default => $reader->hasSymbolLike($snapshot, $selector->glob) || (!str_contains($selector->glob, '::') && $reader->hasSymbolLike($snapshot, $selector->glob . '::*')),
                };
                if (!$found) {
                    $warnings[] = new CatalogIssue($scenario->file, $selector->line, \sprintf('selector "%s" matches no %s indexed at %s', $selector->text(), self::what($selector), substr($snapshot->commit, 0, 7)), $scenario->id);
                }
            }
        }

        return $warnings;
    }

    private static function eventExists(Selector $selector, IndexReader $reader, Snapshot $snapshot): bool
    {
        if (str_contains($selector->glob, '*')) {
            return true; // a pattern over event names cannot be looked up; it is matched during analysis
        }
        $event = SymbolId::fromDisplay($selector->glob);

        return [] !== $reader->callersOf($snapshot, $event->key) || [] !== $reader->edgesFrom($snapshot, $event->key);
    }

    private static function what(Selector $selector): string
    {
        return match (true) {
            $selector->selectsEntryPoints() => 'entry point',
            'module' === $selector->kind => 'module',
            'event' === $selector->kind => 'event dispatch or observer',
            'view' === $selector->kind => 'file',
            default => 'symbol',
        };
    }
}
