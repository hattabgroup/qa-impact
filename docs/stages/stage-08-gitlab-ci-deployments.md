# Stage 8: GitLab CI and the deployed revision

**Status:** Planned  
[← Stage 7](stage-07-qa-scenarios-reports.md) · [Plan overview](README.md) · [Stage 9 →](stage-09-validation.md)

**Objective.**
- A read-only MR job publishes JSON and Markdown as artifacts.
- A post-deploy checklist covers exactly the range that was deployed.
- Results are reproducible locally, and retry follows the exit codes.

**Dependencies.** S7.

**Owner.** CI engineer, with Eng A. **Estimate:** 4–6 days.

**MR job** (template `ci/gitlab/qa-impact.gitlab-ci.yml`, included by projects):
```yaml
qa-impact:mr:
  image: <registry>/qa-impact:0.1        # php:8.4-cli + git + pdo_sqlite + tool
  stage: test
  rules: [{ if: '$CI_PIPELINE_SOURCE == "merge_request_event"' }]
  variables: { GIT_DEPTH: "0", QA_IMPACT_CACHE_DIR: "$CI_PROJECT_DIR/.qa-impact-cache", SOURCE_DATE_EPOCH: "0" }
  cache: { key: "qa-impact-$CI_DEFAULT_BRANCH", paths: [.qa-impact-cache/], policy: pull }
  script:
    - qa-impact analyze --repo="$CI_PROJECT_DIR"
        --base="$CI_MERGE_REQUEST_DIFF_BASE_SHA" --head="$CI_COMMIT_SHA" --out=qa-impact-out
  artifacts: { when: always, expire_in: 30 days, expose_as: "QA Impact", paths: [qa-impact-out/] }
  allow_failure: { exit_codes: [3] }      # partial: visible, non-blocking
  retry: { max: 2, exit_codes: [5] }      # needs GitLab ≥ 16.10; else wrapper loop (D9)
```
- A default-branch job, `qa-impact:warm`, runs `index:build` with cache `pull-push`. This keeps MR runs warm and keeps them from racing each other's writes.
- For exit 4 the job does **not** retry blindly. The script runs `git fetch --unshallow || true` once and re-invokes the command.
- **Vendor:** if an earlier pipeline job already produces `vendor/` as an artifact, the job declares `needs:` on it. Otherwise vendor is not indexed, and the result is marked partial whenever the range touches `composer.lock` (D4).

**Reproducibility.**
- `input` in the JSON records the repo SHAs, mode, tool version, adapter versions, config hash and catalog hash.
- The job log prints the command line again, as in `qa-impact analyze --repo=. --base=<sha> --head=<sha> --out=out`.
- Running it locally against the same commits and tool version produces identical JSON, with `SOURCE_DATE_EPOCH=0`.

**Deployed revision**
- The existing Bash deploy script gets a non-blocking hook, `ci/deploy-hook.sh`, that runs after a successful deploy:
  - It reads `PREV_SHA` from a state file on the deploy host (`/var/lib/qa-impact/dev.last-deployed`, D6).
  - It writes `CURR_SHA`.
  - It triggers a GitLab pipeline through the trigger API with `QA_IMPACT_BASE=$PREV_SHA`, `QA_IMPACT_HEAD=$CURR_SHA`, `QA_IMPACT_ENV=dev`.
  - A trigger failure logs a warning and never fails the deploy.
- The job `qa-impact:deployed` runs `analyze --base=$QA_IMPACT_BASE --head=$QA_IMPACT_HEAD` (explicit pair: previous versus current deployed, which is the real change on dev).
- **Several MRs in one deploy:**
  - `MrAttribution` lists `git log --first-parent --merges PREV..CURR` and extracts `See merge request <group/project>!<iid>` from the merge messages.
  - Each changed file is mapped to the MR(s) whose merge introduced it.
  - The report gains a per-MR section and one combined checklist, with each scenario listing the MRs that triggered it.
  - Squash merges are handled by the commit message trailer.
  - Commits without an MR are attributed to `direct-push`.
- **Rollback** (CURR is an ancestor of PREV): mode `rollback`, clearly labelled. **Non-ancestor** (force push): explicit pair with a warning.
- **QA access:** the stable "latest" URL `/-/jobs/artifacts/<branch>/raw/qa-impact-out/qa-impact.md?job=qa-impact:deployed`, which can be bookmarked by QA, together with the pipeline link that the deploy log prints.

| ID | Task |
|---|---|
| 8.1 | Docker image `qa-impact:0.1` and the `.gitlab-ci.yml` template (MR, warm and deployed jobs) |
| 8.2 | Exit-code wiring audit, with each code covered by an integration test |
| 8.3 | `deploy-hook.sh` (POSIX bash, `set -euo pipefail`, non-blocking trigger) and its state file |
| 8.4 | `DeploymentRange` (ancestor, rollback and force-push detection) and `MrAttribution` |
| 8.5 | Reproduction doc, plus a test that runs the CI command locally and diffs the result against a committed CI artifact |
| 8.6 | Keep the CLI CI-agnostic. All inputs are flags; GitLab variables appear only in YAML. This is a prerequisite for GitHub later. |

**Representative result.**
- MR !42 pipeline shows the "QA Impact" artifact link, and the job is green (exit 0).
- The deploy pipeline after merging !41, !42 and !43 shows a report titled `dev deploy 9e1c2ab..77b0c1e — 3 MRs`, with per-MR sections.

**Negative tests**
- The MR job on a `GIT_DEPTH=1` clone without the unshallow fallback exits 4.
- Forcing a lock timeout exits 5 and is retried, then succeeds.
- A partial run exits 3, still uploads artifacts, and the pipeline shows the job as a warning.

**Definition of done.**
- On a staging GitLab project, the MR job, warm job and deployed job run end to end.
- A 3-MR deploy produces correct attribution, verified manually by the QA lead.
- The local reproduction of the MR artifact is byte-identical.
