<?php

declare(strict_types=1);

namespace QaImpact\Cli\Command;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ChangeStatus;
use QaImpact\Change\FileChange;
use QaImpact\Change\LineRange;
use QaImpact\Cli\ExitCode;
use QaImpact\Support\Json;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'changes', description: 'List the files and line ranges that changed between two revisions')]
final class ChangesCommand extends ComparisonCommand
{
    protected function configure(): void
    {
        parent::configure();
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
        $format = $this->format($input);
        $changes = $this->detectChanges($input, $this->loadConfig($input));

        if ('json' === $format) {
            $output->write(Json::encode($changes), false, OutputInterface::OUTPUT_RAW);
        } else {
            $this->writeText($changes, $output);
        }

        return ExitCode::Complete->value;
    }

    private function writeText(ChangeSet $changes, OutputInterface $output): void
    {
        $this->writeHeader($changes, $output);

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

}
