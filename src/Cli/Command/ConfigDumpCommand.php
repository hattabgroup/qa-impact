<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Adapter\AdapterSelection;
use QaImpact\Cli\ExitCode;
use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\IndexSettings;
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
        $settings = $this->indexSettings($config, $output);

        if ('json' === $format) {
            $output->writeln($this->toJson($config, $settings), OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($config, $settings, $output);
        }

        return ExitCode::Complete->value;
    }

    private function toJson(Config $config, IndexSettings $index): string
    {
        $settings = [];
        foreach (self::effective($config, $index) as $key => [$value, $source]) {
            $settings[$key] = ['value' => $value, 'source' => $source];
        }
        $selection = $index->selection;
        if (null !== $selection && AdapterSelection::CONFIGURED !== $selection->how) {
            $settings['adapters'] += ['resolved' => $selection->names(), 'how' => $selection->how];
        }

        return json_encode([
            'repo' => $config->repository->root,
            'tool_dir' => $config->toolRoot,
            'config_file' => $config->configFile,
            'settings' => $settings,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    private function writeText(Config $config, IndexSettings $index, OutputInterface $output): void
    {
        $rows = [
            ['repo', $config->repository->root, 'flag --repo or current directory'],
            ['tool_dir', $config->toolRoot, 'tool installation'],
            ['config_file', $config->configFile ?? '(none)', null === $config->configFile ? 'no qa-impact.yml found' : 'resolved'],
        ];
        foreach (self::effective($config, $index) as $key => [$value, $source]) {
            $shown = $this->display($value);
            $selection = $index->selection;
            if ('adapters' === $key && null !== $selection && AdapterSelection::CONFIGURED !== $selection->how) {
                // auto → magento (detected)
                $shown = implode(', ', array_map(strval(...), (array) $value)) . ' → ' . implode(', ', $selection->names());
                $source .= '; ' . (AdapterSelection::DETECTED === $selection->how ? 'detected' : 'nothing detected, the v0.1 default');
            }
            $rows[] = [$key, $shown, $source];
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

    /**
     * Every setting with its source; an unset `index.exclude` shows the adapters' defaults it stands for.
     *
     * @return array<string, array{mixed, string}>
     */
    private static function effective(Config $config, IndexSettings $index): array
    {
        $settings = [];
        foreach ($config->values() as $key => $value) {
            $settings[$key] = [$value, $config->source($key)];
        }
        if ('default' === $config->source('index.exclude')) {
            $settings['index.exclude'] = [$index->exclude, 'default of the adapters'];
        }

        return $settings;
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
