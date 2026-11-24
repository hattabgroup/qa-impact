# Stage 2: Git change detection

**Status:** Planned  
[← Stage 1](stage-01-package-cli-foundation.md) · [Plan overview](README.md) · [Stage 3 →](stage-03-php-symbol-analysis.md)

**Objective.** Given a target repo and two refs, produce a deterministic `ChangeSet`.

**Dependencies.** S1.

**Owner.** Eng A. **Estimate:** 3–5 days.

**Comparison semantics**

| Mode | Base | Head | Equivalent |
|---|---|---|---|
| `--base=A --head=B` (explicit pair) | tree of A | tree of B | `git diff A B` (two-dot) |
| `--mr --target=T --head=B` | `git merge-base T B` | B | `git diff T...B` |

- In merge-request mode, more than one merge base (a criss-cross merge) exits 2 with a hint to pass `--base` explicitly.
- In CI, use `CI_MERGE_REQUEST_DIFF_BASE_SHA` as an explicit base. It is what GitLab displays.

| ID | Task |
|---|---|
| 2.1 | Write `GitRunner`, a symfony/process wrapper.<br>• Sets `LC_ALL=C`, `GIT_CONFIG_NOSYSTEM=1`, `--no-pager`, and timeouts.<br>• Typed errors, with history errors mapped to exit 4. |
| 2.2 | Write `RevisionResolver`: `rev-parse --verify <ref>^{commit}`, `rev-parse --is-shallow-repository`, and merge-base. A missing object in a shallow repo produces exit 4 with `git fetch --deepen`/`--unshallow` advice. The tool never fetches. |
| 2.3 | Write `DiffParser`.<br>• `git diff --raw -z -M50% --no-ext-diff --no-textconv` gives status and paths.<br>• `--numstat -z` detects binaries (`-\t-`).<br>• `-U0 --no-color` hunks give old and new `LineRange`s.<br>• Statuses A, M, D, R (with similarity), T. Submodules are recorded as `unsupported`.<br>• Pure insertions keep their old-side anchor, and pure deletions keep only old ranges. |
| 2.4 | Write `BlobReader`, a persistent `git cat-file --batch` process that reads `<rev>:<path>` without a checkout. |
| 2.5 | Add the `changes` command, which outputs `--format=json\|text` with files sorted by `(new_path ?? old_path)`. |
| 2.6 | Write the test helper `TempGitRepo`. It builds repos commit by commit in a temp dir, including shallow clones made with `git clone --depth=1 file://…`. |

**Runnable at end.** `bin/qa-impact changes --repo=/tmp/r --base=v1 --head=v2 --format=json`

```json
{"base":"9e1c…","head":"4a7d…","mode":"explicit","files":[
 {"status":"R","old_path":"src/Price.php","new_path":"src/Pricing/Price.php","similarity":92,
  "binary":false,"old_ranges":[[14,16]],"new_ranges":[[14,18]]},
 {"status":"A","old_path":null,"new_path":"logo.png","binary":true,"old_ranges":[],"new_ranges":[]}]}
```

**Negative tests**
- With an identical base and head, the output is `files: []` and the exit code is 0. This is the empty diff case.
- `--mr` on a `--depth=1` clone, where the merge base is absent, exits **4**.

**Definition of done.**
- Integration tests cover add, edit, delete, rename, rename+edit, binary, empty, shallow/missing history, a path with spaces or unicode, and criss-cross merge-base.
- Output is stable across 3 repeated runs, compared with a byte-diff.
