<?php

declare(strict_types=1);

namespace QaImpact\Git;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ComparisonMode;
use QaImpact\Change\FileChange;
use QaImpact\Change\Revision;
use QaImpact\Exception\HistoryUnavailableException;

/**
 * Builds a ChangeSet for an explicit pair of revisions or for a merge request.
 * Compares trees only: never checks out files, never touches the index, never fetches.
 */
final class ChangeDetector
{
    public const int RENAME_LIMIT = 2000;

    /**
     * Every option that could otherwise be changed by the user's or repository's Git config
     * is pinned here, so the same commits always produce the same ChangeSet.
     *
     * @var list<string>
     */
    public const array DIFF_OPTIONS = [
        '--no-color',
        '--no-ext-diff',
        '--no-textconv',
        '--no-relative',
        '--find-renames=50%',
        '-l' . self::RENAME_LIMIT,
        '--diff-algorithm=histogram',
        '--indent-heuristic',
        '--inter-hunk-context=0',
        '--ignore-submodules=none',
        '--src-prefix=a/',
        '--dst-prefix=b/',
    ];

    public function __construct(
        private readonly GitRunner $git,
        private readonly RevisionResolver $revisions,
        private readonly DiffParser $parser = new DiffParser(),
    ) {}

    public static function forRepository(string $root): self
    {
        $git = new GitRunner($root);

        return new self($git, new RevisionResolver($git));
    }

    /** `git diff A B`: the tree of A against the tree of B. */
    public function explicit(string $baseRef, string $headRef): ChangeSet
    {
        $base = $this->revisions->resolve($baseRef);
        $head = $this->revisions->resolve($headRef);
        [$files, $warnings] = $this->diff($base, $head);

        return new ChangeSet(ComparisonMode::Explicit, $base, $head, null, $files, $this->revisions->isShallow(), $warnings);
    }

    /** `git diff T...B`: the merge base of T and B against B. */
    public function mergeRequest(string $targetRef, string $headRef): ChangeSet
    {
        $target = $this->revisions->resolve($targetRef);
        $head = $this->revisions->resolve($headRef);
        $base = $this->revisions->mergeBase($target, $head);
        [$files, $warnings] = $this->diff($base, $head);

        $shallow = $this->revisions->isShallow();
        if ($shallow) {
            $warnings[] = 'The repository is a shallow clone; the merge base was computed from the history that is available locally.';
        }

        return new ChangeSet(ComparisonMode::MergeRequest, $base, $head, $target, $files, $shallow, $warnings);
    }

    /**
     * The previously deployed revision against the newly deployed one: a deploy when the new one
     * descends from the previous one, a rollback when it is an ancestor, and otherwise (force push,
     * branch reset) a deploy with a warning.
     */
    public function deployment(string $previousRef, string $deployedRef): ChangeSet
    {
        $base = $this->revisions->resolve($previousRef);
        $head = $this->revisions->resolve($deployedRef);
        [$files, $warnings] = $this->diff($base, $head);
        $mode = ComparisonMode::Deploy;
        if ($base->commit !== $head->commit && !$this->revisions->isAncestor($base, $head)) {
            if ($this->revisions->isAncestor($head, $base)) {
                $mode = ComparisonMode::Rollback;
            } else {
                $warnings[] = \sprintf('The deployed revision %s does not descend from the previously deployed %s (force push or branch reset): the comparison is the difference between the two trees, and changes that were deployed and then removed are not listed.', $head->short(), $base->short());
            }
        }

        return new ChangeSet($mode, $base, $head, null, $files, $this->revisions->isShallow(), $warnings);
    }

    /**
     * @return array{list<FileChange>, list<string>}
     */
    private function diff(Revision $base, Revision $head): array
    {
        if ($base->commit === $head->commit) {
            return [[], []];
        }

        $range = [$base->commit, $head->commit, '--'];
        $raw = $this->diffOutput(['diff', '--raw', '-z', '--no-abbrev', ...self::DIFF_OPTIONS, ...$range]);
        $numstat = $this->diffOutput(['diff', '--numstat', '-z', ...self::DIFF_OPTIONS, ...$range]);
        $patch = $this->diffOutput(['-c', 'diff.suppressBlankEmpty=false', 'diff', '-U0', ...self::DIFF_OPTIONS, ...$range]);

        $warnings = [];
        if (str_contains($raw->stderr, 'rename detection was skipped')) {
            $warnings[] = \sprintf('Rename detection was skipped because more than %d files changed; renamed files appear as a deletion plus an addition.', self::RENAME_LIMIT);
        }

        return [$this->parser->parse($raw->stdout, $numstat->stdout, $patch->stdout), $warnings];
    }

    /**
     * @param list<string> $args
     */
    private function diffOutput(array $args): GitResult
    {
        $result = $this->git->run($args);
        if (!$result->isSuccessful()) {
            $error = new GitCommandException($result);
            if ($error->isMissingObject()) {
                throw new HistoryUnavailableException(\sprintf(
                    'Git objects needed for the comparison are missing locally (%s). Fetch more history and retry.',
                    trim($result->stderr),
                ), $error);
            }
            throw $error;
        }

        return $result;
    }
}
