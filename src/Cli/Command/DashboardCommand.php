<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Store\ReportQuery;
use QaImpact\Store\ReportStore;
use QaImpact\TestCases\Settings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[AsCommand(name: 'dashboard', description: 'Serve the reports in a report store as a website, to browse and search')]
final class DashboardCommand extends Command
{
    public const string DEFAULT_LISTEN = '127.0.0.1:5555';
    private const string ROUTER = __DIR__ . '/../../../resources/dashboard/router.php';

    protected function configure(): void
    {
        $this
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'The report store directory (analyze --store); created if missing')
            ->addOption('listen', null, InputOption::VALUE_REQUIRED, 'Address and port to serve on; 0.0.0.0:5555 serves the whole network', self::DEFAULT_LISTEN)
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Requests served at the same time', '4');
        $this->setHelp(<<<'HELP'
            Lists the stored reports, newest first, and finds them by commit hash, commit message,
            merge request title or number. Each report opens with the commits it covers, and can be
            downloaded as JSON, Markdown or one HTML page.

              <info>qa-impact dashboard --store=/srv/qa-impact</info>
              <info>qa-impact dashboard --store=/srv/qa-impact --listen=0.0.0.0:5555</info>

            It runs PHP's built-in web server and has no login: serve it on an internal network only,
            or behind a reverse proxy that asks for one. See docs/dashboard.md.

            With QA_IMPACT_GENERATE_PASSWORD and an AI provider set in the environment, a report's
            page can also generate test cases for it. See docs/test-cases.md.

            With QA_IMPACT_GENERATE_PASSWORD and QA_IMPACT_DASHBOARD_REPOS (name=folder pairs), the
            "Run a report" page runs a report for a branch against main, dev or another target
            branch, for one commit, or from one commit, branch or tag to another. See
            docs/dashboard.md.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeDir = $input->getOption('store');
        if (!\is_string($storeDir) || '' === $storeDir) {
            throw new InvalidInputException('--store=<directory> is required.');
        }
        $listen = (string) $input->getOption('listen');
        if (1 !== preg_match('/^(\[[0-9a-fA-F:]+\]|[A-Za-z0-9.-]+):(\d{1,5})$/', $listen, $m) || (int) $m[2] < 1 || (int) $m[2] > 65535) {
            throw new InvalidInputException(\sprintf('Invalid --listen "%s"; use host:port, e.g. %s or 0.0.0.0:5555.', $listen, self::DEFAULT_LISTEN));
        }
        $workers = (string) $input->getOption('workers');
        if (1 !== preg_match('/^[1-9]\d?$/', $workers)) {
            throw new InvalidInputException('--workers must be a whole number from 1 to 99.');
        }

        $store = ReportStore::create($storeDir);
        $directory = (string) realpath($store->directory);
        $reports = $store->search(new ReportQuery(limit: 1))['total'];
        $output->writeln(OutputFormatter::escape(\sprintf('QA Impact dashboard on http://%s/ with %d report(s) from %s. Stop it with Ctrl+C.', $listen, $reports, $directory)));
        if (str_starts_with($listen, '0.0.0.0:') || str_starts_with($listen, '[::]:')) {
            $output->writeln('It has no login: anyone who can reach this port sees the reports.');
        }
        $testCases = Settings::fromEnvironment();
        $output->writeln(OutputFormatter::escape(null === $testCases->problem()
            ? \sprintf('Generate test cases: on, with %s (%s).', $testCases->modelName(), $testCases->destination())
            : 'Generate test cases: off. ' . $testCases->problem() . ' See docs/test-cases.md.'));
        $runs = RunSettings::fromEnvironment();
        $output->writeln(OutputFormatter::escape(null === $runs->problem()
            ? \sprintf('Run a report: on, for %s.', implode(', ', array_keys($runs->repositories)))
            : 'Run a report: off. ' . $runs->problem() . ' See docs/dashboard.md.'));

        $router = (string) realpath(self::ROUTER);
        $env = ['QA_IMPACT_STORE' => $directory, 'PHP_CLI_SERVER_WORKERS' => $workers];
        if (\function_exists('pcntl_exec')) {
            // Become the web server, so a signal that stops this command (docker stop, kill) stops the server.
            @pcntl_exec(\PHP_BINARY, ['-S', $listen, $router], $env + getenv());
        }
        // Without pcntl (or if exec failed): run it as a child. Ctrl+C reaches both.
        $server = new Process([\PHP_BINARY, '-S', $listen, $router], \dirname($router), $env, timeout: null);
        $log = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $server->run(static function (string $type, string $buffer) use ($log): void {
            $log->write(OutputFormatter::escape($buffer));
        });

        return 0 === $server->getExitCode() ? ExitCode::Complete->value : ExitCode::InternalError->value;
    }
}
