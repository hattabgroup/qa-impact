<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Change\Revision;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Git\BlobReader;
use QaImpact\Php\FileAnalysis;
use QaImpact\Php\PhpFileAnalyzer;

/**
 * Builds the snapshot of one revision. Callers must hold the BuildLock.
 *
 *  1. Delete snapshots left in "building" state by an interrupted run (recovery).
 *  2. List the revision's files; if an identical complete snapshot exists, reuse it.
 *  3. Otherwise create a "building" snapshot and, per file, reuse the fact set with the same
 *     (content, path, extractor) or extract and insert a new one, in batched transactions.
 *  4. Mark the snapshot "complete" in a final transaction. Readers only ever see complete snapshots.
 */
final class IndexBuilder
{
    private const int BATCH_SIZE = 200;

    /** Test aid: slows every extracted file down so crash-recovery tests can interrupt a build. */
    private const string THROTTLE_ENV = 'QA_IMPACT_TEST_THROTTLE_MS';

    /** @var array<string, \PDOStatement> prepared once per build */
    private array $statements = [];

    public function __construct(
        private readonly IndexDatabase $database,
        private readonly SourceLister $sources,
        private readonly BlobReader $blobs,
        private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer(),
    ) {}

    public function build(Revision $revision, IndexSettings $settings): BuildResult
    {
        $started = hrtime(true);
        $this->recoverInterruptedBuilds();

        $listing = $this->sources->list($revision->commit, $settings);
        $inputHash = $settings->inputHash();
        $contentHash = $listing->contentHash();
        $now = time();

        $existing = $this->database->one(
            "SELECT * FROM snapshot WHERE commit_sha = ? AND input_hash = ? AND content_hash = ? AND status = 'complete'",
            [$revision->commit, $inputHash, $contentHash],
        );
        if (null !== $existing) {
            $this->database->execute('UPDATE snapshot SET last_used_at = ? WHERE id = ?', [$now, $existing['id']]);
            $snapshot = Snapshot::fromRow([...$existing, 'last_used_at' => $now]);
            $extracted = \count(array_filter($listing->entries, static fn(SourceEntry $e): bool => null !== IndexSettings::extractorFor($e->path)));

            return $this->result($snapshot, true, $extracted, 0, $extracted, $started);
        }

        $snapshotId = $this->database->transaction(function () use ($revision, $inputHash, $contentHash, $listing, $now): int {
            $this->database->execute(
                "INSERT INTO snapshot (commit_sha, input_hash, content_hash, status, vendor_state, file_count, created_at, last_used_at) VALUES (?, ?, ?, 'building', ?, ?, ?, ?)",
                [$revision->commit, $inputHash, $contentHash, $listing->vendorState, \count($listing->entries), $now, $now],
            );

            return (int) $this->database->pdo->lastInsertId();
        });

        $throttle = (int) (getenv(self::THROTTLE_ENV) ?: 0);
        $extracted = 0;
        $parsed = 0;
        $reused = 0;
        foreach (array_chunk($listing->entries, self::BATCH_SIZE) as $batch) {
            $this->database->transaction(function () use ($batch, $snapshotId, $revision, $settings, $throttle, &$extracted, &$parsed, &$reused): void {
                foreach ($batch as $entry) {
                    $factSetId = null;
                    $extractor = IndexSettings::extractorFor($entry->path);
                    if (null !== $extractor) {
                        ++$extracted;
                        $factKey = sha1($entry->contentSha . "\0" . $entry->path . "\0" . $extractor);
                        $factSetId = $this->findFactSet($factKey) ?? $this->findFactSet($this->skippedKey($factKey, $settings));
                        if (null !== $factSetId) {
                            ++$reused;
                        } else {
                            $content = $this->read($entry, $revision);
                            if (\strlen($content) > $settings->maxFileBytes) {
                                // Not parsed: large data tables (fonts, SDK definitions) would exhaust memory and hold no logic.
                                $factSetId = $this->insertSkipped($this->skippedKey($factKey, $settings), $entry, $extractor);
                            } else {
                                $analysis = $this->analyzer->analyze($content, $revision->commit, $entry->path);
                                $factSetId = $this->insertFacts($factKey, $entry, $extractor, $analysis);
                            }
                            ++$parsed;
                            if ($throttle > 0) {
                                usleep($throttle * 1000);
                            }
                        }
                    }
                    $this->statement('insertSnapshotFile', 'INSERT INTO snapshot_file (snapshot_id, path, content_sha, source, fact_set_id) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$snapshotId, $entry->path, $entry->contentSha, $entry->source, $factSetId]);
                }
            });
        }

        $this->database->execute("UPDATE snapshot SET status = 'complete', last_used_at = ? WHERE id = ?", [time(), $snapshotId]);
        $row = $this->database->one('SELECT * FROM snapshot WHERE id = ?', [$snapshotId]);
        \assert(null !== $row);

        return $this->result(Snapshot::fromRow($row), false, $extracted, $parsed, $reused, $started);
    }

    /**
     * Snapshots still "building" when the lock is free were left by a crashed or killed run.
     */
    public function recoverInterruptedBuilds(): int
    {
        return $this->database->execute("DELETE FROM snapshot WHERE status = 'building'");
    }

    private function read(SourceEntry $entry, Revision $revision): string
    {
        // Only `false`/null mean "unreadable": an empty file is valid content (vendor packages ship some).
        $content = null === $entry->absolutePath ? $this->blobs->read($entry->contentSha) : file_get_contents($entry->absolutePath);
        if (null === $content || false === $content) {
            throw new HistoryUnavailableException(\sprintf('The content of %s at %s is not available locally.', $entry->path, $revision->short()));
        }

        return $content;
    }

    /** Skipped fact sets depend on the size limit, so raising the limit re-extracts them. */
    private function skippedKey(string $factKey, IndexSettings $settings): string
    {
        return sha1($factKey . "\0skipped>" . $settings->maxFileBytes);
    }

    private function insertSkipped(string $factKey, SourceEntry $entry, string $extractor): int
    {
        $this->statement('insertFactSet', 'INSERT INTO fact_set (fact_key, content_sha, path, extractor, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$factKey, $entry->contentSha, $entry->path, $extractor, 'skipped', time()]);

        return (int) $this->database->pdo->lastInsertId();
    }

    private function findFactSet(string $factKey): ?int
    {
        $statement = $this->statement('findFactSet', 'SELECT id FROM fact_set WHERE fact_key = ?');
        $statement->execute([$factKey]);
        $id = $statement->fetchColumn();
        $statement->closeCursor();

        return false === $id ? null : (int) $id;
    }

    private function insertFacts(string $factKey, SourceEntry $entry, string $extractor, FileAnalysis $analysis): int
    {
        $this->statement('insertFactSet', 'INSERT INTO fact_set (fact_key, content_sha, path, extractor, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$factKey, $entry->contentSha, $entry->path, $extractor, $analysis->hasParseErrors() ? 'parse_error' : 'ok', time()]);
        $id = (int) $this->database->pdo->lastInsertId();

        $symbol = $this->statement('insertSymbol', 'INSERT INTO symbol (fact_set_id, symbol_key, display, kind, parent_key, start_line, end_line, signature_hash, token_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($analysis->symbols as $s) {
            $symbol->execute([$id, $s->id->key, $s->id->display, $s->kind->value, $s->parentKey, $s->startLine, $s->endLine, $s->signatureHash, $s->tokenHash]);
        }
        $edge = $this->statement('insertEdge', "INSERT INTO edge (fact_set_id, src_key, src_display, dst_key, dst_display, kind, strength, via, area, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'global', ?)");
        foreach ($analysis->references as $r) {
            $edge->execute([$id, $r->source->key, $r->source->display, $r->target->key, $r->target->display, $r->kind->value, $r->strength->value, $r->via, $r->line]);
        }
        $unresolved = $this->statement('insertUnresolved', 'INSERT INTO unresolved (fact_set_id, src_key, src_display, reason, expression, member, candidates, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($analysis->unresolved as $u) {
            $unresolved->execute([$id, $u->source->key, $u->source->display, $u->reason->value, $u->expression, $u->member, json_encode($u->candidates, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), $u->line]);
        }
        $error = $this->statement('insertParseError', 'INSERT INTO parse_error (fact_set_id, line, message) VALUES (?, ?, ?)');
        foreach ($analysis->parseErrors as $e) {
            $error->execute([$id, $e->line, $e->message]);
        }

        return $id;
    }

    private function result(Snapshot $snapshot, bool $reusedSnapshot, int $extracted, int $parsed, int $reused, int|float $started): BuildResult
    {
        $count = fn(string $table): int => (int) $this->database->scalar(
            "SELECT count(*) FROM {$table} t JOIN snapshot_file sf ON sf.fact_set_id = t.fact_set_id WHERE sf.snapshot_id = ?",
            [$snapshot->id],
        );

        return new BuildResult(
            $snapshot,
            $reusedSnapshot,
            $snapshot->fileCount,
            $extracted,
            $parsed,
            $reused,
            (int) $this->database->scalar("SELECT count(*) FROM snapshot_file sf JOIN fact_set f ON f.id = sf.fact_set_id WHERE sf.snapshot_id = ? AND f.status = 'parse_error'", [$snapshot->id]),
            (int) $this->database->scalar("SELECT count(*) FROM snapshot_file sf JOIN fact_set f ON f.id = sf.fact_set_id WHERE sf.snapshot_id = ? AND f.status = 'skipped'", [$snapshot->id]),
            $count('symbol'),
            $count('edge'),
            $count('unresolved'),
            round((hrtime(true) - $started) / 1e9, 2),
            round(memory_get_peak_usage(true) / 1048576, 1),
        );
    }

    private function statement(string $name, string $sql): \PDOStatement
    {
        return $this->statements[$name] ??= $this->database->pdo->prepare($sql);
    }
}
