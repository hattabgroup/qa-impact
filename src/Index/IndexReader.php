<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\Extraction\ConfigFact;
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
    /** Per-file edges take the file's path; derived edges (merged configuration) carry their own. */
    private const string EDGE_SELECT = 'SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, e.strength, e.via, e.area, e.line, sf.path AS path
        FROM edge e JOIN snapshot_file sf ON sf.fact_set_id = e.fact_set_id WHERE sf.snapshot_id = ? AND %1$s
        UNION ALL
        SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, e.strength, e.via, e.area, e.line, e.path AS path
        FROM edge e JOIN snapshot_derived d ON d.fact_set_id = e.fact_set_id WHERE d.snapshot_id = ? AND %1$s';
    private const string EDGE_ORDER = ' ORDER BY path, line, src_key, dst_key, kind, area';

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
        return $this->symbols($snapshot, 'JOIN', ' AND sf.path = ?', [$path]);
    }

    /**
     * Every declaration of a symbol in the snapshot (usually one; duplicates show conflicting definitions).
     *
     * @return list<IndexedSymbol>
     */
    public function findSymbol(Snapshot $snapshot, string $key): array
    {
        // CROSS JOIN keeps the symbol_key index lookup first: a plain JOIN walks every file of the
        // snapshot, tens of milliseconds a lookup in a large store.
        return $this->symbols($snapshot, 'CROSS JOIN', ' AND s.symbol_key = ?', [$key]);
    }

    /**
     * @return list<string> every path in the snapshot, sorted
     */
    public function paths(Snapshot $snapshot): array
    {
        return array_map(static fn(array $row): string => (string) $row['path'], $this->database->all('SELECT path FROM snapshot_file WHERE snapshot_id = ? ORDER BY path', [$snapshot->id]));
    }

    /**
     * Whether a symbol key matches a glob (`*` = any characters), e.g. `acme\cart\*::add()`.
     */
    public function hasSymbolLike(Snapshot $snapshot, string $glob): bool
    {
        $like = str_replace(['!', '%', '_', '*'], ['!!', '!%', '!_', '%'], strtolower($glob));

        return [] !== $this->database->all(
            "SELECT 1 FROM symbol s CROSS JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id AND sf.snapshot_id = ? WHERE s.symbol_key LIKE ? ESCAPE '!' LIMIT 1",
            [$snapshot->id, $like],
        );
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
            // CROSS JOIN keeps the src_key index lookup first; a plain JOIN lets SQLite walk the
            // whole snapshot (about 30 ms per call on a full Magento index).
            'SELECT u.*, sf.path FROM unresolved u CROSS JOIN snapshot_file sf ON sf.fact_set_id = u.fact_set_id AND sf.snapshot_id = ?
             WHERE u.src_key = ? ORDER BY sf.path, u.line, u.expression',
            [$snapshot->id, $symbolKey],
        );

        return array_map(fn(array $row): IndexedUnresolved => $this->unresolved($snapshot, $row), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function unresolved(Snapshot $snapshot, array $row): IndexedUnresolved
    {
        $candidates = json_decode((string) $row['candidates'], true);

        return new IndexedUnresolved(
            SymbolId::fromStored((string) $row['src_key'], (string) $row['src_display']),
            UnresolvedReason::from((string) $row['reason']),
            (string) $row['expression'],
            null === $row['member'] ? null : (string) $row['member'],
            \is_array($candidates) ? array_values(array_map('strval', $candidates)) : [],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
        );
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
     * Edges an adapter derived from merged configuration, optionally of some kinds, touching one key
     * (as source or target), or with a source key starting with a prefix (e.g. "acme\x::" for methods).
     *
     * @param list<string>|null $kinds
     *
     * @return list<IndexedEdge>
     */
    public function derivedEdges(Snapshot $snapshot, ?array $kinds = null, ?string $key = null, ?string $sourcePrefix = null): array
    {
        $sql = 'SELECT e.src_key, e.src_display, e.dst_key, e.dst_display, e.kind, e.strength, e.via, e.area, e.line, e.path
            FROM edge e JOIN snapshot_derived d ON d.fact_set_id = e.fact_set_id WHERE d.snapshot_id = ?';
        $params = [$snapshot->id];
        if (null !== $kinds && [] !== $kinds) {
            $sql .= ' AND e.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')';
            $params = [...$params, ...$kinds];
        }
        if (null !== $key) {
            $sql .= ' AND (e.src_key = ? OR e.dst_key = ?)';
            $params = [...$params, $key, $key];
        }
        if (null !== $sourcePrefix) {
            $sql = str_replace('FROM edge e JOIN snapshot_derived d', 'FROM edge e CROSS JOIN snapshot_derived d', $sql);
            $sql .= ' AND e.src_key >= ? AND e.src_key < ?';
            $params = [...$params, $sourcePrefix, $sourcePrefix . "\u{10FFFF}"];
        }

        return array_map(fn(array $row): IndexedEdge => $this->edge($snapshot, $row), $this->database->all($sql . ' ORDER BY e.kind, e.src_key, e.area, e.dst_key, e.path, e.line', $params));
    }

    /**
     * @return list<EntryPoint> ordered by id
     */
    public function entryPoints(Snapshot $snapshot, ?string $kind = null, ?string $targetKey = null): array
    {
        $sql = 'SELECT p.* FROM entry_point p JOIN snapshot_derived d ON d.fact_set_id = p.fact_set_id WHERE d.snapshot_id = ?';
        $params = [$snapshot->id];
        if (null !== $kind) {
            $sql .= ' AND p.kind = ?';
            $params[] = $kind;
        }
        if (null !== $targetKey) {
            $sql .= ' AND p.target_key = ?';
            $params[] = $targetKey;
        }

        return array_map(static fn(array $row): EntryPoint => new EntryPoint(
            (string) $row['ep_id'],
            (string) $row['kind'],
            (string) $row['area'],
            SymbolId::fromStored((string) $row['target_key'], (string) $row['target_display']),
            Strength::from((string) $row['strength']),
            null === $row['via'] ? null : (string) $row['via'],
            (string) $row['module'],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
        ), $this->database->all($sql . ' ORDER BY p.ep_id, p.target_key', $params));
    }

    /**
     * Discovered components (modules first, in load order).
     *
     * @return list<Component>
     */
    public function components(Snapshot $snapshot): array
    {
        return array_map(static fn(array $row): Component => new Component(
            (string) $row['name'],
            (string) $row['type'],
            (string) $row['root'],
            (string) $row['status'],
            (int) $row['sequence'],
            (string) $row['path'],
            (int) $row['line'],
        ), $this->database->all(
            "SELECT m.* FROM module m JOIN snapshot_derived d ON d.fact_set_id = m.fact_set_id WHERE d.snapshot_id = ?
             ORDER BY m.type <> 'module', m.type, m.sequence, m.name",
            [$snapshot->id],
        ));
    }

    /**
     * @return list<Issue>
     */
    public function issues(Snapshot $snapshot, ?string $code = null): array
    {
        $sql = 'SELECT i.* FROM issue i JOIN snapshot_derived d ON d.fact_set_id = i.fact_set_id WHERE d.snapshot_id = ?';
        $params = [$snapshot->id];
        if (null !== $code) {
            $sql .= ' AND i.code = ?';
            $params[] = $code;
        }

        return array_map(
            static fn(array $row): Issue => new Issue((string) $row['code'], (string) $row['subject'], (string) $row['message'], (string) $row['path'], (int) $row['line']),
            $this->database->all($sql . ' ORDER BY i.code, i.subject, i.path, i.line', $params),
        );
    }

    /**
     * Methods declared in a class, interface, trait or enum (key-range lookup on the symbol index).
     *
     * @return list<IndexedSymbol>
     */
    public function methodsOf(Snapshot $snapshot, string $classKey): array
    {
        $rows = $this->database->all(
            "SELECT s.*, sf.path FROM symbol s CROSS JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id AND sf.snapshot_id = ?
             WHERE s.symbol_key >= ? AND s.symbol_key < ? AND s.kind = 'method' ORDER BY s.symbol_key, sf.path",
            [$snapshot->id, $classKey . '::', $classKey . "::\u{10FFFF}"],
        );

        return array_map(self::indexedSymbol($snapshot), $rows);
    }

    public function declares(Snapshot $snapshot, string $key): bool
    {
        return null !== $this->database->one(
            'SELECT 1 FROM symbol s CROSS JOIN snapshot_file sf ON sf.fact_set_id = s.fact_set_id AND sf.snapshot_id = ? WHERE s.symbol_key = ? LIMIT 1',
            [$snapshot->id, $key],
        );
    }

    /**
     * Raw configuration declarations of one file, in line order.
     *
     * @return list<ConfigFact>
     */
    public function configFactsAt(Snapshot $snapshot, string $path): array
    {
        return array_map(static function (array $row): ConfigFact {
            $data = json_decode((string) $row['data'], true);

            return new ConfigFact((string) $row['type'], (string) $row['area'], (string) $row['subject'], (string) $row['name'], (string) $row['value'], \is_array($data) ? $data : [], (int) $row['line']);
        }, $this->database->all(
            'SELECT c.* FROM snapshot_file sf JOIN config_fact c ON c.fact_set_id = sf.fact_set_id WHERE sf.snapshot_id = ? AND sf.path = ?
             ORDER BY c.line, c.type, c.subject, c.name',
            [$snapshot->id, $path],
        ));
    }

    /**
     * Unresolved call sites that call a method of this name on a receiver of unknown type: callers the
     * index could not prove. Returns the total and the first `$limit` sites in (path, line) order.
     *
     * @return array{total: int, sites: list<IndexedUnresolved>}
     */
    public function unresolvedCallsTo(Snapshot $snapshot, string $member, int $limit = 3): array
    {
        $where = "FROM unresolved u CROSS JOIN snapshot_file sf ON sf.fact_set_id = u.fact_set_id AND sf.snapshot_id = ?
            WHERE lower(u.member) = ? AND u.reason IN ('unknown_receiver_type', 'union_receiver_type')";
        $params = [$snapshot->id, strtolower($member)];
        $total = (int) $this->database->scalar('SELECT count(*) ' . $where, $params);
        if (0 === $total) {
            return ['total' => 0, 'sites' => []];
        }
        $rows = $this->database->all('SELECT u.*, sf.path ' . $where . ' ORDER BY sf.path, u.line, u.expression LIMIT ' . max(0, $limit), $params);

        return ['total' => $total, 'sites' => array_map(fn(array $row): IndexedUnresolved => $this->unresolved($snapshot, $row), $rows)];
    }

    /**
     * Parse errors of one file in the snapshot.
     *
     * @return list<array{line: int, message: string}>
     */
    public function parseErrorsAt(Snapshot $snapshot, string $path): array
    {
        return array_map(
            static fn(array $row): array => ['line' => (int) $row['line'], 'message' => (string) $row['message']],
            $this->database->all(
                'SELECT p.line, p.message FROM snapshot_file sf JOIN parse_error p ON p.fact_set_id = sf.fact_set_id WHERE sf.snapshot_id = ? AND sf.path = ? ORDER BY p.line',
                [$snapshot->id, $path],
            ),
        );
    }

    /**
     * Raw configuration declarations, optionally only those about one subject (case-insensitive).
     *
     * @param list<string> $types
     *
     * @return list<array{location: SourceLocation, fact: ConfigFact}>
     */
    public function configFacts(Snapshot $snapshot, array $types, ?string $subject = null): array
    {
        $sql = 'SELECT sf.path, c.* FROM config_fact c JOIN snapshot_file sf ON sf.fact_set_id = c.fact_set_id
            WHERE sf.snapshot_id = ? AND c.type IN (' . implode(', ', array_fill(0, \count($types), '?')) . ')';
        $params = [$snapshot->id, ...$types];
        if (null !== $subject) {
            $sql .= ' AND lower(c.subject) = lower(?)';
            $params[] = ltrim($subject, '\\');
        }

        return array_map(static function (array $row) use ($snapshot): array {
            $data = json_decode((string) $row['data'], true);

            return [
                'location' => new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
                'fact' => new ConfigFact((string) $row['type'], (string) $row['area'], (string) $row['subject'], (string) $row['name'], (string) $row['value'], \is_array($data) ? $data : [], (int) $row['line']),
            ];
        }, $this->database->all($sql . ' ORDER BY sf.path, c.line', $params));
    }

    /**
     * @return array<string, AdapterSummary> keyed by adapter id
     */
    public function adapterSummaries(Snapshot $snapshot): array
    {
        $summaries = [];
        foreach ($this->database->all('SELECT adapter, fact_set_id FROM snapshot_derived WHERE snapshot_id = ? ORDER BY adapter', [$snapshot->id]) as $row) {
            $id = (int) $row['fact_set_id'];
            $counts = fn(string $sql): array => array_map('intval', array_column($this->database->all($sql, [$id]), 'n', 'k'));
            $summaries[(string) $row['adapter']] = new AdapterSummary(
                (string) $row['adapter'],
                $counts("SELECT status AS k, count(*) AS n FROM module WHERE fact_set_id = ? AND type = 'module' GROUP BY status ORDER BY status"),
                $counts("SELECT type AS k, count(*) AS n FROM module WHERE fact_set_id = ? AND type <> 'module' GROUP BY type ORDER BY type"),
                $counts('SELECT kind AS k, count(*) AS n FROM edge WHERE fact_set_id = ? GROUP BY kind ORDER BY kind'),
                $counts('SELECT kind AS k, count(*) AS n FROM entry_point WHERE fact_set_id = ? GROUP BY kind ORDER BY kind'),
                $counts('SELECT code AS k, count(*) AS n FROM issue WHERE fact_set_id = ? GROUP BY code ORDER BY code'),
            );
        }

        return $summaries;
    }

    /**
     * @param array<int, scalar> $params
     *
     * @return list<IndexedSymbol>
     */
    private function symbols(Snapshot $snapshot, string $join, string $where, array $params): array
    {
        $rows = $this->database->all(
            'SELECT s.*, sf.path FROM symbol s ' . $join . ' snapshot_file sf ON sf.fact_set_id = s.fact_set_id
             WHERE sf.snapshot_id = ?' . $where . ' ORDER BY sf.path, s.start_line, s.symbol_key',
            [$snapshot->id, ...$params],
        );

        return array_map(self::indexedSymbol($snapshot), $rows);
    }

    /**
     * @return \Closure(array<string, mixed>): IndexedSymbol
     */
    private static function indexedSymbol(Snapshot $snapshot): \Closure
    {
        return static fn(array $row): IndexedSymbol => new IndexedSymbol(
            SymbolId::fromStored((string) $row['symbol_key'], (string) $row['display']),
            SymbolKind::from((string) $row['kind']),
            null === $row['parent_key'] ? null : (string) $row['parent_key'],
            (string) $row['signature_hash'],
            (string) $row['token_hash'],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['start_line'], (int) $row['end_line']),
        );
    }

    /**
     * @param list<string>|null $kinds
     *
     * @return list<IndexedEdge>
     */
    private function edges(Snapshot $snapshot, string $column, string $key, ?array $kinds): array
    {
        $condition = $column . ' = ?';
        $params = [$key];
        if (null !== $kinds && [] !== $kinds) {
            $condition .= ' AND e.kind IN (' . implode(', ', array_fill(0, \count($kinds), '?')) . ')';
            $params = [...$params, ...$kinds];
        }
        $sql = \sprintf(self::EDGE_SELECT, $condition);
        $params = [$snapshot->id, ...$params, $snapshot->id, ...$params];

        return array_map(fn(array $row): IndexedEdge => $this->edge($snapshot, $row), $this->database->all($sql . self::EDGE_ORDER, $params));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function edge(Snapshot $snapshot, array $row): IndexedEdge
    {
        return new IndexedEdge(
            SymbolId::fromStored((string) $row['src_key'], (string) $row['src_display']),
            SymbolId::fromStored((string) $row['dst_key'], (string) $row['dst_display']),
            (string) $row['kind'],
            Strength::from((string) $row['strength']),
            null === $row['via'] ? null : (string) $row['via'],
            (string) $row['area'],
            new SourceLocation($snapshot->commit, (string) $row['path'], (int) $row['line']),
        );
    }
}
