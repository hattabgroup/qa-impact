<?php

declare(strict_types=1);

namespace QaImpact\Git;

use QaImpact\Change\Revision;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Exception\InvalidInputException;

/**
 * Resolves user-supplied refs to commits and computes merge bases. Never fetches.
 */
final class RevisionResolver
{
    private const string DEEPEN_ADVICE = 'Fetch more history and retry, e.g. `git fetch --deepen=200` or `git fetch --unshallow` (GitLab CI: set GIT_DEPTH: "0").';

    private ?bool $shallow = null;

    public function __construct(private readonly GitRunner $git) {}

    public function resolve(string $ref): Revision
    {
        $ref = trim($ref);
        if ('' === $ref || str_starts_with($ref, '-') || str_contains($ref, "\0")) {
            throw new InvalidInputException(\sprintf('Invalid revision "%s".', $ref));
        }

        $result = $this->git->run(['rev-parse', '--verify', '--quiet', '--end-of-options', $ref . '^{commit}']);
        $sha = trim($result->stdout);

        if ($result->isSuccessful() && 1 === preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $sha)) {
            return new Revision($ref, $sha);
        }

        if ($this->isShallow()) {
            throw new HistoryUnavailableException(\sprintf(
                'Revision "%s" is not available in this shallow clone. %s',
                $ref,
                self::DEEPEN_ADVICE,
            ));
        }

        throw new InvalidInputException(\sprintf('Unknown revision "%s": no commit with that name exists in %s.', $ref, $this->git->directory));
    }

    /**
     * The single best common ancestor of $target and $head, as used by `git diff T...B`.
     */
    public function mergeBase(Revision $target, Revision $head): Revision
    {
        $result = $this->git->run(['merge-base', '--all', $target->commit, $head->commit]);

        if (1 === $result->exitCode && '' === trim($result->stdout)) {
            if ($this->isShallow()) {
                throw new HistoryUnavailableException(\sprintf(
                    'No merge base between %s and %s in this shallow clone. %s',
                    $target->ref,
                    $head->ref,
                    self::DEEPEN_ADVICE,
                ));
            }

            throw new InvalidInputException(\sprintf(
                '%s and %s have no common history; compare them with --base/--head instead of --mr.',
                $target->ref,
                $head->ref,
            ));
        }

        if (!$result->isSuccessful()) {
            $error = new GitCommandException($result);
            if ($error->isMissingObject()) {
                throw new HistoryUnavailableException(\sprintf('Cannot compute the merge base: %s %s', trim($result->stderr), self::DEEPEN_ADVICE), $error);
            }
            throw $error;
        }

        $bases = array_values(array_filter(array_map('trim', explode("\n", $result->stdout))));
        sort($bases, \SORT_STRING);

        if (\count($bases) > 1) {
            throw new InvalidInputException(\sprintf(
                '%s and %s have %d merge bases (criss-cross merge): %s. The comparison is ambiguous; pass --base=<commit> --head=%s explicitly.',
                $target->ref,
                $head->ref,
                \count($bases),
                implode(', ', array_map(static fn(string $s): string => substr($s, 0, 12), $bases)),
                $head->ref,
            ));
        }

        return new Revision('merge-base(' . $target->ref . ', ' . $head->ref . ')', $bases[0]);
    }

    /** Whether $ancestor is $descendant or one of its ancestors (`git merge-base --is-ancestor`). */
    public function isAncestor(Revision $ancestor, Revision $descendant): bool
    {
        $result = $this->git->run(['merge-base', '--is-ancestor', $ancestor->commit, $descendant->commit]);
        if (0 === $result->exitCode || 1 === $result->exitCode) {
            if (1 === $result->exitCode && $this->isShallow()) {
                throw new HistoryUnavailableException(\sprintf(
                    'Cannot tell whether %s is an ancestor of %s in this shallow clone. %s',
                    $ancestor->ref,
                    $descendant->ref,
                    self::DEEPEN_ADVICE,
                ));
            }

            return 0 === $result->exitCode;
        }
        $error = new GitCommandException($result);
        if ($error->isMissingObject()) {
            throw new HistoryUnavailableException(\sprintf('Cannot compare %s and %s: %s %s', $ancestor->ref, $descendant->ref, trim($result->stderr), self::DEEPEN_ADVICE), $error);
        }
        throw $error;
    }

    public function isShallow(): bool
    {
        return $this->shallow ??= 'true' === trim($this->git->mustRun(['rev-parse', '--is-shallow-repository']));
    }
}
