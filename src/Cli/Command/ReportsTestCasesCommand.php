<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Result\JsonWriter;
use QaImpact\Store\ReportStore;
use QaImpact\TestCases\Generator;
use QaImpact\TestCases\Renderer;
use QaImpact\TestCases\Settings;
use QaImpact\TestCases\Writer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'reports:test-cases', description: 'Write test cases for a stored report with an AI model, and save them in the report')]
final class ReportsTestCasesCommand extends Command
{
    /**
     * @param Writer|null $writer for tests; null: the one the environment configures (Settings)
     */
    public function __construct(private readonly ?Writer $writer = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'The report store directory')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'The report, as <project>/<report id>')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'Replace the test cases the report already has')
            ->addOption('claimed', null, InputOption::VALUE_NONE, 'Used by the dashboard, which has marked the generation as started');
        $this->setHelp(<<<'HELP'
            Sends the report's details and a fixed system prompt to an AI model, checks the test cases
            it writes, and saves them in the report's folder as test-cases.json, .md and .csv. The
            dashboard's "Generate test cases" button runs this command.

              <info>qa-impact reports:test-cases --store=/srv/qa-impact --report=shop/20261208T091500Z-44b6088ba0da</info>

            The provider comes from environment variables: QA_IMPACT_AI_PROVIDER (anthropic, the
            default, or openai-compatible), QA_IMPACT_AI_MODEL, QA_IMPACT_AI_BASE_URL,
            QA_IMPACT_AI_API_KEY or ANTHROPIC_API_KEY. See docs/test-cases.md.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeDir = $input->getOption('store');
        $name = $input->getOption('report');
        if (!\is_string($storeDir) || '' === $storeDir || !\is_string($name) || 1 !== preg_match('#^([^/]+)/([^/]+)$#', $name, $m)) {
            throw new InvalidInputException('--store=<directory> and --report=<project>/<report id> are required.');
        }
        $store = ReportStore::open($storeDir);
        $report = $store->find($m[1], $m[2]);
        if (null === $report) {
            throw new InvalidInputException(\sprintf('No report %s in %s.', $name, $store->directory));
        }

        $claimed = (bool) $input->getOption('claimed');
        if (!$claimed) {
            if ($report->hasTestCases && !$input->getOption('replace')) {
                throw new InvalidInputException(\sprintf('%s already has test cases. Pass --replace to write new ones in their place.', $name));
            }
            if (!$store->startTestCases($report)) {
                throw new InvalidInputException(\sprintf('Test cases for %s are being generated already.', $name));
            }
        }

        try {
            $writer = $this->writer;
            if (null === $writer) {
                $settings = Settings::fromEnvironment();
                $problem = $settings->providerProblem();
                if (null !== $problem) {
                    throw new InvalidInputException($problem);
                }
                $writer = $settings->writer();
            }
            $document = json_decode((string) @file_get_contents($store->file($report, JsonWriter::JSON_FILE)), true);
            if (!\is_array($document)) {
                throw new InvalidInputException('The report file is missing from the store or is not valid JSON.');
            }
            $output->writeln(OutputFormatter::escape(\sprintf('Writing test cases for %s with %s…', $name, $writer->provider())));
            $testCases = (new Generator($writer))->generate($report, $document);
            $store->saveTestCases(
                $report,
                json_encode($testCases, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n",
                Renderer::markdown($testCases),
                Renderer::csv($testCases),
            );
        } catch (\Throwable $e) {
            $store->failTestCases($report, $e->getMessage());
            throw $e;
        }

        $generator = (array) $testCases['generator'];
        $output->writeln(OutputFormatter::escape(\sprintf(
            'Saved %d test case(s) from %s in %s.',
            \count((array) $testCases['test_cases']),
            \is_string($generator['model'] ?? null) ? $generator['model'] : '?',
            \dirname($store->file($report, ReportStore::TEST_CASES_JSON)),
        )));

        return ExitCode::Complete->value;
    }
}
