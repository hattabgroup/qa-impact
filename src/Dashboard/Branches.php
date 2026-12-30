<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Change\Revision;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\GitResult;
use QaImpact\Git\GitRunner;
use QaImpact\Git\RevisionResolver;

/**
 * The branches, tags and commits of one project's folder, for "Run a report": the target branches
 * origin has, and what the form names, fetched from origin, as the two commits to compare. Fetching
 * changes only refs/remotes/origin/<branch> and refs/qa-impact/tags/<tag>, never the checked-out
 * files or the folder's own branches and tags.
 */
final class Branches
{
    public const float FETCH_TIMEOUT = 120.0;

    /** Letters, digits, `.`, `_`, `/` and `-`; no leading `-`, `.` or `/`, no `..`, `//` or `.lock`, no trailing `.` or `/`. */
    private const string NAME_PATTERN = '#^(?![-./])(?!.*\.\.)(?!.*//)(?!.*\.lock(?:/|$))[A-Za-z0-9._/-]{1,200}(?<![./])$#';

    private const string COMMIT_PATTERN = '/^[0-9a-f]{7,64}$/i';
    private const string TAGS = 'refs/qa-impact/tags/';

    private readonly GitRunner $git;

    public function __construct(public readonly string $folder)
    {
        $this->git = new GitRunner($folder, self::FETCH_TIMEOUT);
    }

    /** Whether $name is a branch name the dashboard accepts: a strict subset of Git's rules. */
    public static function isValidName(string $name): bool
    {
        return 1 === preg_match(self::NAME_PATTERN, $name);
    }

    /** Whether $hash is a commit hash the dashboard accepts: the full one, or at least its first 7 characters. */
    public static function isValidCommit(string $hash): bool
    {
        return 1 === preg_match(self::COMMIT_PATTERN, $hash);
    }

    /**
     * The target branches origin has, in the order of $candidates (the first one is the default).
     *
     * @param list<string> $candidates
     *
     * @return list<string>
     */
    public function targets(array $candidates): array
    {
        $result = $this->git->run(['for-each-ref', '--format=%(refname)', 'refs/remotes/origin/']);
        $remote = [];
        foreach (explode("\n", $result->stdout) as $ref) {
            if (str_starts_with($ref, 'refs/remotes/origin/')) {
                $remote[substr($ref, \strlen('refs/remotes/origin/'))] = true;
            }
        }

        return array_values(array_filter($candidates, static fn(string $name): bool => isset($remote[$name])));
    }

    /**
     * Fetches $branch and $target from origin and returns the commits to compare: the branch's head,
     * the merge base with the target (the report's base) and the target's head.
     *
     * @return array{head: string, base: string, target: string}
     *
     * @throws InvalidInputException with a message for the page: no such branch, fetch failed
     */
    public function fetch(string $branch, string $target): array
    {
        foreach ([$branch, $target] as $name) {
            if (!self::isValidName($name)) {
                throw new InvalidInputException(\sprintf('"%s" is not a branch name: use letters, digits, ".", "_", "/" and "-".', $name));
            }
        }
        $refspecs = array_map(static fn(string $name): string => \sprintf('+refs/heads/%s:refs/remotes/origin/%s', $name, $name), array_unique([$branch, $target]));
        $fetch = $this->git->run(['fetch', '--no-tags', '--quiet', 'origin', ...$refspecs]);
        if (!$fetch->isSuccessful()) {
            foreach ([$branch, $target] as $name) {
                if (str_contains($fetch->stderr, "couldn't find remote ref refs/heads/" . $name)) {
                    throw new InvalidInputException(\sprintf('There is no branch %s on origin.', $name));
                }
            }
            throw self::fetchFailed($fetch);
        }

        $head = $this->commit('refs/remotes/origin/' . $branch);
        $targetHead = $this->commit('refs/remotes/origin/' . $target);
        $mergeBase = $this->git->run(['merge-base', $targetHead, $head]);
        $base = trim($mergeBase->stdout);
        if (!$mergeBase->isSuccessful() || 1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $base)) {
            throw new InvalidInputException(\sprintf('%s and %s have no commit in common.', $branch, $target));
        }

