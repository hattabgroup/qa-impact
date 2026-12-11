# Stage 13: Code changes inside Composer packages (0.1.3)

**Status:** In progress: 0.1.3 is prepared; a run on the CI server remains  
[← Stage 12](stage-12-frontend-tracing.md) · [Plan overview](README.md) · [Stage 14 →](stage-14-test-cases.md)

**Objective.** When a merge request installs, upgrades or removes a Composer package the project names, the report analyses the code that changed inside it, like the project's own code. Before, an upgrade gave a partial report (`vendor_packages_skipped`), because the Git diff shows only `composer.lock` and `vendor/` holds only the new version.

**Dependencies.** S4 (index and vendor states), S6 (impact analysis), S8 (deployment attribution), S12 (0.1.2).

**Constraints.**
- **Opt-in.** `vendor.diff_packages` is empty by default; with it empty, every report is the same as in 0.1.2.
- **Read-only and offline.** Nothing is downloaded and no credentials are needed. The cache is the only place written to.
- **Schema stays 1.1.** Package versions in the JSON wait for 0.2.
- **No index rebuild.** The setting is not part of the index settings hash: a snapshot that uses archived files differs by its content hash. Archived files are recorded with source `vendor`, so the index schema does not change.

| ID | Task |
|---|---|
| 13.1 | Setting `vendor.diff_packages` (fnmatch patterns on package names). `IndexSettings` carries it and the archive directory, `<cache_dir>/packages`. `VendorPackages` keeps each package's source reference. |
| 13.2 | `PackageArchive`: one directory per package version (sha1 of `version#reference`), written to a temporary directory and renamed, never rewritten. Only indexed files are kept. |
| 13.3 | `PackageSource`: a package version from `vendor/` when installed at that version, else the archive, else the package's Git clone (`ls-tree` and `cat-file` at the locked commit, saved to the archive). `archiveInstalled()` saves the installed versions of the named packages. |
| 13.4 | `SourceLister`: a named package at another version than the installed one is indexed from `PackageSource` instead of being skipped, so the side becomes `indexed` and configuration is compared `with_vendor`. |
| 13.5 | `VendorChanges`: for each named package that `composer.lock` moved in the range, the files that differ become `FileChange`s on `vendor/<name>/<path>`, with zero-context hunks from `git diff --no-index`. `ChangeSet::$outsideGit` and `BlobReader` read their contents. |
| 13.6 | `ImpactAnalyzer` archives the installed versions, then adds the package changes. The `vendor_packages_skipped` reason says when a named package's version could not be found. `MrAttribution` gives the package files to every delivery that changed `composer.lock`. The Markdown report lists the packages under "What changed". |
| 13.7 | Docs: [vendor-packages.md](../vendor-packages.md), the support matrix, `docs/ci.md`, the CHANGELOG. |

**Tests.** `tests/Integration/Impact/VendorPackageDiffTest.php`:
- An upgrade compared with the version an earlier run archived: the changed method and the new plugin reach their cron jobs, an unrelated job is not reached, status complete. Archiving twice saves once.
- The same upgrade with only the package's Git clone.
- An upgrade whose old version is nowhere: partial, the reason names the package, and the installed version is archived for the next time.
- Without the setting: the 0.1.2 behaviour.
- An install (files added, entry points added) and a removal (files deleted, the package's cron job removed).
- A deployment: the package files belong to the merge request that changed `composer.lock`, and the Markdown lists the package.
- Mutations: switching off the archive lookup in `SourceLister`, the clone lookup, the attribution or the file changes fails at least one test.

**Validation on real code** (2026-12-10, a local checkout of a 58-package project):
- A merge that upgraded two packages installed as Git clones (2.3.12 → 2.3.13 and 2.3.7 → 2.3.8). Without the setting: partial, `vendor_packages_skipped`, 0 changed symbols, 5 entry points. With the project's own vendor pattern (`acme/*`): base and head `indexed`, configuration compared `with_vendor`, 4 package files, 7 changed symbols, 2 configuration changes (a new plugin), 7 entry points including the two checkout pages the plugin affects. Only `truncated` remained as a partial reason.
- The archive of the project's 58 packages: 13 MB.

**Done when.**
- `make check-all` passes on PHP 8.3-8.6.
- On the CI server, with `QA_IMPACT_VENDOR_DIFF_PACKAGES` set to the project's own vendor, a deploy that upgrades a package lists its changed files under its merge request.
