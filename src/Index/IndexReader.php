<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;
use QaImpact\Php\SymbolKind;
use QaImpact\Php\UnresolvedReason;

/**
 * Read-only lookups over complete snapshots. Every result carries the snapshot's commit and the
 * file path, so findings can always cite `rev, path, line`. Results are in a stable order.
 */
final class IndexReader
{
    private const string EDGE_SELECT = 'SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, e.strength, e.via, e.area, e.line, sf.path
        FROM edge e JOIN snapshot_file sf ON sf.fact_set_id = e.fact_set_id WHERE sf.snapshot_id = ?';
    private const string EDGE_ORDER = ' ORDER BY sf.path, e.line, e.src_key, e.dst_key, e.kind';

    public function __construct(private readonly IndexDatabase $database) {}

    /**
     * @return list<Snapshot> most recently used first
     */
    public function snapshots(): array
    {
        return array_map(Snapshot::fromRow(...), $this->database->all('SELECT * FROM snapshot ORDER BY last_used_at DESC, id DESC'));
    }

    public function latestComplete(string $commit, ?string $inputHash = null): ?Snapshot
    {
        $sql = "SELECT * FROM snapshot WHERE commit_sha = ? AND status = 'complete'" . (null === $inputHash ? '' : ' AND input_hash = ?') . ' ORDER BY last_used_at DESC, id DESC LIMIT 1';
        $row = $this->database->one($sql, null === $inputHash ? [$commit] : [$commit, $inputHash]);

        return null === $row ? null : Snapshot::fromRow($row);
    }

    /**
     * @return list<IndexedSymbol>
     */
    public function symbolsAt(Snapshot $snapshot, string $path): array
    {
        return $this->symbols($snapshot, ' AND sf.path = ?', [$path]);
    }

    /**
     * Every declaration of a symbol in the snapshot (usually one; duplicates show conflicting definitions).
     *
     * @return list<IndexedSymbol>
     */
    public function findSymbol(Snapshot $snapshot, string $key): array
    {
        return $this->symbols($snapshot, ' AND s.symbol_key = ?', [$key]);
    }

    /**
     * Reverse edges: who calls, instantiates, extends or references $key.
     *
     * @param list<string>|null $kinds restrict to these edge kinds
     *
     * @return list<IndexedEdge>
     */
    public function callersOf(Snapshot $snapshot, string $key, ?array $kinds = null): array
    {
        return $this->edges($snapshot, 'e.dst_key', $key, $kinds);
    }

    /**
     * Forward edges: what $key calls or references.
     *
     * @param list<string>|null $kinds
     *
     * @return list<IndexedEdge>
     */
    public function edgesFrom(Snapshot $snapshot, string $key, ?array $kinds = null): array
    {
        return $this->edges($snapshot, 'e.src_key', $key, $kinds);
    }

    /**
     * Classes and interfaces that directly extend or implement $classKey (and classes using a trait).
     *
     * @return list<IndexedEdge>
     */
    public function implementorsOf(Snapshot $snapshot, string $classKey): array
    {
        return $this->edges($snapshot, 'e.dst_key', $classKey, ['extends', 'implements', 'uses_trait']);
    }

    /**
     * @return list<IndexedUnresolved>
     */
    public function unresolvedIn(Snapshot $snapshot, string $symbolKey): array
    {
        $rows = $this->database->all(
            'SELECT u.*, sf.path FROM unresolved u JOIN snapshot_file sf ON sf.fact_set_id = u.fact_set_id
             WHERE sf.snapshot_id = ? AND u.src_key = ? ORDER BY sf.path, u.line, u.expression',
            [$snapshot->id, $symbolKey],
        );

        return array_map(function (array $row) use ($snapshot): IndexedUnresolved {
            $candidates = json_decode((string) $row['candidates'], true);

            return new IndexedUnresolved(
                SymbolId::fromStored((string) $row['src_key'], (string) $row['src_display']),
                UnresolvedReason::from((string) $row['reason']),
                (string) $row['expression'],
                null === $row['member'] ? null : (string) $row['member'],
                \is_array($candidates) ? array_values(array_map('strval', $candidates)) : [],
                new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
            );
        }, $rows);
    }

    /**
     * @return list<array{path: string, line: int, message: string}>
     */
    public function parseErrors(Snapshot $snapshot): array
    {
        return array_map(
            static fn(array $row): array => ['path' => (string) $row['path'], 'line' => (int) $row['line'], 'message' => (string) $row['message']],
            $this->database->all(
                'SELECT sf.path, p.line, p.message FROM parse_error p JOIN snapshot_file sf ON sf.fact_set_id = p.fact_set_id
                 WHERE sf.snapshot_id = ? ORDER BY sf.path, p.line',
                [$snapshot->id],
            ),
        );
    }

    /**
     * @param array<int, scalar> $params
     *
     * @return list<IndexedSymbol>
     */
    private function symbols(Snapshot $snapshot, string $where, array $params): array
    {
        $rows = $this->database->all(
            'SELECT s.*, sf.path FROM symbol s JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id
             WHERE sf.snapshot_id = ?' . $where . ' ORDER BY sf.path, s.start_line, s.symbol_key',
            [$snapshot->id, ...$params],
        );

        return array_map(static fn(array $row): IndexedSymbol => new IndexedSymbol(
            SymbolId::fromStored((string) $row['symbol_key'], (string) $row['display']),
            SymbolKind::from((string) $row['kind']),
            null === $row['parent_key'] ? null : (string) $row['parent_key'],
            (string) $row['signature_hash'],
            (string) $row['token_hash'],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['start_line'], (int) $row['end_line']),
        ), $rows);
    }

    /**
     * @param list<string>|null $kinds
     *
     * @return list<IndexedEdge>
     */
    private function edges(Snapshot $snapshot, string $column, string $key, ?array $kinds): array
    {
        $sql = self::EDGE_SELECT . ' AND ' . $column . ' = ?';
        $params = [$snapshot->id, $key];
        if (null !== $kinds && [] !== $kinds) {
            $sql .= ' AND e.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')';
            $params = [...$params, ...$kinds];
        }

        return array_map(static fn(array $row): IndexedEdge => new IndexedEdge(
            SymbolId::fromStored((string) $row['src_key'], (string) $row['src_display']),
            SymbolId::fromStored((string) $row['dst_key'], (string) $row['dst_display']),
            (string) $row['kind'],
            Strength::from((string) $row['strength']),
            null === $row['via'] ? null : (string) $row['via'],
            (string) $row['area'],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
        ), $this->database->all($sql . self::EDGE_ORDER, $params));
    }
}
