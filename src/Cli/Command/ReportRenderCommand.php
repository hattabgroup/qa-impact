<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Report\HtmlRenderer;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\AnalysisResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'report:render', description: 'Render a saved qa-impact.json as the Markdown or HTML report')]
final class ReportRenderCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('json', InputArgument::REQUIRED, 'A result document written by analyze (qa-impact.json)')
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Write the report to this file instead of printing it')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'markdown, or html: one page that opens in a browser, offline', 'markdown');
        $this->setHelp(<<<'HELP'
            The report is rendered from the JSON document only, so re-rendering a saved result gives
            the same Markdown analyze wrote. Accepts result documents of schema version 1.x.

              <info>qa-impact report:render qa-impact-out/qa-impact.json</info>
              <info>qa-impact report:render qa-impact.json --out=report.md</info>
              <info>qa-impact report:render qa-impact.json --format=html --out=qa-impact.html</info>
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!\in_array($format, ['markdown', 'html'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use markdown or html.', \is_string($format) ? $format : ''));
        }
        $path = (string) $input->getArgument('json');
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (false === $content) {
            throw new InvalidInputException(\sprintf('Result document not found or not readable: %s', $path));
        }
        try {
            $document = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidInputException(\sprintf('%s is not valid JSON: %s', $path, $e->getMessage()), $e);
        }
        $major = explode('.', AnalysisResult::SCHEMA_VERSION)[0];
        $version = \is_array($document) ? ($document['schema_version'] ?? null) : null;
        if (!\is_string($version) || explode('.', $version)[0] !== $major) {
            throw new InvalidInputException(\sprintf('%s is not a QA Impact result of schema version %s.x (schema_version: %s).', $path, $major, json_encode($version)));
        }

        $markdown = (new MarkdownRenderer())->render($document);
        if ('html' === $format) {
            $markdown = (new HtmlRenderer())->page($markdown);
        }
        $out = $input->getOption('out');
        if (\is_string($out) && '' !== $out) {
            if (false === @file_put_contents($out, $markdown)) {
                throw new InvalidInputException(\sprintf('Cannot write %s.', $out));
            }
            $output->writeln(OutputFormatter::escape('Wrote ' . $out));

            return ExitCode::Complete->value;
        }
        $output->write($markdown, false, OutputInterface::OUTPUT_RAW);

        return ExitCode::Complete->value;
    }
}
