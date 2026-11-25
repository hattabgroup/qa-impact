<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * An ID-free and timestamp-free text form of everything a snapshot contains. Two snapshots with
 * the same dump describe the same files, symbols, edges, unresolved calls, parse errors,
 * configuration declarations and adapter-derived facts, however they were built (incrementally or
 * from scratch).
 *
 * Lines are streamed section by section, each section in a total SQL order (every output column,
 * byte collation), so dumps of a million lines can be hashed and compared in constant memory.
 */
final class CanonicalDump
{
    private const array SECTIONS = [
        'file' => 'SELECT sf.path, sf.content_sha, sf.source, coalesce(f.extractor, \'-\'), coalesce(f.status, \'-\')
            FROM snapshot_file sf LEFT JOIN fact_set f ON f.id = sf.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5',
        'symbol' => 'SELECT sf.path, s.symbol_key, s.display, s.kind, coalesce(s.parent_key, \'-\'), s.start_line || \'-\' || s.end_line, s.signature_hash, s.token_hash, s.flags
            FROM symbol s JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, s.start_line, 2, 3, 4, 5, 6, 7, 8, 9',
        'edge' => 'SELECT sf.path, e.line, e.src_key, e.kind, e.strength, e.area, e.dst_key, coalesce(e.via, \'-\')
            FROM edge e JOIN snapshot_file sf ON sf.fact_set_id = e.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7, 8',
        'unresolved' => 'SELECT sf.path, u.line, u.src_key, u.reason, coalesce(u.member, \'-\'), u.candidates, u.expression
            FROM unresolved u JOIN snapshot_file sf ON sf.fact_set_id = u.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7',
        'parse_error' => 'SELECT sf.path, p.line, p.message
            FROM parse_error p JOIN snapshot_file sf ON sf.fact_set_id = p.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, 2, 3',
        'config' => 'SELECT sf.path, c.line, c.type, c.area, c.subject, c.name, c.value, c.data
            FROM config_fact c JOIN snapshot_file sf ON sf.fact_set_id = c.fact_set_id WHERE sf.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7, 8',
        // Facts adapters derived from many files at once.
        'derived' => 'SELECT d.adapter, f.extractor FROM snapshot_derived d JOIN fact_set f ON f.id = d.fact_set_id WHERE d.snapshot_id = ?
            ORDER BY 1, 2',
        'derived_edge' => 'SELECT d.adapter, e.kind, e.src_key, e.area, e.dst_key, e.strength, coalesce(e.via, \'-\'), e.path, e.line, e.src_display, e.dst_display
            FROM edge e JOIN snapshot_derived d ON d.fact_set_id = e.fact_set_id WHERE d.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11',
        'entry_point' => 'SELECT d.adapter, p.ep_id, p.target_key, p.kind, p.area, p.target_display, p.strength, coalesce(p.via, \'-\'), p.module, p.path, p.line
            FROM entry_point p JOIN snapshot_derived d ON d.fact_set_id = p.fact_set_id WHERE d.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11',
        'module' => 'SELECT d.adapter, m.type, m.name, m.status, m.sequence, m.root, m.path, m.line
            FROM module m JOIN snapshot_derived d ON d.fact_set_id = m.fact_set_id WHERE d.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6, 7, 8',
        'issue' => 'SELECT d.adapter, i.code, i.subject, i.path, i.line, i.message
            FROM issue i JOIN snapshot_derived d ON d.fact_set_id = i.fact_set_id WHERE d.snapshot_id = ?
            ORDER BY 1, 2, 3, 4, 5, 6',
    ];

    public function __construct(private readonly IndexDatabase $database) {}

    /**
     * @return \Generator<int, string>
     */
    public function stream(Snapshot $snapshot): \Generator
    {
        yield \sprintf('snapshot %s vendor=%s files=%d', $snapshot->commit, $snapshot->vendorState, $snapshot->fileCount);

        foreach (self::SECTIONS as $type => $sql) {
            $statement = $this->database->pdo->prepare($sql);
            $statement->execute([$snapshot->id]);
            while (false !== ($row = $statement->fetch(\PDO::FETCH_NUM))) {
                yield self::line($type, $row);
            }
            $statement->closeCursor();
        }
    }

    /**
     * All lines in memory: convenient for small snapshots and tests.
     *
     * @return list<string>
     */
    public function lines(Snapshot $snapshot): array
    {
        return iterator_to_array($this->stream($snapshot), false);
    }

    public function hash(Snapshot $snapshot): string
    {
        $context = hash_init('sha1');
        foreach ($this->stream($snapshot) as $line) {
            hash_update($context, $line . "\n");
        }

        return hash_final($context);
    }

    /**
     * Compares two dumps line by line in constant memory.
     *
     * @return array{equal: bool, lines_a: int, lines_b: int, hash_a: string, hash_b: string, differences: list<array{line: int, a: ?string, b: ?string}>}
     */
    public static function compare(\Iterator $a, \Iterator $b, int $maxDifferences = 20): array
    {
        $hashA = hash_init('sha1');
        $hashB = hash_init('sha1');
        $differences = [];
        $linesA = 0;
        $linesB = 0;
        $a->rewind();
        $b->rewind();

        while ($a->valid() || $b->valid()) {
            $lineA = $a->valid() ? (string) $a->current() : null;
            $lineB = $b->valid() ? (string) $b->current() : null;
            if (null !== $lineA) {
                hash_update($hashA, $lineA . "\n");
                ++$linesA;
                $a->next();
            }
            if (null !== $lineB) {
                hash_update($hashB, $lineB . "\n");
                ++$linesB;
                $b->next();
            }
            if ($lineA !== $lineB && \count($differences) < $maxDifferences) {
                $differences[] = ['line' => max($linesA, $linesB), 'a' => $lineA, 'b' => $lineB];
            }
        }

        $hashA = hash_final($hashA);
        $hashB = hash_final($hashB);

        return ['equal' => $hashA === $hashB && $linesA === $linesB, 'lines_a' => $linesA, 'lines_b' => $linesB, 'hash_a' => $hashA, 'hash_b' => $hashB, 'differences' => $differences];
    }

    /**
     * @param list<mixed> $fields
     */
    private static function line(string $type, array $fields): string
    {
        // Tabs separate fields; escape them (and newlines) inside values so lines stay unambiguous.
        return $type . "\t" . implode("\t", array_map(static fn(mixed $f): string => addcslashes(\is_scalar($f) ? (string) $f : '', "\t\n\\"), $fields));
    }
}
