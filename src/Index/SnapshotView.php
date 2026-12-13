<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * What an adapter may read while deriving facts for a snapshot: its files and their per-file facts.
 * The snapshot may still be "building"; everything per-file is already stored.
 */
final class SnapshotView
{
    private const int CHUNK = 500;

    public function __construct(
        private readonly IndexDatabase $database,
        public readonly int $snapshotId,
        public readonly string $commit,
    ) {}

    /**
     * @return list<string> every path in the snapshot, sorted
     */
    public function paths(): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['path'],
            $this->database->all('SELECT path FROM snapshot_file WHERE snapshot_id = ? ORDER BY path', [$this->snapshotId]),
        );
    }

    public function hasPath(string $path): bool
    {
        return null !== $this->database->one('SELECT 1 FROM snapshot_file WHERE snapshot_id = ? AND path = ?', [$this->snapshotId, $path]);
    }

    /**
     * Raw configuration declarations of the given types, in (path, line) order.
     *
     * @param list<string> $types
     *
     * @return list<array{path: string, fact: ConfigFact}>
     */
    public function configFacts(array $types): array
    {
        $rows = $this->database->all(
            'SELECT sf.path, c.type, c.area, c.subject, c.name, c.value, c.data, c.line
             FROM snapshot_file sf JOIN config_fact c ON c.fact_set_id = sf.fact_set_id
             WHERE sf.snapshot_id = ? AND c.type IN (' . implode(', ', array_fill(0, \count($types), '?')) . ')
             ORDER BY sf.path, c.line, c.type, c.subject, c.name',
            [$this->snapshotId, ...$types],
        );

        return array_map(static function (array $row): array {
            $data = json_decode((string) $row['data'], true);

            return [
                'path' => (string) $row['path'],
                'fact' => new ConfigFact((string) $row['type'], (string) $row['area'], (string) $row['subject'], (string) $row['name'], (string) $row['value'], \is_array($data) ? $data : [], (int) $row['line']),
            ];
        }, $rows);
    }

    /**
     * Symbols whose key starts with $keyPrefix (keys are lowercase: "acme\greeting\controller\").
     *
     * @param list<string> $kinds
     *
     * @return list<array{key: string, display: string, kind: string, flags: string, path: string, line: int}>
     */
    public function symbolsWithPrefix(string $keyPrefix, array $kinds): array
    {
        $rows = $this->database->all(
            // CROSS JOIN keeps the key-range scan on symbol first: joining from snapshot_file would
            // walk every symbol of the snapshot (hundreds of ms per lookup on a full Magento install).
            'SELECT s.symbol_key, s.display, s.kind, s.flags, sf.path, s.start_line
             FROM symbol s CROSS JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id AND sf.snapshot_id = ?
             WHERE s.symbol_key >= ? AND s.symbol_key < ? AND s.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')
             ORDER BY s.symbol_key, sf.path',
            [$this->snapshotId, $keyPrefix, $keyPrefix . "\u{10FFFF}", ...$kinds],
        );

        return array_map(static fn(array $row): array => [
            'key' => (string) $row['symbol_key'],
            'display' => (string) $row['display'],
            'kind' => (string) $row['kind'],
            'flags' => (string) $row['flags'],
            'path' => (string) $row['path'],
            'line' => (int) $row['start_line'],
        ], $rows);
    }

    /**
     * Which of $keys are declared in the snapshot.
     *
     * @param list<string> $keys
     *
     * @return array<string, true>
     */
    public function declared(array $keys): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            $rows = $this->database->all(
                'SELECT DISTINCT s.symbol_key FROM symbol s CROSS JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id AND sf.snapshot_id = ?
                 WHERE s.symbol_key IN (' . implode(', ', array_fill(0, \count($chunk), '?')) . ')',
                [$this->snapshotId, ...$chunk],
            );
            foreach ($rows as $row) {
                $found[(string) $row['symbol_key']] = true;
            }
        }

        return $found;
    }

    /**
     * Per-file edges of the given kinds, ordered by path and line.
     *
     * @param list<string> $kinds
     *
     * @return \Generator<int, array{src_key: string, src_display: string, dst_key: string, dst_display: string, kind: string, path: string, line: int}>
     */
    public function edgesOfKinds(array $kinds): \Generator
    {
        $statement = $this->database->pdo->prepare(
            'SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, sf.path, e.line
             FROM snapshot_file sf JOIN edge e ON e.fact_set_id = sf.fact_set_id
             WHERE sf.snapshot_id = ? AND e.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')
             ORDER BY sf.path, e.line, e.src_key, e.dst_key',
        );
        $statement->execute([$this->snapshotId, ...$kinds]);
        while (false !== ($row = $statement->fetch(\PDO::FETCH_ASSOC))) {
            yield [
                'src_key' => (string) $row['src_key'],
                'src_display' => (string) $row['src_display'],
                'dst_key' => (string) $row['dst_key'],
                'dst_display' => (string) $row['dst_display'],
                'kind' => (string) $row['kind'],
                'path' => (string) $row['path'],
                'line' => (int) $row['line'],
            ];
        }
        $statement->closeCursor();
    }

    /**
     * Per-file edges of the given kinds to any of the target keys, ordered by path and line.
     *
     * @param list<string> $kinds
     * @param list<string> $targetKeys
     *
     * @return list<array{src_key: string, src_display: string, dst_key: string, dst_display: string, kind: string, path: string, line: int}>
     */
    public function edgesTo(array $kinds, array $targetKeys): array
    {
        $edges = [];
        foreach (array_chunk(array_values(array_unique($targetKeys)), self::CHUNK) as $chunk) {
            $rows = $this->database->all(
                'SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, sf.path, e.line
                 FROM edge e CROSS JOIN snapshot_file sf ON sf.fact_set_id = e.fact_set_id AND sf.snapshot_id = ?
                 WHERE e.dst_key IN (' . implode(', ', array_fill(0, \count($chunk), '?')) . ') AND e.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')',
                [$this->snapshotId, ...$chunk, ...$kinds],
            );
            foreach ($rows as $row) {
                $edges[] = ['src_key' => (string) $row['src_key'], 'src_display' => (string) $row['src_display'], 'dst_key' => (string) $row['dst_key'], 'dst_display' => (string) $row['dst_display'], 'kind' => (string) $row['kind'], 'path' => (string) $row['path'], 'line' => (int) $row['line']];
            }
        }
        usort($edges, static fn(array $a, array $b): int => [$a['path'], $a['line'], $a['src_key'], $a['dst_key']] <=> [$b['path'], $b['line'], $b['src_key'], $b['dst_key']]);

        return $edges;
    }

    /**
     * Per-file edges whose target key matches one of the SQL LIKE patterns, first site per target.
     *
     * @param list<string> $patterns
     *
     * @return list<array{dst_key: string, dst_display: string, path: string, line: int}>
     */
    public function firstEdgePerTargetLike(array $patterns): array
    {
        $rows = $this->database->all(
            'SELECT e.dst_key, e.dst_display, sf.path, e.line
             FROM snapshot_file sf JOIN edge e ON e.fact_set_id = sf.fact_set_id
             WHERE sf.snapshot_id = ? AND (' . implode(' OR ', array_fill(0, \count($patterns), 'e.dst_key LIKE ?')) . ')
             ORDER BY e.dst_key, sf.path, e.line',
            [$this->snapshotId, ...$patterns],
        );
        $first = [];
        foreach ($rows as $row) {
            $key = (string) $row['dst_key'];
            $first[$key] ??= ['dst_key' => $key, 'dst_display' => (string) $row['dst_display'], 'path' => (string) $row['path'], 'line' => (int) $row['line']];
        }

        return array_values($first);
    }
}
