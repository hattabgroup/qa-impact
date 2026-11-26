# Stage 4: Repository and dependency index

**Status:** Done (2026-11-25)  
[← Stage 3](stage-03-php-symbol-analysis.md) · [Plan overview](README.md) · [Stage 5 →](stage-05-magento-adapter.md)

**Objective.** Use SQLite for files, symbols, relationships and evidence per revision. Start with a deterministic full rebuild, then add safe incremental reuse.

**Dependencies.** S3. The schema leaves room for S5 adapter facts.

**Owner.** Eng A. **Estimate:** 6–9 days.

**Requirement.** The PHP `pdo_sqlite` extension. Without it, `index:*` commands exit 2 with an install hint, and the index tests are skipped. The development host currently lacks it, so the index runs in the Docker images (`make check`).

## Data model

The schema is [src/Index/schema/001_initial.sql](../../src/Index/schema/001_initial.sql) (schema v1). Stage 5 moved it to v2 (adapter facts, derived edges with their own path); see [Stage 5](stage-05-magento-adapter.md#schema-v2). It is stored at `<cache_dir>/index.sqlite`, with the writer lock at `<cache_dir>/index.lock`.

| Table | Holds |
|---|---|
| `fact_set` | One per **(content SHA, path, extractor version)**: `fact_key = sha1(blob \0 path \0 "php@1")`. Immutable, with status `ok`, `parse_error` or `skipped`. |
| `symbol`, `edge`, `unresolved`, `parse_error` | Stage 3 facts, owned by a fact set (`ON DELETE CASCADE`) |
| `entry_point`, `snapshot_derived` | Created now, filled by the Magento adapter (Stage 5) |
| `snapshot` | One revision's view. Identity is **(commit, input_hash, content_hash)**. Status is `building` then `complete`, plus `vendor_state`. |
| `snapshot_file` | `path → content_sha, source (git/vendor), fact_set_id`. NULL when no extractor handles the file yet (XML until Stage 5). |
| `file_stat_cache` | `(size, mtime, inode) → content SHA` for untracked vendor files, so unchanged files are not re-read |

- **Content-keyed facts.** A new revision reuses every unchanged file's facts. An edited, renamed or deleted file simply points somewhere else, or nowhere. Stale edges cannot leak into a snapshot, because a snapshot only references the fact sets of the content it contains.
- **`input_hash`** covers the schema version, extractor versions, indexed extensions, `index.exclude`, `index.vendor` and `index.max_file_kb`. Changing any of them never reuses a snapshot built under other rules.
- **`content_hash`** is `sha1` of the sorted `(path, content SHA, source)` list. The same commit with a different installed `vendor/` gives a new snapshot.

## What a snapshot contains

- **Git files:** indexed file types (`php phtml xml graphqls json`) from `git ls-tree` of the commit. Everything is read from Git objects, never the working tree. Symlinks and submodules are skipped.
- **`index.exclude`** (fnmatch; a trailing `/` means the directory and everything below): `generated/ var/ pub/static/ pub/media/ node_modules/ dev/tests/ vendor/*/*/Test/ vendor/*/*/tests/ vendor/bin/`.
- **`index.max_file_kb`** (default 1024): larger PHP files are recorded as `skipped`, not parsed. In practice these are data tables such as TCPDF font maps (1.5 MB) and AWS SDK definitions, which would exhaust memory and contain no logic. Raising the limit re-extracts them.
- **Untracked `vendor/`** (`index.vendor: all | xml-only | none`):

| `vendor_state` | When |
|---|---|
| `tracked` | `vendor/autoload.php` is committed: vendor is indexed from Git like any path |
| `indexed` | `vendor/` is installed on disk and the revision's `composer.lock` equals the `composer.lock` on disk. Files are read from disk and hashed with Git's blob algorithm, using the stat cache. |
| `partial` | `vendor/` is installed from a **different** `composer.lock`. Only `vendor/<name>/` of the packages with the same version and reference in both lock files is indexed. The snapshot records the other packages (`vendor_skipped`), and the result is partial with reason `vendor_packages_skipped`, which names them. A dev version without a reference (a Composer path repository) never counts as the same. Added in schema version 4. |
| `unavailable` | `vendor/` is installed from a **different** `composer.lock` and no package matches, or a lock file cannot be read. Stage 6 reports the result as partial. |
| `none` / `disabled` | No `vendor/` directory, or `index.vendor: none` |

A stray tracked file such as `vendor/.htaccess`, which the internal Magento project has, does not make vendor "tracked". Composer path repositories symlinked into `vendor/` are followed once and never looped.

## Build, crash safety and concurrency

1. Take the writer lock: `flock` on `index.lock`. If it isn't acquired within `--lock-timeout` (default 60 s), exit **5**. Readers never lock.
2. Delete any snapshot still `building`. It belongs to a crashed or killed run (recovery).
3. List the files. If an identical `complete` snapshot exists, reuse it: nothing is parsed.
4. Insert a `building` snapshot. Then, in transactions of 200 files, reuse each file's fact set or extract and insert it. A killed batch rolls back as a whole; committed batches are reused by the next run.
5. Flip the snapshot to `complete` in a final statement.

WAL mode, `synchronous=NORMAL`, `busy_timeout=10s` and `foreign_keys=ON` are set. In CI, each job uses its own cache copy; only default-branch jobs push the cache (Stage 8).

## Commands

```
qa-impact index:build   [--rev=HEAD] [--rebuild] [--lock-timeout=60] [--format=text|json]
qa-impact index:verify  [--rev=HEAD]          # clean rebuild in a temp index, streamed comparison
qa-impact index:status                        # snapshots, sizes, vendor state
qa-impact index:callers "<symbol>" [--rev=HEAD]   # direct reverse edges (builds the snapshot if missing)
qa-impact index:gc      [--keep=10] [--vacuum]
```

**Lookups for Stage 6 (`IndexReader`):** `latestComplete`, `symbolsAt`, `findSymbol`, `callersOf` (reverse edges), `edgesFrom`, `implementorsOf`, `unresolvedIn` and `parseErrors`. Every result carries `SourceLocation(commit, path, line)`, in a stable order.

`CanonicalDump` streams an ID-free, timestamp-free text form of a snapshot. Each section is in a total SQL order with byte collation, so million-line snapshots are hashed and compared in constant memory.

## Runnable at end

The fixture is [AcmePricingFixture](../../tests/Support/AcmePricingFixture.php):

```
$ bin/qa-impact index:build --repo=<fixture> --rev=v2
Snapshot 1 of v2 (…) complete: 2 files, 2 PHP (2 parsed, 0 reused), 10 symbols, 4 edges, 0 unresolved, vendor: none, 0.02 s
$ bin/qa-impact index:build --repo=<fixture> --rev=v2
Snapshot 1 of v2 (…) complete: 2 files, 2 PHP (0 parsed, 2 reused), …
An identical snapshot was already indexed; nothing was parsed.
$ bin/qa-impact index:callers 'Acme\Pricing\Calculator::total()' --repo=<fixture> --rev=v2
Declared: src/Pricing/Calculator.php:11-19
1 direct caller(s)/reference(s):
  call          inferred Acme\Pricing\Cart::checkout()  src/Pricing/Cart.php:16  (via property $calculator)
$ bin/qa-impact index:verify --repo=<fixture> --rev=v2
Snapshot 1 of v2 (…) equals a clean rebuild (17 dump lines, sha1 …).
```

## Tests and negative tests

| Case | Result |
|---|---|
| Incremental equals clean rebuild after an **edit**, **rename** or **delete** | Canonical dumps are identical. Only the new content is parsed: 1, 1 and 0 files respectively. |
| Deleted file | Later snapshots have no edges from it; the older snapshot keeps its own |
| Build **killed with SIGKILL** mid-run (real subprocess) | No `complete` snapshot remains. The next build removes the `building` one and completes. |
| Second writer while the lock is held, with `--lock-timeout=1` | exit **5**, `Another QA Impact process is writing the index … (waited 1 s)` |
| Corrupted stored edge | `index:verify` exits **1** and shows the differing lines |
| `verify` without a snapshot | exit 2 |
| Index written by a newer schema | exit 2, `created by a newer QA Impact (schema 99; this version supports 1)` |
| Vendor: lock matches, stat cache, tracked `vendor/.htaccess`, lock differs, empty PHP file | `indexed`, warm build reuses the snapshot with an unchanged stat cache, `unavailable` |
| GC | Keeps the N most recent snapshots and their facts; `--keep=0` empties the index |

## Definition of done

| Criterion | Evidence |
|---|---|
| All three equivalence cases byte-equal | `IndexBuilderTest::testIncrementalBuildEqualsCleanRebuild` (edit, rename, delete) |
| Crash-recovery and lock tests pass | `IndexCommandsTest` (SIGKILL subprocess, `--lock-timeout=1` gives exit 5) |
| Warm rebuild of an unchanged revision parses 0 files | Fixture and real repository (below) |
| Quality gates | 103 tests and 409 assertions, green on PHP 8.3.37, 8.4.28 and 8.5.13. PHPStan level 8 is clean. On the host without `pdo_sqlite`, 15 tests are skipped and the rest pass. |

## Real-repository check (internal Magento 2.4.7-p4, read-only, Docker PHP 8.3)

| Run | Files / PHP | Time | Peak memory | Result |
|---|---|---|---|---|
| Cold, `index.vendor: none` | 1,728 / 1,273 | 5.4 s | n/a | 11,871 symbols, 20,100 edges |
| `index:verify`, no vendor | 43,014 dump lines | 6.3 s | n/a | equals a clean rebuild |
| Cold, `index.vendor: all` (vendor installed, lock matches) | 52,073 / 44,677 | **262 s** | **136 MB** | 377,020 symbols, 511,443 edges, 144,275 unresolved. 1 vendor parse error, 5 skipped (font and SDK tables). |
| Warm, same revision | n/a | **4.1 s** | n/a | 0 parsed |
| `index:verify`, with vendor | 1,084,817 dump lines | 283 s | < 1 GB | equals a clean rebuild |

**Index size: 426 MB** with vendor and about 20 MB without. That matters for CI caching; see open decision D13.

## Bugs found by the real repository, all fixed with regression tests

1. **Vendor detection:** a tracked `vendor/.htaccess` made vendor look committed, so 55k installed vendor PHP files would have been ignored. "Tracked" now means `vendor/autoload.php` is committed.
2. **Empty files:** 0-byte vendor PHP files were treated as unreadable (exit 4). `'' ?: null` turned an empty string into "missing".
3. **Memory:** 1.5 MB PDF font tables exhausted PHP's 128 MB default and crashed with exit 255. Three fixes: the `index.max_file_kb` cap; `bin/qa-impact` raises the limit to 1 GB like Composer (override with `QA_IMPACT_MEMORY_LIMIT`); and fatal errors now print one `[ERROR]` line with a hint and exit 1.
4. **Verify memory:** `index:verify` loaded both million-line dumps into memory. It now streams them.

## Deviations from the original plan

- **Two extra commands:** `index:status` and `index:callers`.
- **Snapshot identity** includes a `content_hash`, so the same commit with a different installed vendor tree is a new snapshot, and an identical one is reused as a whole.
- **Fact keys include the path,** because the file pseudo-symbol and file-level edges carry it. A pure rename therefore re-parses that one file.
- **Facts are committed in batches of 200 files,** each batch atomic, rather than one transaction per file. It is faster, and recovery keeps every committed batch.
- **New settings:** `index.exclude` and `index.max_file_kb`.
- **Test-only throttle** `QA_IMPACT_TEST_THROTTLE_MS` slows extraction so the SIGKILL test can interrupt a build.

## Files

```
src/Index/schema/001_initial.sql
src/Index/{IndexDatabase,Migrator,BuildLock,IndexSettings,SourceEntry,SourceLister,SourceListing,
           IndexBuilder,BuildResult,Snapshot,IndexReader,IndexedEdge,IndexedSymbol,IndexedUnresolved,
           CanonicalDump,GarbageCollector,IndexService}.php
src/Cli/Command/{IndexBuildCommand,IndexVerifyCommand,IndexStatusCommand,IndexCallersCommand,IndexGcCommand}.php
bin/qa-impact                       (memory floor, fatal-error handler)
tests/Integration/Index/IndexBuilderTest.php
tests/Integration/Cli/IndexCommandsTest.php
```

## Notes for Stage 5

- Add XML extractors (`magento-di@1`, `magento-webapi@1`, …) through `IndexSettings::extractorFor()`. Path context, such as the area from `etc/frontend/di.xml`, is already part of the fact key.
- Merged, multi-file facts (module order from `app/etc/config.php`, effective preferences per area) go into `snapshot_derived`, keyed by the inputs' content hashes.
- `entry_point` is ready for REST routes, controllers, cron jobs and consumers.
