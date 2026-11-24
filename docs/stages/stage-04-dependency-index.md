# Stage 4: Repository and dependency index

**Status:** Planned  
[← Stage 3](stage-03-php-symbol-analysis.md) · [Plan overview](README.md) · [Stage 5 →](stage-05-magento-adapter.md)

**Objective.** Use SQLite for files, symbols, relationships and evidence per revision. Start with a deterministic full rebuild, then add safe incremental reuse.

**Dependencies.** S3. The schema leaves room for S5 adapter facts.

**Owner.** Eng A. **Estimate:** 6–9 days.

**Schema (v1).**
```sql
meta(key TEXT PRIMARY KEY, value TEXT)          -- schema_version, tool_version
fact_set(id INTEGER PK, fact_key TEXT UNIQUE,   -- sha256(content_sha|path_context|extractor_id@version)
         content_sha TEXT, extractor TEXT, status TEXT, error TEXT)
symbol(fact_set_id, symbol_key, display, kind, start_line, end_line, sig_hash, body_hash)
edge(fact_set_id, src_key, dst_key, kind, strength, area, line)   -- kind: call|new|static_call|extends|implements|
                                                                  --   di_preference|plugin|observer|route|cron|consumer|virtual_type
entry_point(fact_set_id, ep_id, kind, area, target_key, line)
unresolved(fact_set_id, src_key, reason, expr_text, line)
snapshot(id PK, commit_sha, input_hash, status CHECK(status IN('building','complete')), created_at)
snapshot_file(snapshot_id, path, content_sha, module, fact_set_id)   -- PK(snapshot_id, path)
snapshot_derived(snapshot_id, adapter, input_hash, fact_set_id)      -- merged multi-file facts (S5)
CREATE INDEX edge_dst ON edge(dst_key);  CREATE INDEX edge_src ON edge(src_key); …
```
- **Per-file facts are keyed by content hash.** The fact key combines the Git blob SHA (or the file sha256 for untracked vendor), the path context (for example the area derived from `etc/frontend/`), and the extractor version. Facts are therefore immutable and shared across revisions.
- **A snapshot is a revision-level view.** It is a set of `path → fact_set` rows plus the derived facts.

**Lookups (`IndexReader`).**
- `symbolsAt(snapshot, path)`
- `callersOf(snapshot, key)`, which uses reverse edges
- `implementorsOf`, `bindingsFor(snapshot, key, area)` and `entryPointsReaching`
- `unresolvedIn(snapshot, key)`

**Invalidation and reuse**

| Change | Effect |
|---|---|
| Edit, rename or delete | The new snapshot simply contains different `snapshot_file` rows. Stale edges cannot leak because edges belong to fact sets and fact sets belong to content. A deleted file is absent from the snapshot. |
| Package change (`composer.lock` hash differs) | Re-hash the vendor files. Unchanged files reuse their fact sets. |
| Adapter or extractor version change, or a change to `input_hash` (config) | Builds new fact keys. Old facts become unreachable. |
| Garbage collection | `index:gc --keep=N` deletes snapshots by LRU and then orphan fact sets. |

**Untracked `vendor/`.** Vendor content is read from the filesystem, and the snapshot records `vendor_lock_hash`.
- The base side of a diff may need a vendor tree that is not on disk. That happens when `composer.lock` changed in the range.
- In that case the snapshot is marked `vendor_side_unavailable`, which makes the result partial (Stage 6), unless `--vendor-dir-base=<path>` is supplied.

**Crash safety and concurrency**
- WAL mode and `busy_timeout=10s`.
- Each fact set is inserted in one transaction.
- A snapshot is created as `building` and flipped to `complete` in the final transaction. Readers ignore `building` snapshots, and the next build deletes them (recovery).
- Writers take an exclusive `flock` on `<cache_dir>/index.lock`, and a timeout gives exit 5. Readers don't lock.
- In CI, each job works on its own cache copy (GitLab cache is per-job). Only default-branch jobs push the cache (`policy: pull-push`), and MR jobs use `pull`.

| ID | Task |
|---|---|
| 4.1 | `schema.sql` and `Migrator` (versioned, forward-only). If the schema version is newer than the tool, the tool refuses with exit 2. |
| 4.2 | `IndexBuilder` full rebuild: `git ls-tree -r -z <rev>`, path filters, and sorted processing order. |
| 4.3 | `SnapshotStore` building-to-complete lifecycle and recovery. |
| 4.4 | Incremental reuse by fact key, with a counter for parsed versus reused files. |
| 4.5 | `BuildLock` and timeout mapped to exit 5. |
| 4.6 | `CanonicalDump`: a sorted, ID-free text dump of a snapshot. `index:verify --rev=X` rebuilds into a temp DB and diffs it. |
| 4.7 | `index:build --rev=X [--rebuild]` and `index:gc` commands. |

**Runnable at end.**
```
$ bin/qa-impact index:build --repo=. --rev=HEAD
Snapshot 4a7d… complete: 1 284 files (1 280 reused, 4 parsed), 9 731 symbols, 22 410 edges, 1.9 s
```

**Equivalence tests**
- For edit, rename and delete cases, the canonical dump of an incremental build equals that of a clean rebuild.
- A process killed mid-build (SIGKILL in a test) leaves no `complete` snapshot, and the next run recovers and completes.

**Negative test.** A second writer holding the lock beyond `--lock-timeout=1` exits **5**.

**Definition of done.**
- All three equivalence cases are byte-equal.
- The crash-recovery and lock tests pass.
- A warm rebuild of an unchanged revision parses 0 files.
