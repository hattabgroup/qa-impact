<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'config:dump', description: 'Show the resolved configuration for a target repository')]
final class ConfigDumpCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
        $this->setHelp(<<<'HELP'
            Prints every configuration value for the target repository and where it came from.

            Precedence (highest first): CLI flags > QA_IMPACT_* environment variables >
            config file (--config or <repo>/qa-impact.yml) > built-in defaults.

              <info>qa-impact config:dump --repo=/path/to/magento-project</info>
              <info>QA_IMPACT_ANALYSIS_MAX_DEPTH=6 qa-impact config:dump --format=json</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }

        $config = $this->loadConfig($input);

        if ('json' === $format) {
            $output->writeln($this->toJson($config), OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($config, $output);
        }

        return ExitCode::Complete->value;
    }

    private function toJson(Config $config): string
    {
        $settings = [];
        foreach ($config->values() as $key => $value) {
            $settings[$key] = ['value' => $value, 'source' => $config->source($key)];
        }

        return json_encode([
            'repo' => $config->repository->root,
            'tool_dir' => $config->toolRoot,
            'config_file' => $config->configFile,
            'settings' => $settings,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private function writeText(Config $config, OutputInterface $output): void
    {
        $rows = [
            ['repo', $config->repository->root, 'flag --repo or current directory'],
            ['tool_dir', $config->toolRoot, 'tool installation'],
            ['config_file', $config->configFile ?? '(none)', null === $config->configFile ? 'no qa-impact.yml found' : 'resolved'],
        ];
        foreach ($config->values() as $key => $value) {
            $rows[] = [$key, $this->display($value), $config->source($key)];
        }

        $keyWidth = max(array_map(static fn(array $r): int => mb_strlen($r[0]), $rows)) + 2;
        $valueWidth = max(array_map(static fn(array $r): int => mb_strlen($r[1]), $rows)) + 2;

        foreach ($rows as [$key, $value, $source]) {
            $output->writeln(\sprintf(
                '%s%s<comment>(%s)</comment>',
                OutputFormatter::escape(str_pad($key . ':', $keyWidth)),
                OutputFormatter::escape(str_pad($value, $valueWidth)),
                OutputFormatter::escape($source),
            ));
        }
    }

    private function display(mixed $value): string
    {
        return match (true) {
            \is_array($value) => '[' . implode(', ', array_map(strval(...), $value)) . ']',
            null === $value => '(none)',
            \is_scalar($value) => (string) $value,
            default => get_debug_type($value),
        };
    }
}
