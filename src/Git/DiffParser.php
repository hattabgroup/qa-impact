<?php

declare(strict_types=1);

namespace QaImpact\Git;

use QaImpact\Change\ChangeStatus;
use QaImpact\Change\FileChange;
use QaImpact\Change\Hunk;

/**
 * Parses the three `git diff` outputs that describe one comparison and joins them:
 *
 *   --raw -z --no-abbrev   status, modes, blob SHAs and paths (authoritative file list)
 *   --numstat -z           added/deleted line counts; "-\t-" marks binary files
 *   -U0 (patch)            zero-context hunks → changed line ranges on each side
 *
 * Patch blocks are matched to raw entries by their ---/+++ paths, never by position,
 * because a type change (file ↔ symlink) produces two patch blocks for one raw entry.
 */
final class DiffParser
{
    private const string NULL_SHA_PATTERN = '/^0+$/';
    private const string HUNK_HEADER = '/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/';

    /**
     * @return list<FileChange>
     */
    public function parse(string $raw, string $numstat, string $patch): array
    {
        $stats = $this->parseNumstat($numstat);
        $blocks = $this->parsePatch($patch);

        $changes = [];
        foreach ($this->parseRaw($raw) as $entry) {
            $statKey = null !== $entry['oldPath'] && null !== $entry['newPath'] && $entry['oldPath'] !== $entry['newPath']
                ? $entry['oldPath'] . "\0" . $entry['newPath']
                : (string) ($entry['newPath'] ?? $entry['oldPath']);
            $stat = $stats[$statKey] ?? ['added' => null, 'deleted' => null, 'binary' => false];

            $hunks = $blocks[self::blockKey($entry['oldPath'], $entry['newPath'])] ?? null;
            if (null === $hunks) {
                // Type change: git emits a deletion block and a creation block.
                $hunks = [
                    ...($blocks[self::blockKey($entry['oldPath'], null)] ?? []),
                    ...($blocks[self::blockKey(null, $entry['newPath'])] ?? []),
                ];
            }

            $isSubmodule = '160000' === $entry['oldMode'] || '160000' === $entry['newMode'];
            if ($stat['binary'] || $isSubmodule) {
                $hunks = [];
            }

            $changes[] = new FileChange(
                status: $entry['status'],
                oldPath: $entry['oldPath'],
                newPath: $entry['newPath'],
                oldBlob: $entry['oldBlob'],
                newBlob: $entry['newBlob'],
                oldMode: $entry['oldMode'],
                newMode: $entry['newMode'],
                similarity: $entry['similarity'],
                binary: $stat['binary'],
                addedLines: $isSubmodule ? null : $stat['added'],
                deletedLines: $isSubmodule ? null : $stat['deleted'],
                hunks: $hunks,
            );
        }

        return $changes;
    }

    /**
     * @return list<array{status: ChangeStatus, similarity: ?int, oldMode: ?string, newMode: ?string, oldBlob: ?string, newBlob: ?string, oldPath: ?string, newPath: ?string}>
     */
    public function parseRaw(string $output): array
    {
        $tokens = explode("\0", $output);
        $entries = [];
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            $meta = $tokens[$i];
            if ('' === $meta) {
                continue;
            }
            if (!str_starts_with($meta, ':')) {
                throw new \UnexpectedValueException(\sprintf('Unexpected token in git diff --raw output: "%s".', $meta));
            }

            $fields = explode(' ', substr($meta, 1));
            if (5 !== \count($fields)) {
                throw new \UnexpectedValueException(\sprintf('Malformed git diff --raw record: "%s".', $meta));
            }
            [$oldMode, $newMode, $oldSha, $newSha, $statusScore] = $fields;
            $status = ChangeStatus::fromRaw($statusScore[0]);
            $score = substr($statusScore, 1);

            $first = self::token($tokens, ++$i, 'raw');
            $second = null;
            if (ChangeStatus::Renamed === $status || ChangeStatus::Copied === $status) {
                $second = self::token($tokens, ++$i, 'raw');
            }

            $entries[] = [
                'status' => $status,
                'similarity' => (ChangeStatus::Renamed === $status || ChangeStatus::Copied === $status) && '' !== $score ? (int) $score : null,
                'oldMode' => '000000' === $oldMode ? null : $oldMode,
                'newMode' => '000000' === $newMode ? null : $newMode,
                'oldBlob' => 1 === preg_match(self::NULL_SHA_PATTERN, $oldSha) ? null : $oldSha,
                'newBlob' => 1 === preg_match(self::NULL_SHA_PATTERN, $newSha) ? null : $newSha,
                'oldPath' => ChangeStatus::Added === $status ? null : $first,
                'newPath' => match ($status) {
                    ChangeStatus::Deleted => null,
                    ChangeStatus::Renamed, ChangeStatus::Copied => $second,
                    default => $first,
                },
            ];
        }

