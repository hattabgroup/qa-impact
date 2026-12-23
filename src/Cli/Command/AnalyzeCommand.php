<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Change\ChangeSet;
use QaImpact\Ci\Deployment;
use QaImpact\Ci\MrAttribution;
use QaImpact\Cli\ExitCode;
use QaImpact\Config\Config;
use QaImpact\Coverage\PhpunitXmlCoverage;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\ChangeDetector;
use QaImpact\Git\GitRunner;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Report\DebugBundle;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\JsonWriter;
use QaImpact\Scenario\CatalogLoader;
use QaImpact\Store\CommitLog;
use QaImpact\Store\ReportStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'analyze', description: 'Trace a change to the entry points it can affect, with evidence')]
final class AnalyzeCommand extends ComparisonCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Write qa-impact.json and qa-impact.md into this directory')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for another process writing the index', (string) IndexService::DEFAULT_LOCK_TIMEOUT)
            ->addOption('deployed', null, InputOption::VALUE_NONE, 'Deployment mode: compare the previously deployed revision (--state-file, else --base) with --head, split by merge request')
            ->addOption('state-file', null, InputOption::VALUE_REQUIRED, 'Deployment mode: file holding the last deployed commit; read for the base, rewritten with --head once the report is written')
            ->addOption('environment', null, InputOption::VALUE_REQUIRED, 'Deployment mode: the environment name shown in the report, e.g. dev')
            ->addOption('debug-bundle', null, InputOption::VALUE_OPTIONAL, 'Also write a zip to attach to a report of an inaccurate finding (default: ' . DebugBundle::DEFAULT_FILE . ' in --out, else in the current directory)', false)
            ->addOption('include-sources', null, InputOption::VALUE_NONE, 'Debug bundle: also include the changed files and the files the evidence cites (your code: check you may share it)')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Also keep the report in this report store, for the dashboard (created if missing)')
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'With --store: the project name the report is filed under (default: the repository directory name)');
        $this->getDefinition()->getOption('format')->setDefault('markdown');
        $this->setHelp(<<<'HELP'
            Maps the change to PHP symbols and configuration, then traces backwards through the index
            (calls, di.xml preferences per area, plugins, observers …) to REST routes, controllers,
            cron jobs, consumers and GraphQL fields. Every hop cites rev, path and line.

              <info>qa-impact analyze --repo=. --base=v1 --head=v2 --out=qa-impact-out</info>
              <info>qa-impact analyze --repo=. --mr --target=origin/main --format=json</info>
              <info>qa-impact analyze --repo=. --deployed --environment=dev --state-file=/var/lib/qa-impact/dev --head=$SHA --out=out</info>

            Deployment mode (--deployed) compares the last deployed commit, read from --state-file
            (or --base when the file does not exist yet), with --head. A --head that is an ancestor
            of it is a rollback. The report lists each merge request in the range with the entry
            points and scenarios its own files lead to. Once the report is written, --head is stored
            in --state-file for the next deployment.

            Scenario catalogs (scenarios.catalogs in qa-impact.yml, or --set scenarios.catalogs=qa/a.yml,qa/b.yml)
            turn the result into a QA checklist: scenarios to run, and a question for every reached
            entry point no scenario covers. Without a catalog every entry point gets a question.

            Test coverage of the head commit (tests.coverage_xml, a phpunit --coverage-xml directory;
            --set tests.coverage_xml=build/coverage-xml) also links the tests that executed changed
            code, including code the static trace cannot follow. See docs/test-coverage.md.

            Without --out, the report is printed (--format=markdown, the default, or json).
            Exit code 3: the result is partial (see "partial_reasons"); the files are still written.

            A finding looks wrong? --debug-bundle also writes a zip with the result, the resolved
            configuration and the versions of QA Impact, PHP and Git, to attach to an issue
            (--include-sources adds the files involved). See docs/reporting-inaccurate-findings.md.

            --store=<dir> also keeps the report, with the commits it covers, in a report store that
            `qa-impact dashboard` shows and searches (see docs/dashboard.md). A report that cannot be
            stored only gives a warning.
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
        // So does an unreadable test coverage report.
        $coverageXml = $config->get('tests.coverage_xml');
        $testCoverage = \is_string($coverageXml) ? PhpunitXmlCoverage::load($coverageXml) : null;
        $deployed = true === $input->getOption('deployed');
        $stateFile = $this->stringOption($input, 'state-file');
        $environment = $this->stringOption($input, 'environment');
        if (!$deployed && (null !== $stateFile || null !== $environment)) {
            throw new InvalidInputException('--state-file and --environment are only used with --deployed.');
        }
        $bundle = $this->bundleFile($input);
        if (null === $bundle && true === $input->getOption('include-sources')) {
            throw new InvalidInputException('--include-sources is only used with --debug-bundle.');
        }
        $store = $this->stringOption($input, 'store');
        $project = $this->stringOption($input, 'project');
        if (null !== $project && (null === $store || 1 !== preg_match(ReportStore::PROJECT_PATTERN, $project))) {
            throw new InvalidInputException(null === $store ? '--project is only used with --store.' : \sprintf('Invalid --project "%s": use letters, digits, ".", "_" and "-" (at most 100).', $project));
        }
        $changes = $deployed ? $this->deployedChanges($input, $config, $stateFile) : $this->detectChanges($input, $config);
        $depth = $config->get('analysis.max_depth');
        $fanout = $config->get('analysis.max_fanout');
        \assert(\is_int($depth) && \is_int($fanout));

        $result = (new ImpactAnalyzer($this->indexService($config, $output, $changes->head->commit), $depth, $fanout))->analyze($changes, $timeout, catalog: $catalog, testCoverage: $testCoverage);
        if ($deployed) {
            $result = $result->withDeployment(new Deployment($environment, (new MrAttribution(new GitRunner($config->repository->root)))->attribute($result->changeSet)));
        }
        $exit = $result->isPartial() ? ExitCode::Partial->value : ExitCode::Complete->value;
        if (null !== $bundle) {
            $this->writeBundle($bundle, JsonWriter::encode($result), $config, $input, $output);
        }

        $out = $this->stringOption($input, 'out');
        if (null !== $out) {
            $paths = JsonWriter::write($result, $out);
            $output->writeln(OutputFormatter::escape(\sprintf(
                'QA Impact %s%s..%s%s: %s, %d entry point(s), %d changed symbol(s), %d scenario(s) to run, %d entry point(s) without a scenario',
                null === $result->deployment ? '' : (null === $environment ? '' : $environment . ' ') . $changes->mode->value . ' ',
                $changes->base->short(),
                $changes->head->short(),
                null === $result->deployment ? '' : \sprintf(' (%d merge request(s) or push(es))', \count($result->deployment->deliveries)),
                $result->isPartial() ? 'PARTIAL' : 'complete',
                \count(array_unique(array_map(static fn($r): string => $r->entryPoint->id, $result->reached))),
                \count($result->symbols),
                \count($result->scenarios),
                \count($result->uncovered),
            )));
            $output->writeln(OutputFormatter::escape('Wrote ' . $paths['json']));
            $output->writeln(OutputFormatter::escape('Wrote ' . $paths['markdown']));
            $this->storeReport($store, $project, JsonWriter::encode($result), $config, $output);
            $this->recordDeployment($stateFile, $changes, $output);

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
        $this->storeReport($store, $project, $json, $config, $output);
        $this->recordDeployment($stateFile, $changes, $output);

        return $exit;
    }

    /** The debug bundle's path: the --debug-bundle value, else the default name in --out or the current directory. */
    private function bundleFile(InputInterface $input): ?string
    {
        $value = $input->getOption('debug-bundle');
        if (false === $value) {
            return null;
        }
        if (\is_string($value) && '' !== $value) {
            return $value;
        }

        return rtrim($this->stringOption($input, 'out') ?? '.', '/') . '/' . DebugBundle::DEFAULT_FILE;
    }

    private function writeBundle(string $file, string $json, Config $config, InputInterface $input, OutputInterface $output): void
    {
        $sources = true === $input->getOption('include-sources');
        $command = array_values(array_map(strval(...), \is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []));
        $written = DebugBundle::write($file, $json, $config, $command, $sources);
        // stderr: stdout may be the JSON or Markdown report itself.
        $output = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $output->writeln(OutputFormatter::escape(\sprintf(
            'Wrote debug bundle %s (%s). Check it before you share it.',
            $file,
            $sources ? $written['sources'] . ' source file(s)' : 'no source files; add them with --include-sources',
        )));
    }

    /** Keeps the report in the report store; a failure is only a warning (the report itself is written). */
    private function storeReport(?string $store, ?string $project, string $json, Config $config, OutputInterface $output): void
    {
        if (null === $store) {
            return;
        }
        // stderr: stdout may be the JSON or Markdown report itself.
        $output = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $root = $config->repository->root;
        try {
            $document = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
            \assert(\is_array($document));
            try {
                $commits = CommitLog::read(new GitRunner($root), $document);
            } catch (\Throwable $e) {
                $commits = [];
                $output->writeln(OutputFormatter::escape('Warning: the commit messages are not stored with the report (' . $e->getMessage() . ').'));
            }
            $report = ReportStore::create($store)->add($project ?? ReportStore::projectName($root), $json, (new MarkdownRenderer())->render($document), $commits);
            $output->writeln(OutputFormatter::escape(\sprintf('Stored the report as %s/%s in %s', $report->project, $report->id, $store)));
        } catch (\Throwable $e) {
            $output->writeln(OutputFormatter::escape(\sprintf('Warning: could not store the report in %s: %s', $store, $e->getMessage())));
        }
    }

    /**
     * The previously deployed commit (the state file, else --base) against --head.
     */
    private function deployedChanges(InputInterface $input, Config $config, ?string $stateFile): ChangeSet
    {
        if (true === $input->getOption('mr') || null !== $this->stringOption($input, 'target')) {
            throw new InvalidInputException('--deployed cannot be combined with --mr or --target.');
        }
        $previous = null === $stateFile ? null : self::readState($stateFile);
        $previous ??= self::realCommit($this->stringOption($input, 'base'));
        if (null === $previous) {
            throw new InvalidInputException(null === $stateFile
                ? '--deployed needs the previously deployed revision: pass --state-file=<file> or --base=<commit>.'
                : \sprintf('No deployment is recorded in %s yet; pass --base=<previously deployed commit> for this first run.', $stateFile));
        }
        $head = $this->stringOption($input, 'head') ?? 'HEAD';

        try {
            return ChangeDetector::forRepository($config->repository->root)->deployment($previous, $head);
        } catch (InvalidInputException $e) {
            throw new InvalidInputException($e->getMessage() . (null === $stateFile ? '' : \sprintf(' (The previous deployment was read from %s; after a force push, delete the file and pass --base.)', $stateFile)), $e);
        }
    }

    /** The commit a state file records, null when the file does not exist. */
    private static function readState(string $file): ?string
    {
        if (!file_exists($file)) {
            return null;
        }
        $content = @file_get_contents($file);
        if (false === $content || 1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', trim($content))) {
            throw new InvalidInputException(\sprintf('Deployment state file %s does not hold a commit SHA; delete it and pass --base.', $file));
        }

        return trim($content);
    }

    /** A revision, or null for none or Git's all-zero "no commit" (e.g. CI_COMMIT_BEFORE_SHA of a new branch). */
    private static function realCommit(?string $ref): ?string
    {
        return null === $ref || 1 === preg_match('/^0+$/', $ref) ? null : $ref;
    }

    /** Stores the deployed commit for the next run: written to a temporary file, then renamed. */
    private function recordDeployment(?string $stateFile, ChangeSet $changes, OutputInterface $output): void
    {
        if (null === $stateFile) {
            return;
        }
        // stderr: stdout may be the JSON or Markdown report itself.
        $output = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $directory = \dirname($stateFile);
        $temporary = $stateFile . '.' . getmypid() . '.tmp';
        if ((!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory))
            || false === @file_put_contents($temporary, $changes->head->commit . "\n")
            || !@rename($temporary, $stateFile)) {
            @unlink($temporary);
            $output->writeln(OutputFormatter::escape(\sprintf('Warning: could not record the deployed commit in %s; the next run will cover this range again.', $stateFile)));

            return;
        }
        $output->writeln(OutputFormatter::escape(\sprintf('Recorded deployed commit %s in %s', $changes->head->short(), $stateFile)));
    }
}
