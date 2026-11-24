<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ChangeStatus;
use QaImpact\Change\ComparisonMode;
use QaImpact\Change\FileChange;
use QaImpact\Change\LineRange;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\ChangeDetector;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'changes', description: 'List the files and line ranges that changed between two revisions')]
final class ChangesCommand extends TargetCommand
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
        $this->setHelp(<<<'HELP'
            Explicit pair: the tree of --base against the tree of --head (git diff A B).
              <info>qa-impact changes --repo=. --base=v1.2.0 --head=v1.3.0</info>

            Merge request: the merge base of --target and --head against --head (git diff T...B).
              <info>qa-impact changes --repo=. --mr --target=origin/main --head=HEAD --format=json</info>

            In GitLab CI prefer an explicit pair with the base GitLab shows for the MR:
              <info>--base="$CI_MERGE_REQUEST_DIFF_BASE_SHA" --head="$CI_COMMIT_SHA"</info>

            The target repository is never modified: nothing is checked out or fetched.
            Exit codes: 0 done, 2 invalid input (unknown ref, criss-cross merge base),
            4 history unavailable (shallow clone: fetch more history and retry).
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $this->stringOption($input, 'format') ?? 'text';
        if (!\in_array($format, ['text', 'json'], true)) {
            throw new InvalidInputException(\sprintf('Unsupported --format "%s"; use text or json.', $format));
        }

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

        $config = $this->loadConfig($input);
        $detector = ChangeDetector::forRepository($config->repository->root);
        $changes = $mr ? $detector->mergeRequest($target, $head) : $detector->explicit($base, $head);

        if ('json' === $format) {
            $output->write(Json::encode($changes), false, OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($changes, $output);
        }

        return ExitCode::Complete->value;
    }

    private function writeText(ChangeSet $changes, OutputInterface $output): void
    {
        $header = \sprintf('Comparing %s (%s) .. %s (%s)  [%s', $changes->base->ref, $changes->base->short(), $changes->head->ref, $changes->head->short(), $changes->mode->value);
        if (ComparisonMode::MergeRequest === $changes->mode && null !== $changes->target) {
            $header .= \sprintf(', target %s (%s)', $changes->target->ref, $changes->target->short());
        }
        $output->writeln(OutputFormatter::escape($header . ']'));

        $count = \count($changes->files);
        $output->writeln(0 === $count ? 'No changes.' : \sprintf('%d file%s changed', $count, 1 === $count ? '' : 's'));

        foreach ($changes->files as $file) {
            $output->writeln(OutputFormatter::escape('  ' . $this->describe($file)));
        }

        foreach ($changes->warnings as $warning) {
            $output->writeln('<comment>Warning:</comment> ' . OutputFormatter::escape($warning));
        }
    }

    private function describe(FileChange $file): string
    {
        $status = $file->status->value . (null !== $file->similarity ? str_pad((string) $file->similarity, 3, '0', \STR_PAD_LEFT) : '');
        $path = ChangeStatus::Renamed === $file->status || ChangeStatus::Copied === $file->status
            ? \sprintf('%s -> %s', $file->oldPath, $file->newPath)
            : $file->path();

        $details = [];
        if ($file->isSubmodule()) {
            $details[] = 'submodule (not analysed)';
        } elseif ($file->binary) {
            $details[] = 'binary';
        } else {
            if (null !== $file->addedLines) {
                $details[] = \sprintf('+%d -%d', $file->addedLines, $file->deletedLines ?? 0);
            }
            if ([] !== $file->oldRanges()) {
                $details[] = 'old ' . $this->ranges($file->oldRanges());
            }
            if ([] !== $file->newRanges()) {
                $details[] = 'new ' . $this->ranges($file->newRanges());
            }
        }
        if (ChangeStatus::TypeChanged === $file->status) {
            $details[] = \sprintf('%s -> %s', $file->oldKind()?->value, $file->newKind()?->value);
        } elseif ($file->modeChanged()) {
            $details[] = \sprintf('mode %s -> %s', $file->oldMode, $file->newMode);
        }

        return rtrim(\sprintf('%-5s %s   %s', $status, $this->printable($path), implode('   ', $details)));
    }

    /**
     * @param list<LineRange> $ranges
     */
    private function ranges(array $ranges): string
    {
        return implode(',', array_map(strval(...), $ranges));
    }

    /** Escapes control characters (e.g. TAB, newline) that are legal in Git paths. */
    private function printable(string $path): string
    {
        return addcslashes($path, "\0..\37\177");
    }
}
