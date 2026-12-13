<?php

declare(strict_types=1);

namespace QaImpact\Ci;

use QaImpact\Change\ChangeSet;
use QaImpact\Change\ComparisonMode;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Git\GitCommandException;
use QaImpact\Git\GitRunner;

/**
 * Who delivered what in a deployed range: the first-parent commits of the deployed branch between
 * the two revisions (for a rollback, the commits it takes away), grouped by merge request.
 *
 *   merge commit with "See merge request group/project!42"   → mr:group/project!42 (GitLab)
 *   other commit with "See merge request …" (squash merges)    → that merge request
 *   merge commit "Merge pull request #42 from owner/branch"    → mr:#42 (GitHub; its title is the body's first line)
 *   other commit whose subject ends in " (#42)"                → mr:#42 (a GitHub squash merge, titled by the rest)
 *   merge commit "Merge branch 'TICKET-1' into …" without one  → branch:TICKET-1 (a local merge)
 *   any other commit                                           → direct-push
 *
 * A GitHub rebase merge leaves no trace in the commits, so its commits are direct pushes.
 *
 * A merge commit's files are its changes against its first parent: what the merge brought in. The
 * same merge request merged twice is one delivery. Deliveries are in the order they reached the
 * branch.
 *
 * Files inside Composer packages (vendor.diff_packages) are not in the project's Git: they belong to
 * every delivery that changed composer.lock.
 */
final class MrAttribution
{
    private const string MERGE_REQUEST = '/^See merge request (\S+![0-9]+)\s*$/m';
    private const string MERGED_BRANCH = "/^Merge (?:remote-tracking )?branch '([^']+)'/";
    /** GitHub's merge commit subject; the branch is `owner/branch`, owner names have no "/". */
    private const string PULL_REQUEST = '~^Merge pull request (#[0-9]+) from [^/\s]+/(\S+)~';
    /** GitHub's squash merge subject: the pull request's title and its number. */
    private const string SQUASHED_PULL_REQUEST = '/^(.*\S)\s+\((#[0-9]+)\)$/';

    public function __construct(private readonly GitRunner $git) {}

    /**
     * @return list<Delivery>
     */
    public function attribute(ChangeSet $changes): array
    {
        [$from, $to] = ComparisonMode::Rollback === $changes->mode
            ? [$changes->head->commit, $changes->base->commit]
            : [$changes->base->commit, $changes->head->commit];
        if ($from === $to) {
            return [];
        }

        /** @var array<string, array{mr: ?string, branch: ?string, title: string, commits: list<string>, files: array<string, true>}> $groups */
        $groups = [];
        foreach ($this->commits($from, $to) as [$commit, $parents, $message]) {
            [$subject, $body] = self::split($message);
            $merge = \count($parents) > 1;
            $branch = null;
            if (1 === preg_match(self::MERGE_REQUEST, $message, $m)) {
                [$mr, $title] = [$m[1], self::mergeRequestTitle($body) ?? $subject];
                $branch = $merge && 1 === preg_match(self::MERGED_BRANCH, $subject, $b) ? $b[1] : null;
            } elseif ($merge && 1 === preg_match(self::PULL_REQUEST, $subject, $m)) {
                [$mr, $branch, $title] = [$m[1], $m[2], self::mergeRequestTitle($body) ?? $subject];
            } elseif (!$merge && 1 === preg_match(self::SQUASHED_PULL_REQUEST, $subject, $m)) {
                [$mr, $title] = [$m[2], $m[1]];
            } else {
                $mr = null;
                $branch = $merge && 1 === preg_match(self::MERGED_BRANCH, $subject, $b) ? $b[1] : null;
                $title = null === $branch ? 'Commits pushed without a merge request' : $subject;
            }
            $id = match (true) {
                null !== $mr => 'mr:' . $mr,
                null !== $branch => 'branch:' . $branch,
                default => Delivery::DIRECT_PUSH,
            };
            $groups[$id] ??= ['mr' => $mr, 'branch' => $branch, 'title' => $title, 'commits' => [], 'files' => []];
            $groups[$id]['branch'] ??= $branch;
            $groups[$id]['commits'][] = $commit;
            foreach ($this->files($commit, $parents[0] ?? null) as $path) {
                $groups[$id]['files'][$path] = true;
            }
        }

        $packageFiles = [];
        foreach ($changes->files as $file) {
            if (isset($changes->outsideGit[(string) $file->oldBlob]) || isset($changes->outsideGit[(string) $file->newBlob])) {
                $packageFiles[$file->path()] = true;
            }
        }
        $deliveries = [];
        foreach ($groups as $id => $group) {
            if (isset($group['files']['composer.lock'])) {
                $group['files'] += $packageFiles;
            }
            $files = array_keys($group['files']);
            sort($files, \SORT_STRING);
            $deliveries[] = new Delivery((string) $id, $group['mr'], $group['branch'], $group['title'], $group['commits'], array_map('strval', $files));
        }

        return $deliveries;
    }