        return ['head' => $head, 'base' => $base, 'target' => $targetHead];
    }

    /**
     * One commit and its first parent: what the commit changed, or what a merge commit brought in.
     *
     * @return array{head: string, base: string}
     *
     * @throws InvalidInputException|HistoryUnavailableException with a message for the page
     */
    public function fetchCommit(string $hash): array
    {
        if (!self::isValidCommit($hash)) {
            throw new InvalidInputException(\sprintf('"%s" is not a commit hash: use at least its first 7 characters.', $hash));
        }
        $head = $this->findCommit($hash);

        return ['head' => $head, 'base' => $this->firstParent($head)];
    }

    /**
     * The commits between two points, each a branch, a tag or a commit hash. The changes of $from
     * itself are left out, unless $includeFrom starts from its first parent.
     *
     * @return array{head: string, base: string, diverged: bool, start: string} diverged: $from is not an
     *                                                                          ancestor of $to; start: the commit of $from
     *
     * @throws InvalidInputException|HistoryUnavailableException with a message for the page
     */
    public function fetchRange(string $from, string $to, bool $includeFrom = false): array
    {
        $start = new Revision($from, $this->fetchRevision($from));
        $end = new Revision($to, $this->fetchRevision($to));
        if ($start->commit === $end->commit && !$includeFrom) {
            throw new InvalidInputException(\sprintf('%s and %s are the same commit, so there is nothing to compare. To report what that commit changed, include the first commit\'s own changes.', $from, $to));
        }

        $resolver = new RevisionResolver($this->git);
        $diverged = !$resolver->isAncestor($start, $end);
        if ($diverged && $resolver->isAncestor($end, $start)) {
            throw new InvalidInputException(\sprintf('%s is older than %s. Swap them: From is the older one.', $to, $from));
        }

        return ['head' => $end->commit, 'base' => $includeFrom ? $this->firstParent($start->commit) : $start->commit, 'diverged' => $diverged, 'start' => $start->commit];
    }

    /**
     * Whether the start of a range was made on a branch that was merged later into the line of
     * commits that leads to $head. The range then also holds everything that was on that line before
     * the merge and not on the branch, often far more than the person expects. The commit just
     * before the merge is the better start: the range is then the merged branch and what came after.
     *
     * @param string $start the commit the range is counted from, an ancestor of $head
     * @param string $base  the report's base: $start, or its first parent
     *
     * "merge" brought $start in, "before" is its first parent, and "earlier" counts the commits that
     * were there already. "commits" and "suggested" are the size of the range from $base, and from
     * before the merge.
     *
     * @return array{merge: string, subject: string, before: string, earlier: int, commits: int, suggested: int}|null null: the start is fine
     */
    public function mergedStart(string $start, string $base, string $head): ?array
    {
        if ((new RevisionResolver($this->git))->isShallow()) {
            return null; // the history is cut, so the counts would be wrong
        }
        // First parents only: the line of commits made on, or merged into, the branch of $head. Newest first.
        $line = array_values(array_filter(explode("\n", $this->git->mustRun(['rev-list', '--first-parent', $head, '^' . $start]))));
        if ([] === $line) {
            return null;
        }
        // From some commit on, the whole line contains $start. That commit is the merge.
        [$contains, $lacks] = [0, \count($line)];
        while ($lacks - $contains > 1) {
            $middle = intdiv($contains + $lacks, 2);
            if ($this->git->run(['merge-base', '--is-ancestor', $start, $line[$middle]])->isSuccessful()) {
                $contains = $middle;
            } else {
                $lacks = $middle;
            }
        }
        $merge = $line[$contains];
        $before = $this->firstParent($merge);
        $count = fn(string $from, string $to): int => (int) trim($this->git->mustRun(['rev-list', '--count', $from . '..' . $to]));
        $earlier = $before === $start ? 0 : $count($start, $before);
        if (0 === $earlier) {
            return null;
        }
        [$commits, $suggested] = [$count($base, $head), $count($before, $head)];

        return $suggested >= $commits ? null : [
            'merge' => $merge, 'subject' => trim($this->git->mustRun(['log', '-1', '--no-color', '--format=%s', $merge])),
            'before' => $before, 'earlier' => $earlier, 'commits' => $commits, 'suggested' => $suggested,
        ];
    }

    /** The commit of a branch or tag of origin (a branch wins), or of a commit hash. */
    private function fetchRevision(string $name): string
    {
        if (!self::isValidName($name)) {
            throw new InvalidInputException(\sprintf('"%s" is not a branch, a tag or a commit hash.', $name));
        }
        $list = $this->git->run(['ls-remote', 'origin', 'refs/heads/' . $name, 'refs/tags/' . $name]);
        if (!$list->isSuccessful()) {
            throw self::fetchFailed($list);
        }
        // ls-remote also lists refs that only end with the pattern, so the names are compared in full.
        $refs = array_map(static fn(string $line): string => explode("\t", $line, 2)[1] ?? '', explode("\n", trim($list->stdout)));
        foreach (['refs/heads/' => 'refs/remotes/origin/', 'refs/tags/' => self::TAGS] as $remote => $local) {
            if (\in_array($remote . $name, $refs, true)) {
                $fetch = $this->git->run(['fetch', '--no-tags', '--quiet', 'origin', \sprintf('+%s%s:%s%s', $remote, $name, $local, $name)]);
                if (!$fetch->isSuccessful()) {
                    throw self::fetchFailed($fetch);
                }

                return $this->commit($local . $name);
            }
        }
        if (!self::isValidCommit($name)) {
            throw new InvalidInputException(\sprintf('There is no branch or tag %s on origin, and it is not a commit hash.', $name));
        }

        return $this->findCommit($name);
    }

    /** The full hash of a commit. Origin's branches are fetched only when the folder does not have it yet. */
    private function findCommit(string $hash): string
    {
        $found = $this->commitsStartingWith($hash);
        if ([] === $found) {
            $fetch = $this->git->run(['fetch', '--no-tags', '--quiet', 'origin', '+refs/heads/*:refs/remotes/origin/*']);
            $found = $this->commitsStartingWith($hash);
            if ([] === $found && !$fetch->isSuccessful()) {
                throw self::fetchFailed($fetch);
            }
        }

        return match (\count($found)) {
            0 => throw new InvalidInputException(\sprintf('There is no commit %s on the branches of origin.', $hash)),
            1 => $found[0],
            default => throw new InvalidInputException(\sprintf('%d commits start with %s. Enter more of the hash.', \count($found), $hash)),
        };
    }

    /**
     * @return list<string>
     */
    private function commitsStartingWith(string $hash): array
    {
        // Unlike a plain rev-parse, this never reads the hash as the name of a branch or tag.
        $objects = array_filter(explode("\n", trim($this->git->run(['rev-parse', '--disambiguate=' . strtolower($hash)])->stdout)));

        return array_values(array_filter($objects, fn(string $sha): bool => 'commit' === trim($this->git->run(['cat-file', '-t', $sha])->stdout)));
    }

    private function firstParent(string $commit): string
    {
        // The commit object names its parents even where a shallow clone cuts the history.
        $header = explode("\n\n", $this->git->mustRun(['cat-file', 'commit', $commit]), 2)[0];
        if (1 !== preg_match('/^parent ([0-9a-f]+)$/m', $header, $m)) {
            throw new InvalidInputException(\sprintf('%s is the first commit of the repository: there is nothing to compare it with.', substr($commit, 0, 7)));
        }
        if (!$this->git->run(['cat-file', '-e', $m[1]])->isSuccessful()) {
            throw new HistoryUnavailableException(\sprintf('The commit before %s is not in the project\'s folder, which is a shallow clone. Run `git fetch --unshallow` there.', substr($commit, 0, 7)));
        }

        return $m[1];
    }

    private static function fetchFailed(GitResult $result): InvalidInputException
    {
        $lines = \array_slice(array_filter(explode("\n", trim($result->stderr))), -3);

        return new InvalidInputException('Could not fetch from origin: ' . ([] === $lines ? \sprintf('git exited with %d.', $result->exitCode) : implode(' ', $lines)));
    }

    private function commit(string $ref): string
    {
        $sha = trim($this->git->run(['rev-parse', '--verify', '--quiet', '--end-of-options', $ref . '^{commit}'])->stdout);
        if (1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $sha)) {
            throw new InvalidInputException(\sprintf('%s is missing after the fetch.', $ref));
        }

        return $sha;
    }
}
