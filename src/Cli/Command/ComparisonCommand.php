<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ComparisonMode;
use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\ChangeDetector;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base for commands that compare two revisions: --base/--head (explicit pair) or
 * --mr --target/--head (merge request), plus --format=text|json.
 */
abstract class ComparisonCommand extends TargetCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('base', 'b', InputOption::VALUE_REQUIRED, 'Base revision (explicit pair mode)')
            ->addOption('head', null, InputOption::VALUE_REQUIRED, 'Head revision', 'HEAD')
            ->addOption('mr', null, InputOption::VALUE_NONE, 'Merge-request mode: compare the merge base of --target and --head with --head')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Target branch or revision (merge-request mode)')
            ->addOption('format', 'f', InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    protected function format(InputInterface $input): string
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }

        return $format;
    }

    /**
     * Validates the comparison options and computes the ChangeSet.
     */
    protected function detectChanges(InputInterface $input, Config $config): ChangeSet
    {
        $base = $this->stringOption($input, 'base');
        $target = $this->stringOption($input, 'target');
        $head = $this->stringOption($input, 'head') ?? 'HEAD';
        $mr = true === $input->getOption('mr');

        if ($mr && null !== $base) {
            throw new InvalidInputException('--base cannot be combined with --mr; the merge base is computed from --target and --head.');
        }
        if ($mr && null === $target) {
            throw new InvalidInputException('--mr requires --target (the branch the merge request goes into).');
        }
        if (!$mr && null !== $target) {
            throw new InvalidInputException('--target is only used with --mr.');
        }
        if (!$mr && null === $base) {
            throw new InvalidInputException('Pass --base=<revision> (explicit pair) or --mr --target=<branch> (merge request).');
        }

        $detector = ChangeDetector::forRepository($config->repository->root);

        return $mr ? $detector->mergeRequest($target, $head) : $detector->explicit($base, $head);
    }

    protected function writeHeader(ChangeSet $changes, OutputInterface $output): void
    {
        $header = \sprintf('Comparing %s (%s) .. %s (%s)  [%s', $changes->base->ref, $changes->base->short(), $changes->head->ref, $changes->head->short(), $changes->mode->value);
        if (ComparisonMode::MergeRequest === $changes->mode && null !== $changes->target) {
            $header .= \sprintf(', target %s (%s)', $changes->target->ref, $changes->target->short());
        }
        $output->writeln(OutputFormatter::escape($header . ']'));
    }

    /** Escapes control characters (e.g. TAB, newline) that are legal in Git paths. */
    protected function printable(string $path): string
    {
        return addcslashes($path, "\0..\37\177");
    }
}
