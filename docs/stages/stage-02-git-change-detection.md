# Stage 2: Git change detection

**Status:** Done (2026-11-24). Covers tickets QI-003, QI-004 and QI-005.  
[← Stage 1](stage-01-package-cli-foundation.md) · [Plan overview](README.md) · [Stage 3 →](stage-03-php-symbol-analysis.md)

**Objective.** Given a target repo and two refs, produce a deterministic `ChangeSet`.

**Dependencies.** S1.

**Owner.** Eng A. **Estimate:** 3–5 days.

## Comparison semantics

| Mode | Base | Head | Equivalent |
|---|---|---|---|
| `--base=A --head=B` (explicit pair) | tree of A | tree of B | `git diff A B` (two-dot) |
| `--mr --target=T --head=B` | `git merge-base T B` | B | `git diff T...B` |

- `--head` defaults to `HEAD`.
- In merge-request mode, more than one merge base (a criss-cross merge) exits **2** and names the bases. The message asks for `--base` to be passed explicitly.
- Histories with no common ancestor exit **2** and suggest the explicit pair.
- In GitLab CI, use the explicit pair `--base="$CI_MERGE_REQUEST_DIFF_BASE_SHA" --head="$CI_COMMIT_SHA"`. That base is what GitLab displays for the MR.
- A ref that is missing in a **shallow** clone exits **4**, as does a merge base that is missing there. The message gives `git fetch --deepen`/`--unshallow` advice. In a full clone, a missing ref exits **2**. The tool never fetches.

## Tasks

| ID | Task | Result |
|---|---|---|
| 2.1 | `GitRunner` | Done. Runs `git --no-pager -C <repo> -c core.quotepath=off …` through symfony/process. Environment: `LC_ALL=C`, `GIT_OPTIONAL_LOCKS=0` (never refreshes or locks the index), `GIT_NO_LAZY_FETCH=1` (never fetches from a promisor remote) and `GIT_TERMINAL_PROMPT=0`. It also unsets `GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE` and similar variables, which would otherwise redirect git when the tool runs from a hook. A timeout raises `TransientException` (exit 5). Git's "dubious ownership" refusal raises exit 2 with the `safe.directory` command to run. |
| 2.2 | `RevisionResolver` | Done. Uses `rev-parse --verify --quiet --end-of-options <ref>^{commit}`. Refs starting with `-` are rejected, which prevents option injection. Also uses `rev-parse --is-shallow-repository` and `merge-base --all`. |
| 2.3 | `DiffParser` and `ChangeDetector` | Done. Three read-only diffs of the same two commits: `--raw -z --no-abbrev` (status, modes, blob SHAs, paths), `--numstat -z` (line counts, binary detection) and `-U0` (hunks). Patch blocks are matched to files **by their `---`/`+++` paths**, because a type change produces two patch blocks. Hunk bodies are consumed by line count, so a removed `-- comment` line (printed as `--- comment`) is never misread as a header. |
| 2.4 | `BlobReader` | Done. A single long-lived `git cat-file --batch` process. `read('<sha>')` or `read('<rev>:<path>')` returns the exact bytes, or `null` for missing objects and non-blobs. It handles large and binary content, and restarts after `close()`. |
| 2.5 | `changes` command | Done. `--format=text\|json`. Files are sorted in **byte order** (`strcmp`) by new path, then old path. |
| 2.6 | `TempGitRepo` test helper | Done. Builds repos commit by commit with a fixed author, committer and clock, and isolates the user's Git config. Commit SHAs are therefore identical on every machine, which keeps the golden file stable. It also covers branches, merges, gitlinks and shallow clones over `file://`. |

## Determinism

The same two commits always produce byte-identical output, regardless of the user's or repository's Git config. Every option that config could change is pinned on the command line (`ChangeDetector::DIFF_OPTIONS`):

```
--no-color --no-ext-diff --no-textconv --no-relative --find-renames=50% -l2000
--diff-algorithm=histogram --indent-heuristic --inter-hunk-context=0
--ignore-submodules=none --src-prefix=a/ --dst-prefix=b/   (+ -c diff.suppressBlankEmpty=false for -U0)
```

If more than 2,000 files change, Git skips rename detection. The ChangeSet then carries a warning saying so, and renames appear as a deletion plus an addition.

## ChangeSet format (JSON, `format_version: 1`)

```json
{
    "format_version": 1,
    "mode": "explicit",
    "base": {"ref": "v1", "commit": "948bd846417212aa49c98fcfc741108017e57024"},
    "head": {"ref": "v2", "commit": "29a845395d38e90679ba427ea6eeb71220d38049"},
    "target": null,
    "shallow": false,
    "warnings": [],
    "files": [
        {
            "status": "R",
            "old_path": "src/Price.php",
            "new_path": "src/Pricing/Price.php",
            "kind": "file",
            "old_mode": "100644", "new_mode": "100644",
            "old_blob": "732ef61…", "new_blob": "94ef30c…",
            "similarity": 93,
            "binary": false,
            "unsupported": false,
            "added_lines": 1, "deleted_lines": 1,
            "old_ranges": [[15,15]],
            "new_ranges": [[15,15]],
            "hunks": [[15,1,15,1]]
        }
    ]
}
```

