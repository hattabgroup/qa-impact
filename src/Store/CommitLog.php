<?php

declare(strict_types=1);

namespace QaImpact\Store;

use QaImpact\Git\GitRunner;

/**
 * The commits a report covers, with their subjects, so the store can find a report by any
 * commit hash or message in its range.
 */
final class CommitLog
{
    public const int MAX_COMMITS = 5000;

    /**
     * @param array<mixed> $document a result document (qa-impact.json)
     *
     * @return list<array{sha: string, subject: string}> newest first
     */
    public static function read(GitRunner $git, array $document): array
    {
        [$base, $head, $mode] = self::range($document);
        if ('' === $base || '' === $head || $base === $head) {
            return [];
        }
        // A rollback takes commits away: they are the ones between the new head and the old base.
        [$from, $to] = 'rollback' === $mode ? [$head, $base] : [$base, $head];
        $output = $git->mustRun(['log', '--no-color', '--max-count=' . self::MAX_COMMITS, '--format=%H%x1f%s%x1e', $from . '..' . $to, '--']);

        $commits = [];
        foreach (explode("\x1e", $output) as $record) {
            $fields = explode("\x1f", trim($record, "\n"), 2);
            if (2 === \count($fields) && 1 === preg_match('/^[0-9a-f]{40,64}$/', $fields[0])) {
                $commits[] = ['sha' => $fields[0], 'subject' => $fields[1]];
            }
        }

        return $commits;
    }

    /**
     * @param array<mixed> $document
     *
     * @return array{string, string, string} base commit, head commit, mode
     */
    public static function range(array $document): array
    {
        $input = \is_array($document['input'] ?? null) ? $document['input'] : [];
        $commit = static fn(mixed $revision): string => \is_array($revision) && \is_string($revision['commit'] ?? null) ? $revision['commit'] : '';

        return [$commit($input['base'] ?? null), $commit($input['head'] ?? null), \is_string($input['mode'] ?? null) ? $input['mode'] : ''];
    }
}
