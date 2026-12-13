# Stage L9: GitHub Actions

**Status:** In progress  
[← L8](l08-example-fixtures.md) · [Plan overview](README.md) · [L10 →](l10-validation.md)

**Objective.** Laravel teams run QA Impact on pull requests with one `uses:` line, and get the report in the job summary, as an artifact, and optionally as one pull request comment.

**Dependencies.** L3. Estimate: 5–8 days.

| ID | Task |
|---|---|
| L9.1 | **Done.** A composite `action.yml` at the repo root (`uses: hattabgroup/qa-impact@v0.2`) runs `ci/github/analyze.sh`, which runs `qa-impact` when it is on the PATH and otherwise the image (input `image`, default `ghcr.io/hattabgroup/qa-impact:0.2`) with the repository, the index cache and the state file mounted at the same paths, and every `QA_IMPACT_*` variable passed in (the action's own `QA_IMPACT_ACTION_*` inputs stay outside). Modes (input `mode`; empty: `pr` on `pull_request` events, `push` otherwise): `pr` (`--mr --target=origin/$GITHUB_BASE_REF --head=<the PR's head commit>`; without the base branch in the checkout it exits 2 and asks for `fetch-depth: 0`), `push` (`--base=<event.before> --head=$GITHUB_SHA`; a new branch, whose `before` is all zeros, uses the pushed commit's parent; input `base` overrides), and `deployed` (`--deployed --environment --state-file`, the state file restored and saved through `actions/cache`: a new entry per run, the latest restored by its prefix, saved when the report was written). Other inputs: `out`, `catalogs`, `environment`, `working-directory`. `SOURCE_DATE_EPOCH` is the head commit's date. Outputs: `exit-code`, `status` (complete, partial, failed), `report-dir`; the step exits with the tool's code (L9.2 maps them). It prints `Reproduce locally: qa-impact analyze …`. Tests: `GitHubActionTest` (the action's steps and outputs; a pull request against its base branch on the laravel-shop example, and without the base branch; a push, and a new branch; two deployments; the image run with a stand-in `docker`; an unknown mode). |
| L9.2 | The index cache uses `actions/cache`, keyed on `composer.lock`, saved on the default branch only. Exit codes: 3 becomes a warning, 4 deepens the fetch and reruns, 5 retries. |
| L9.3 | Outputs: the artifact; `$GITHUB_STEP_SUMMARY` from a new `report:render --format=summary`; with `comment: true` (D20), one pull request comment from `report:render --format=comment` and `ci/github/comment.sh`, carrying a marker and the result hash so reruns update it in place. Fork pull requests are skipped. |
| L9.4 | `src/Ci/MrAttribution.php` reads GitHub's "Merge pull request #N" and squash "(#N)" messages. |
| L9.5 | `docs/ci-github.md`, example workflows, `action-selftest.yml`, and a release step that moves the `v0.2` tag. |

**Done when.** `action-selftest.yml` passes on a pull request (summary, artifact, one comment updated in place on a rerun) and on a push.