        return $entries;
    }

    /**
     * @return array<string, array{added: ?int, deleted: ?int, binary: bool}> keyed by path, or "old\0new" for renames
     */
    public function parseNumstat(string $output): array
    {
        $tokens = explode("\0", $output);
        $stats = [];
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            if ('' === $tokens[$i]) {
                continue;
            }
            $parts = explode("\t", $tokens[$i], 3);
            if (3 !== \count($parts)) {
                throw new \UnexpectedValueException(\sprintf('Malformed git diff --numstat record: "%s".', $tokens[$i]));
            }
            [$added, $deleted, $path] = $parts;

            if ('' === $path) { // rename: "a\td\t\0old\0new\0"
                $old = self::token($tokens, ++$i, 'numstat');
                $new = self::token($tokens, ++$i, 'numstat');
                $path = $old . "\0" . $new;
            }

            $binary = '-' === $added && '-' === $deleted;
            $stats[$path] = [
                'added' => $binary ? null : (int) $added,
                'deleted' => $binary ? null : (int) $deleted,
                'binary' => $binary || ($stats[$path]['binary'] ?? false),
            ];
        }

        return $stats;
    }

    /**
     * @return array<string, list<Hunk>> hunks keyed by blockKey(old path, new path); blocks without hunks are omitted
     */
    public function parsePatch(string $output): array
    {
        $blocks = [];
        $current = null;
        $oldLeft = 0;
        $newLeft = 0;

        foreach (explode("\n", $output) as $line) {
            // Inside a hunk body every line is consumed by count, so content that merely
            // looks like a header (a removed "-- x" line prints as "--- x") is never misread.
            if ($oldLeft > 0 || $newLeft > 0) {
                match ($line[0] ?? '') {
                    '-' => --$oldLeft,
                    '+' => --$newLeft,
                    ' ' => [--$oldLeft, --$newLeft],
                    '\\' => null, // "\ No newline at end of file"
                    default => throw new \UnexpectedValueException(\sprintf('Malformed hunk body line: "%s".', $line)),
                };
                continue;
            }

            if (str_starts_with($line, 'diff --git ')) {
                $this->flush($blocks, $current);
                $current = ['old' => null, 'new' => null, 'hunks' => []];
                continue;
            }
            if (null === $current) {
                continue;
            }

            if ([] === $current['hunks'] && str_starts_with($line, '--- ')) {
                $current['old'] = self::patchPath(substr($line, 4), 'a/');
            } elseif ([] === $current['hunks'] && str_starts_with($line, '+++ ')) {
                $current['new'] = self::patchPath(substr($line, 4), 'b/');
            } elseif (str_starts_with($line, '@@ ')) {
                if (1 !== preg_match(self::HUNK_HEADER, $line, $m, \PREG_UNMATCHED_AS_NULL)) {
                    throw new \UnexpectedValueException(\sprintf('Malformed hunk header: "%s".', $line));
                }
                // An omitted line count means 1 (`@@ -3 +3 @@`).
                $hunk = new Hunk((int) $m[1], (int) ($m[2] ?? 1), (int) $m[3], (int) ($m[4] ?? 1));
                $current['hunks'][] = $hunk;
                $oldLeft = $hunk->oldLines;
                $newLeft = $hunk->newLines;
            }
            // Other extended header lines (index, mode, similarity, rename from/to, Binary files…) carry nothing we need here.
        }
        $this->flush($blocks, $current);

        return $blocks;
    }

    public static function blockKey(?string $old, ?string $new): string
    {
        return ($old ?? '') . "\0" . ($new ?? '');
    }

    /**
     * Decodes a path from a ---/+++ line: "/dev/null", a C-quoted string, or a plain path.
     * Git appends a TAB when the path contains a space, also after a closing quote; a name
     * that really ends in a TAB is always quoted, so stripping one trailing TAB is safe.
     */
    public static function patchPath(string $value, string $prefix): ?string
    {
        if (str_ends_with($value, "\t")) {
            $value = substr($value, 0, -1);
        }
        if ('/dev/null' === $value) {
            return null;
        }
        if (str_starts_with($value, '"')) {
            $value = self::unquote($value);
        }
        if (!str_starts_with($value, $prefix)) {
            throw new \UnexpectedValueException(\sprintf('Patch path "%s" lacks the expected "%s" prefix.', $value, $prefix));
        }

        return substr($value, \strlen($prefix));
    }

    /**
     * Reverses git's C-style path quoting: "a\"b\tc\303\244" → a"b<TAB>cä.
     */
    public static function unquote(string $quoted): string
    {
        if (\strlen($quoted) < 2 || '"' !== $quoted[0] || '"' !== $quoted[-1]) {
            throw new \UnexpectedValueException(\sprintf('Not a quoted git path: %s', $quoted));
        }

        $inner = substr($quoted, 1, -1);
        $result = '';
        $length = \strlen($inner);
        for ($i = 0; $i < $length; ++$i) {
            $char = $inner[$i];
            if ('\\' !== $char) {
                $result .= $char;
                continue;
            }
            $next = $inner[++$i] ?? throw new \UnexpectedValueException(\sprintf('Dangling escape in quoted git path: %s', $quoted));
            if ($next >= '0' && $next <= '7') {
                $result .= \chr(octdec(substr($inner, $i, 3)) & 0xFF);
                $i += 2;
                continue;
            }
            $result .= match ($next) {
                'a' => "\x07",
                'b' => "\x08",
                't' => "\t",
                'n' => "\n",
                'v' => "\x0B",
                'f' => "\x0C",
                'r' => "\r",
                '"' => '"',
                '\\' => '\\',
                default => throw new \UnexpectedValueException(\sprintf('Unknown escape "\\%s" in quoted git path: %s', $next, $quoted)),
            };
        }

        return $result;
    }

    /**
     * @param list<string> $tokens
     */
    private static function token(array $tokens, int $index, string $format): string
    {
        if ($index >= \count($tokens)) {
            throw new \UnexpectedValueException(\sprintf('Truncated git diff --%s output.', $format));
        }

        return $tokens[$index];
    }

    /**
     * @param array<string, list<Hunk>>                                     $blocks
     * @param array{old: ?string, new: ?string, hunks: list<Hunk>}|null $current
     */
    private function flush(array &$blocks, ?array $current): void
    {
        if (null === $current || [] === $current['hunks']) {
            return;
        }
        if (null === $current['old'] && null === $current['new']) {
            throw new \UnexpectedValueException('Patch block with hunks but without ---/+++ paths.');
        }
        $key = self::blockKey($current['old'], $current['new']);
        $blocks[$key] = [...($blocks[$key] ?? []), ...$current['hunks']];
    }
}
