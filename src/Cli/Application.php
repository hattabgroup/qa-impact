<?php

declare(strict_types=1);

namespace QaImpact\Cli;

use QaImpact\Cli\Command\AnalyzeCommand;
use QaImpact\Cli\Command\ChangesCommand;
use QaImpact\Cli\Command\ConfigDumpCommand;
use QaImpact\Cli\Command\DashboardCommand;
use QaImpact\Cli\Command\EntryPointsCommand;
use QaImpact\Cli\Command\IndexBuildCommand;
use QaImpact\Cli\Command\IndexCallersCommand;
use QaImpact\Cli\Command\IndexGcCommand;
use QaImpact\Cli\Command\IndexIssuesCommand;
use QaImpact\Cli\Command\IndexStatusCommand;
use QaImpact\Cli\Command\IndexVerifyCommand;
use QaImpact\Cli\Command\LaravelBindingsCommand;
use QaImpact\Cli\Command\LaravelFilamentCommand;
use QaImpact\Cli\Command\LaravelRoutesCommand;
use QaImpact\Cli\Command\MagentoBindingsCommand;
use QaImpact\Cli\Command\MagentoEntryPointsCommand;
use QaImpact\Cli\Command\MagentoModulesCommand;
use QaImpact\Cli\Command\ReportRenderCommand;
use QaImpact\Cli\Command\ReportsAddCommand;
use QaImpact\Cli\Command\ReportsListCommand;
use QaImpact\Cli\Command\ReportsRunCommand;
use QaImpact\Cli\Command\ReportsTestCasesCommand;
use QaImpact\Cli\Command\ReproInitCommand;
use QaImpact\Cli\Command\ScenariosValidateCommand;
use QaImpact\Cli\Command\SymbolsChangedCommand;
use QaImpact\Cli\Command\SymbolsFileCommand;
use QaImpact\Cli\Command\SymbolsScanCommand;
use QaImpact\Config\ConfigLoader;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\QaImpactException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Exception\InvalidArgumentException as ConsoleInvalidArgument;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends ConsoleApplication
{
    public const string NAME = 'QA Impact';
    public const string VERSION = '0.2.4-dev';

    public function __construct(private readonly string $toolRoot)
    {
        parent::__construct(self::NAME, self::VERSION);

        // Turn PHP errors (TypeError, etc.) into exit code 1 instead of a fatal 255.
        $this->setCatchErrors(true);

        $loader = new ConfigLoader($toolRoot);
        $this->addCommands([
            new ConfigDumpCommand($loader),
            new AnalyzeCommand($loader),
            new ChangesCommand($loader),
            new SymbolsChangedCommand($loader),
            new SymbolsFileCommand($loader),
            new SymbolsScanCommand($loader),
            new IndexBuildCommand($loader),
            new IndexVerifyCommand($loader),
            new IndexStatusCommand($loader),
            new IndexCallersCommand($loader),
            new IndexGcCommand($loader),
            new IndexIssuesCommand($loader),
            new EntryPointsCommand($loader),
            new MagentoModulesCommand($loader),
            new MagentoBindingsCommand($loader),
            new MagentoEntryPointsCommand($loader),
            new LaravelRoutesCommand($loader),
            new LaravelBindingsCommand($loader),
            new LaravelFilamentCommand($loader),
            new ScenariosValidateCommand($loader),
            new ReportRenderCommand(),
            new ReproInitCommand(),
            new ReportsAddCommand(),
            new ReportsListCommand(),
            new ReportsTestCasesCommand(),
            new ReportsRunCommand(),
            new DashboardCommand(),
        ]);
    }

    public function toolRoot(): string
    {
        return $this->toolRoot;
    }

    protected function configureIO(InputInterface $input, OutputInterface $output): void
    {
        parent::configureIO($input, $output);

        // QA Impact never prompts: it must behave identically in a terminal and in CI.
        // (This also stops Symfony's "did you mean …?" prompt, which would exit 1 instead of 2.)
        $input->setInteractive(false);
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::doRun($input, $output);
        } catch (CommandNotFoundException|ConsoleInvalidArgument|MissingInputException|ConsoleRuntimeException $e) {
            // Unknown command/option or missing argument: a usage error, exit 2 (not 1).
            // InvalidOptionException extends Symfony's InvalidArgumentException; CommandNotFoundException
            // (and NamespaceNotFoundException) extend PHP's \InvalidArgumentException, hence listed separately.
            throw new InvalidInputException($e->getMessage(), $e);
        }
    }

    public function renderThrowable(\Throwable $e, OutputInterface $output): void
    {
        // Expected failures get a single grep-friendly line; -v shows the full Symfony rendering.
        if ($e instanceof QaImpactException && $output->getVerbosity() < OutputInterface::VERBOSITY_VERBOSE) {
            $output->writeln(\sprintf('<error>[ERROR]</error> %s', OutputFormatter::escape($e->getMessage())));

            return;
        }

        parent::renderThrowable($e, $output);
    }
}
