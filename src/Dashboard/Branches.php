<?php

declare(strict_types=1);

namespace QaImpact\Dashboard;

use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\GitRunner;

/**
 * The branches of one project's folder, for "Run a report": the target branches origin has, and a
 * branch fetched from origin with the commits to compare. Fetching changes only
 * refs/remotes/origin/<branch>, never the checked-out files.
 */
final class Branches
{
    public const float FETCH_TIMEOUT = 120.0;

    /** Letters, digits, `.`, `_`, `/` and `-`; no leading `-`, `.` or `/`, no `..`, `//` or `.lock`, no trailing `.` or `/`. */
    private const string NAME_PATTERN = '#^(?![-./])(?!.*\.\.)(?!.*//)(?!.*\.lock(?:/|$))[A-Za-z0-9._/-]{1,200}(?<![./])$#';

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
            $lines = \array_slice(array_filter(explode("\n", trim($fetch->stderr))), -3);

            throw new InvalidInputException('Could not fetch from origin: ' . ([] === $lines ? \sprintf('git exited with %d.', $fetch->exitCode) : implode(' ', $lines)));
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

    private function commit(string $ref): string
    {
        $sha = trim($this->git->run(['rev-parse', '--verify', '--quiet', '--end-of-options', $ref . '^{commit}'])->stdout);
        if (1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $sha)) {
            throw new InvalidInputException(\sprintf('%s is missing after the fetch.', $ref));
        }

        return $sha;
    }
}