    /**
     * First-parent commits of from..to, oldest first: [sha, parents, message].
     *
     * @return list<array{string, list<string>, string}>
     */
    private function commits(string $from, string $to): array
    {
        $output = $this->run(['log', '--first-parent', '--reverse', '--no-color', '--format=%H%x00%P%x00%B%x1e', $from . '..' . $to, '--']);
        $commits = [];
        foreach (explode("\x1e", $output) as $record) {
            $record = ltrim($record, "\n");
            if ('' === $record) {
                continue;
            }
            [$sha, $parents, $message] = explode("\0", $record, 3) + [1 => '', 2 => ''];
            $commits[] = [$sha, '' === trim($parents) ? [] : explode(' ', trim($parents)), rtrim($message)];
        }

        return $commits;
    }

    /**
     * Paths a commit changed against its first parent (both paths of a rename).
     *
     * @return list<string>
     */
    private function files(string $commit, ?string $parent): array
    {
        $args = null === $parent
            ? ['diff-tree', '--root', '--no-commit-id', '-r', '-z', '--name-status', '-M50%', $commit]
            : ['diff', '--name-status', '-z', '-M50%', '--no-ext-diff', '--no-textconv', $parent, $commit, '--'];
        $fields = explode("\0", rtrim($this->run($args), "\0"));
        $paths = [];
        for ($i = 0; $i < \count($fields); ++$i) {
            $status = $fields[$i];
            if ('' === $status) {
                continue;
            }
            $count = \in_array($status[0], ['R', 'C'], true) ? 2 : 1;
            for ($j = 1; $j <= $count && isset($fields[$i + $j]); ++$j) {
                $paths[] = $fields[$i + $j];
            }
            $i += $count;
        }

        return $paths;
    }

    /**
     * @param list<string> $args
     */
    private function run(array $args): string
    {
        $result = $this->git->run($args);
        if (!$result->isSuccessful()) {
            $error = new GitCommandException($result);
            if ($error->isMissingObject()) {
                throw new HistoryUnavailableException(\sprintf('Git objects needed to attribute the deployed commits are missing locally (%s). Fetch more history and retry.', trim($result->stderr)), $error);
            }
            throw $error;
        }

        return $result->stdout;
    }

    /**
     * @return array{string, string} subject, body
     */
    private static function split(string $message): array
    {
        $parts = preg_split('/\R/', $message, 2) ?: [''];

        return [trim($parts[0]), trim($parts[1] ?? '')];
    }

    /**
     * The merge commit's body: GitLab's starts with the merge request's title and ends with "See merge
     * request …"; GitHub's is the pull request's title.
     */
    private static function mergeRequestTitle(string $body): ?string
    {
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = trim($line);
            if ('' !== $line && !str_starts_with($line, 'See merge request ')) {
                return $line;
            }
        }

        return null;
    }
}