| Field | Meaning |
|---|---|
| `status` | `A`, `M`, `D`, `R`, `T` (type change, e.g. file → symlink). `C` is reserved; copy detection is off. |
| `kind` | `file`, `symlink` or `submodule` (derived from the Git mode). Submodules have `unsupported: true` and no ranges. |
| `old_blob` / `new_blob` | Full blob SHAs, so Stage 3 reads either side with `BlobReader` and never needs a checkout |
| `old_ranges` / `new_ranges` | Inclusive, 1-based changed lines on each side. Empty for binary files, submodules, pure renames and mode-only changes. |
| `hunks` | `[old_start, old_lines, new_start, new_lines]`. When a side has 0 lines, its start is the **anchor**: for a pure insertion, `old_start` is the line after which lines were added. |

The full reference output is [tests/Fixtures/changes/explicit-v1-v2.json](../../tests/Fixtures/changes/explicit-v1-v2.json).

## Runnable at end

```
$ bin/qa-impact changes --repo=/path/to/repo --base=v1 --head=v2
Comparing v1 (948bd84) .. v2 (29a8453)  [explicit]
5 files changed
  M     README.md   +2 -0   new 4-5
  A     assets/logo.png   binary
  D     obsolete.txt   +0 -1   old 1
  R093  src/Price.php -> src/Pricing/Price.php   +1 -1   old 15   new 15
  R100  src/Legacy/Helper.php -> src/Support/Helper.php   +0 -0

$ bin/qa-impact changes --repo=. --mr --target=origin/main --format=json
```

## Negative tests

| Case | Result |
|---|---|
| Identical base and head (or two commits with the same tree) | `files: []`, exit 0 |
| `--mr` on a `--depth=1` clone, where the merge base is absent | exit **4**: `No merge base between origin/main and HEAD in this shallow clone. Fetch more history…` |
| Target branch absent from a single-branch shallow clone | exit **4** |
| Criss-cross merge in `--mr` mode | exit **2**, listing both merge bases |
| Unknown ref, or a ref starting with `-` | exit **2** |
| Unrelated histories in `--mr` mode | exit **2** |
| Invalid option combinations (`--mr` without `--target`, `--base` with `--mr`, …) | exit **2** |

## Definition of done

| Criterion | Evidence |
|---|---|
| Add, edit, delete, rename, rename+edit, binary, empty, shallow or missing history, unusual paths, criss-cross | `ChangeDetectorTest` (15 tests). Also covers mode change, type change, submodule, paths with spaces, unicode, quotes, tabs and backslashes, and numeric file names sorted in byte order. |
| Output is stable across 3 runs, compared byte for byte | `ChangesCommandTest::testJsonMatchesGoldenFileAndIsStableAcrossRuns`. It runs the CLI 3 times, compares the outputs, and compares them with the golden file. |
| Target repository untouched | Tests assert that `.git/index` keeps the same mtime and hash, and that `git status` is unchanged, including with uncommitted files present |
| Quality gates | 63 tests and 242 assertions, green on PHP 8.3.37, 8.4.28 and 8.5.13 (Git 2.47) and on the host (PHP 8.3.6, Git 2.43). PHPStan level 8 is clean, and the golden output is identical across both Git versions. |

**Real-repository check (read-only).** These runs used the internal Magento 2.4.7-p4 project:
- 42 files changed: 0.12 s.
- 174 files: 0.22 s.
- Root commit to HEAD, 2,324 files including 76 binaries: 1.3 s and 96 MB.
- `--mr` worked.
- `HEAD~200` correctly exited 2, because the first-parent history is only 90 commits deep.
- The repository's index was byte-identical before and after.

## Deviations from the original plan

- **`GIT_CONFIG_NOSYSTEM` is not set.** Ignoring system and global config would break `safe.directory`, which CI images set at system level. Determinism comes from pinning every output-affecting diff option instead. Stage 1's `TargetRepository` now uses `GitRunner` too.
- **`hunks` were added to the JSON** alongside `old_ranges`/`new_ranges`, so insertion and deletion anchors are kept.
- **`Support\Json` writer added.** It produces stable, review-friendly JSON with short scalar lists on one line, and later reports will reuse it.
- **Git requirement: 2.30 or newer** (`--end-of-options`, `--no-relative`). Tested with Git 2.43 and 2.47.

## Files

```
src/Change/{ChangeSet,FileChange,Hunk,LineRange,Revision,ChangeStatus,FileKind,ComparisonMode}.php
src/Git/{GitRunner,GitResult,GitCommandException,RevisionResolver,DiffParser,ChangeDetector,BlobReader}.php
src/Exception/{HistoryUnavailableException,TransientException}.php
src/Support/Json.php
src/Cli/Command/ChangesCommand.php
tests/Support/TempGitRepo.php
tests/Unit/Git/DiffParserTest.php
tests/Integration/Git/{ChangeDetectorTest,BlobReaderTest}.php
tests/Integration/Cli/ChangesCommandTest.php
tests/Fixtures/changes/explicit-v1-v2.json
```

To regenerate the golden file after an intended format change, run `QA_IMPACT_UPDATE_GOLDEN=1 vendor/bin/phpunit --filter Golden`. Review the diff before committing it.

## Notes for Stage 3

- Use `FileChange::oldRanges()` with `BlobReader::read($change->oldBlob)` for the base side, and `newRanges()` with `newBlob` for the head side.
- Skip files where `binary`, `isSubmodule()` or a non-`file` kind is set.
- A rename with `similarity: 100` has no ranges. Its symbols are moved, not modified, so Stage 3 compares the symbol tables of both sides.
