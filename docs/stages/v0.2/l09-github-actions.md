# Stage L9: GitHub Actions

**Status:** Not started  
[← L8](l08-example-fixtures.md) · [Plan overview](README.md) · [L10 →](l10-validation.md)

**Objective.** Laravel teams run QA Impact on pull requests with one `uses:` line, and get the report in the job summary, as an artifact, and optionally as one pull request comment.

**Dependencies.** L3. Estimate: 5–8 days.

| ID | Task |
|---|---|
| L9.1 | A composite `action.yml` at the repo root (`uses: hattabgroup/qa-impact@v0.2`) that runs `ghcr.io/hattabgroup/qa-impact:0.2`. Modes: `pr` (`--mr --target=origin/$GITHUB_BASE_REF`, needs `fetch-depth: 0`), `push`, and `deployed` (state file through `actions/cache`). |
| L9.2 | The index cache uses `actions/cache`, keyed on `composer.lock`, saved on the default branch only. Exit codes: 3 becomes a warning, 4 deepens the fetch and reruns, 5 retries. |
| L9.3 | Outputs: the artifact; `$GITHUB_STEP_SUMMARY` from a new `report:render --format=summary`; with `comment: true` (D20), one pull request comment from `report:render --format=comment` and `ci/github/comment.sh`, carrying a marker and the result hash so reruns update it in place. Fork pull requests are skipped. |
| L9.4 | `src/Ci/MrAttribution.php` reads GitHub's "Merge pull request #N" and squash "(#N)" messages. |
| L9.5 | `docs/ci-github.md`, example workflows, `action-selftest.yml`, and a release step that moves the `v0.2` tag. |

**Done when.** `action-selftest.yml` passes on a pull request (summary, artifact, one comment updated in place on a rerun) and on a push.
