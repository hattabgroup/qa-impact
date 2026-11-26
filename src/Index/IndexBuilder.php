<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Change\Revision;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Git\BlobReader;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Extraction\FileFacts;

/**
 * Builds the snapshot of one revision. Callers must hold the BuildLock.
 *
 *  1. Delete snapshots left in "building" state by an interrupted run (recovery).
 *  2. List the revision's files; if an identical complete snapshot exists, reuse it.
 *  3. Otherwise create a "building" snapshot and, per file, reuse the fact set with the same
 *     (content, path, extractors) or extract and insert a new one, in batched transactions.
 *  4. Let each adapter derive its multi-file facts (reused when a snapshot with the same content
 *     and settings derived them before).
 *  5. Mark the snapshot "complete" in a final statement. Readers only ever see complete snapshots.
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
            $extracted = \count(array_filter($listing->entries, static fn(SourceEntry $e): bool => null !== $settings->extractorIdFor($e->path)));

            return $this->result($snapshot, true, $extracted, 0, $extracted, 0.0, $started);
        }

        $snapshotId = $this->database->transaction(function () use ($revision, $inputHash, $contentHash, $listing, $now): int {
            $this->database->execute(
                "INSERT INTO snapshot (commit_sha, input_hash, content_hash, status, vendor_state, vendor_skipped, file_count, created_at, last_used_at) VALUES (?, ?, ?, 'building', ?, ?, ?, ?, ?)",
                [$revision->commit, $inputHash, $contentHash, $listing->vendorState, json_encode($listing->vendorSkipped, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), \count($listing->entries), $now, $now],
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
                    $extractor = $settings->extractorIdFor($entry->path);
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
                                $factSetId = $this->insertFacts($factKey, $entry, $extractor, $this->extract($settings, $content, $revision, $entry));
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

        $deriveStarted = hrtime(true);
        $view = new SnapshotView($this->database, $snapshotId, $revision->commit);
        foreach ($settings->adapters as $adapter) {
            $this->derive($adapter, $view, $inputHash, $contentHash);
        }
        $deriveSeconds = (hrtime(true) - $deriveStarted) / 1e9;

        $this->database->execute("UPDATE snapshot SET status = 'complete', last_used_at = ? WHERE id = ?", [time(), $snapshotId]);
        $row = $this->database->one('SELECT * FROM snapshot WHERE id = ?', [$snapshotId]);
        \assert(null !== $row);

        return $this->result(Snapshot::fromRow($row), false, $extracted, $parsed, $reused, $deriveSeconds, $started);
    }

    /**
     * Derived facts depend on the whole snapshot, so they are keyed by its content and settings:
     * an identical file set (another commit with the same tree) reuses them.
     */
    private function derive(FrameworkAdapter $adapter, SnapshotView $view, string $inputHash, string $contentHash): void
    {
        $extractor = $adapter->id() . '-derived@' . $adapter->version();
        $factKey = sha1($extractor . "\0" . $inputHash . "\0" . $contentHash);
        $this->database->transaction(function () use ($adapter, $view, $extractor, $factKey, $contentHash, $inputHash): void {
            $factSetId = $this->findFactSet($factKey) ?? $this->insertDerived($factKey, $contentHash, $extractor, $adapter->derive($view));
            $this->database->execute('INSERT INTO snapshot_derived (snapshot_id, adapter, input_hash, fact_set_id) VALUES (?, ?, ?, ?)', [$view->snapshotId, $adapter->id(), $inputHash, $factSetId]);
        });
    }

    private function insertDerived(string $factKey, string $contentHash, string $extractor, DerivedFacts $facts): int
    {
        $this->statement('insertFactSet', 'INSERT INTO fact_set (fact_key, content_sha, path, extractor, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$factKey, $contentHash, '', $extractor, 'ok', time()]);
        $id = (int) $this->database->pdo->lastInsertId();

        $edge = $this->statement('insertDerivedEdge', 'INSERT INTO edge (fact_set_id, src_key, src_display, dst_key, dst_display, kind, strength, via, area, path, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($facts->edges as $e) {
            $edge->execute([$id, $e->source->key, $e->source->display, $e->target->key, $e->target->display, $e->kind, $e->strength->value, $e->via, $e->area, $e->path, $e->line]);
        }
        $entryPoint = $this->statement('insertEntryPoint', 'INSERT INTO entry_point (fact_set_id, ep_id, kind, area, target_key, target_display, strength, via, module, path, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($facts->entryPoints as $ep) {
            $entryPoint->execute([$id, $ep->id, $ep->kind, $ep->area, $ep->target->key, $ep->target->display, $ep->strength->value, $ep->via, $ep->module, $ep->location->path, $ep->location->startLine]);
        }
        $module = $this->statement('insertModule', 'INSERT INTO module (fact_set_id, name, type, root, status, sequence, path, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($facts->components as $c) {
            $module->execute([$id, $c->name, $c->type, $c->root, $c->status, $c->sequence, $c->path, $c->line]);
        }
        $issue = $this->statement('insertIssue', 'INSERT INTO issue (fact_set_id, code, subject, message, path, line) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($facts->issues as $i) {
            $issue->execute([$id, $i->code, $i->subject, $i->message, $i->path, $i->line]);
        }

        return $id;
    }

    private function extract(IndexSettings $settings, string $content, Revision $revision, SourceEntry $entry): FileFacts
    {
        $facts = new FileFacts();
        foreach ($settings->extractorsFor($entry->path) as $extractor) {
            $facts = $facts->merge($extractor->extract($content, $revision->commit, $entry->path));
        }

        return $facts;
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

    private function insertFacts(string $factKey, SourceEntry $entry, string $extractor, FileFacts $analysis): int
    {
        $this->statement('insertFactSet', 'INSERT INTO fact_set (fact_key, content_sha, path, extractor, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$factKey, $entry->contentSha, $entry->path, $extractor, $analysis->hasParseErrors() ? 'parse_error' : 'ok', time()]);
        $id = (int) $this->database->pdo->lastInsertId();

        $symbol = $this->statement('insertSymbol', 'INSERT INTO symbol (fact_set_id, symbol_key, display, kind, parent_key, start_line, end_line, signature_hash, token_hash, flags) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($analysis->symbols as $s) {
            $symbol->execute([$id, $s->id->key, $s->id->display, $s->kind->value, $s->parentKey, $s->startLine, $s->endLine, $s->signatureHash, $s->tokenHash, $s->flags]);
        }
        $config = $this->statement('insertConfigFact', 'INSERT INTO config_fact (fact_set_id, type, area, subject, name, value, data, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($analysis->config as $c) {
            $config->execute([$id, $c->type, $c->area, $c->subject, $c->name, $c->value, json_encode((object) $c->data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), $c->line]);
        }
        // PHP code is area-independent: '*' (every area).
        $edge = $this->statement('insertEdge', "INSERT INTO edge (fact_set_id, src_key, src_display, dst_key, dst_display, kind, strength, via, area, line) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '*', ?)");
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

    private function result(Snapshot $snapshot, bool $reusedSnapshot, int $extracted, int $parsed, int $reused, float $deriveSeconds, int|float $started): BuildResult
    {
        $count = fn(string $table): int => (int) $this->database->scalar(
            "SELECT count(*) FROM {$table} t JOIN snapshot_file sf ON sf.fact_set_id = t.fact_set_id WHERE sf.snapshot_id = ?",
            [$snapshot->id],
        );
        $derivedEdges = (int) $this->database->scalar('SELECT count(*) FROM edge e JOIN snapshot_derived d ON d.fact_set_id = e.fact_set_id WHERE d.snapshot_id = ?', [$snapshot->id]);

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
            $count('edge') + $derivedEdges,
            $count('unresolved'),
            round((hrtime(true) - $started) / 1e9, 2),
            round(memory_get_peak_usage(true) / 1048576, 1),
            (new IndexReader($this->database))->adapterSummaries($snapshot),
            round($deriveSeconds, 2),
        );
    }

    private function statement(string $name, string $sql): \PDOStatement
    {
        return $this->statements[$name] ??= $this->database->pdo->prepare($sql);
    }
}
