<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Config\Config;
use QaImpact\Config\ConfigLoader;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base for every command that operates on a target repository.
 * Provides --repo, --config, --cache-dir and --set and resolves them into a Config.
 */
abstract class TargetCommand extends Command
{
    public function __construct(protected readonly ConfigLoader $configLoader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('repo', 'r', InputOption::VALUE_REQUIRED, 'Path to the target Git repository to analyse (default: current directory)')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file (default: <repo>/qa-impact.yml if present)')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Index cache directory (default: $XDG_CACHE_HOME/qa-impact/<repo-hash>)')
            ->addOption('set', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Override a configuration key, e.g. --set analysis.max_depth=6');
    }

    /**
     * The index settings, with the adapters `adapters: [auto]` detects on the head commit (null:
     * HEAD). How they were chosen is reported on stderr when it needs the user's attention.
     */
    protected function indexSettings(Config $config, OutputInterface $output, ?string $commit = null): IndexSettings
    {
        $settings = IndexSettings::fromConfig($config, $commit);
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        foreach ($settings->selection->warnings ?? [] as $warning) {
            $error->writeln('<comment>Warning: ' . OutputFormatter::escape($warning) . '</comment>');
        }

        return $settings;
    }

    protected function indexService(Config $config, OutputInterface $output, ?string $commit = null): IndexService
    {
        return new IndexService($config->repository->root, $config->cacheDir(), $this->indexSettings($config, $output, $commit));
    }

    protected function loadConfig(InputInterface $input): Config
    {
        $cwd = getcwd();
        if (false === $cwd) {
            throw new InvalidInputException('Cannot determine the current working directory.');
        }

        return $this->configLoader->load(
            repoPath: $this->stringOption($input, 'repo') ?? $cwd,
            cwd: $cwd,
            env: getenv(),
            configPath: $this->stringOption($input, 'config'),
            cacheDirFlag: $this->stringOption($input, 'cache-dir'),
            sets: $this->parseSets($input),
        );
    }

    protected function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @return array<string, string>
     */
    private function parseSets(InputInterface $input): array
    {
        $raw = $input->getOption('set');
        $sets = [];
        foreach (\is_array($raw) ? $raw : [] as $pair) {
            if (!\is_string($pair) || !str_contains($pair, '=')) {
                throw new InvalidInputException(\sprintf('Invalid --set value "%s"; expected key=value.', \is_string($pair) ? $pair : get_debug_type($pair)));
            }
            [$key, $value] = explode('=', $pair, 2);
            $sets[trim($key)] = $value;
        }

        return $sets;
    }
}
