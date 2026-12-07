# Stage 8: GitLab CI and the deployed revision

**Status:** Done (see [Progress, 2026-12-07](#progress-2026-12-07))  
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

## Progress (2026-11-27)

### What the internal projects changed in the plan

The internal projects already deploy from GitLab CI: a push to the deployed branch runs a deploy job on a runner tagged with the dev server, which calls a deploy script on that server. So:

- **No deploy hook or trigger API (8.3).** The `qa-impact:deployed` job runs right after the deploy job (`needs:`) in the same pipeline.
- **The state file is handled by the CLI.** `analyze --deployed --state-file=<file>` reads the last deployed commit from the file and records the new one after the report is written. With no state file yet, `--base` is used; the template passes `CI_COMMIT_BEFORE_SHA`. A failed run leaves the file alone, so the next run covers the missed range too.
- **Where the state file lives.** On a shell runner it is in the runner's home directory (D6). On a Docker executor it is not kept between jobs, so every run falls back to the pushed range.
- **Ticket flow.** Tickets are merged into a long-lived `dev` branch, and dated release branches into `main`. The deployed report is split per merge request, and each delivery is named by its ticket branch.

### Done

| ID | What |
|---|---|
| 8.1 | `docker/Dockerfile` (PHP 8.3, Git, the tool; no entry point; `memory_limit=4G`), `make release-image`. `ci/gitlab/qa-impact.gitlab-ci.yml` with hidden jobs `.qa-impact-mr`, `.qa-impact-warm` and `.qa-impact-deployed`, which projects extend with their tags and `needs:`. The runner type was not known, so the jobs work on a Docker executor (in the image) and on a shell runner (`qa-impact` if installed, else `docker run` of the image with the job's paths mounted). `QA_IMPACT_MAGENTO_ROOT` borrows `vendor/` and `app/etc/config.php` from an installed Magento on the runner's machine (D13, D14). `SOURCE_DATE_EPOCH` is the analysed commit's date, not 0, so a report's date means something and a rerun is still identical. [docs/ci.md](../ci.md) documents the setup. |
| 8.2 | Exit codes through `analyze`: 0, 2 and 3 were covered; 4 (shallow clone) and 5 (index lock) are now too. In the template, 3 is `allow_failure`, 5 is `retry: exit_codes` (GitLab 16.10 or newer, confirmed, D9), and 4 makes the job fetch the full history once and run again. |
| 8.3 | Replaced by `--state-file` (above). |
| 8.4 | `ChangeDetector::deployment()` gives mode `deploy` (the deployed commit descends from the previous one) or `rollback` (it is an ancestor). Otherwise it is a deploy with a force-push warning. `MrAttribution` walks the first-parent commits of the range (for a rollback, the ones taken away) and groups them: `See merge request group/project!N` → that merge request (merged twice → one delivery; squash commits too), `Merge branch 'X'` without one → branch X, anything else → direct push. A merge's files are its changes against its first parent. Result schema 1.1 adds `deployment` (per delivery: commits, files, entry points, scenarios, uncovered entry points and untraced view files its own files lead to) and `input.warnings`, which earlier results never carried, so a force push or skipped rename detection was invisible. The Markdown report starts with a section per merge request. |
| 8.6 | Unchanged: every input is a flag, and GitLab variables appear only in the YAML template. |

**Fixed on the way:** the result schema's mode enum said `merge_request`, but the tool has always written `merge-request`, so every merge-request-mode result failed the schema. The tests only validated explicit-mode results; now one validates merge-request mode too.

**Tests:**
- `tests/Integration/Ci/DeployedRangeTest.php`: four deliveries (an MR merged twice, a local branch merge, a direct push, a squashed MR with only a style sheet), the state-file cycle, rollback, force push, and invalid input.
- `tests/Integration/Ci/GitLabTemplateTest.php` runs the template's own shell code with bash, as a shell runner does:
  - the deployed job twice (the second run reads the state file);
  - the MR job on a depth-1 clone, which exits 4, deepens and succeeds (mutation check: breaking the retry is caught);
  - a partial run that exits 3 and still writes the artifacts.
- `AnalyzeCommandTest`: exit 4, exit 5, and a schema check of a merge-request-mode result.

**Checked on the internal project:**
- Last three deliveries on `dev`: two merge requests (one changed only style sheets, listed under "check by hand"; one reached `default (every page)`) and one direct push of `composer.json`/`composer.lock`.
- A shell-runner simulation of the template on a fresh clone with the `docker run` fallback: the installed Magento's `vendor/` was linked and `config.php` copied. The deployed job exited 3, a rerun found nothing new (exit 0), and the MR job matched the local report (7 entry points, 4 scenarios).

## Progress (2026-12-07)

### What runs on the internal projects

The first real runs used a simpler setup than the template in `ci/gitlab/`. Each project already had a deploy job that calls one shared deploy script on the dev server, through a **shell runner** on that server. QA Impact follows the same pattern, so a new QA Impact version is one change on the server instead of one per project:

- **The deploy script** ends with one line that writes the site's folder to `deploy.env` in the job directory (`SITE_DIR=$PWD`). The deploy job keeps it as a `dotenv` report, so the next job gets `$SITE_DIR`.
- **A `qa-impact` job** in a `qa-impact` stage, with `needs: [deploy-dev]` and the same runner tag, runs one command: a QA Impact script on the server. It keeps `qa-impact-out/` as an artifact.
- **The QA Impact script** holds the image version (`ghcr.io/hattabgroup/qa-impact`). It analyses the deployed site in place, read only: `analyze --deployed --base=$CI_COMMIT_BEFORE_SHA` (or `HEAD~1` when that commit isn't in the site's history, as on a branch's first push) `--head=<the site's HEAD>`. The site's own `vendor/` and `app/etc/config.php` match the deployed commit, so `QA_IMPACT_MAGENTO_ROOT` isn't needed. The index cache is kept in the runner user's home directory.
- **Exit code 3 is handled in the script**, which exits 0 and prints a note. The shell runner reported the script's exit code 3 as 1, so `allow_failure: exit_codes: [3]` didn't match and partial results showed as failed jobs.

**What we learned on the way:**
- The runner type is a shell runner, running as its own user (not `gitlab-runner`). Manual checks on the server must run as that user.
- `cd ""` succeeds in bash, so an empty `SITE_DIR` failed later with a confusing `docker` error. The script now stops at once with a clear message (`${SITE_DIR:?…}`).
- The first run on a project takes about 7.5 minutes, because it builds the index for the whole site, `vendor/` included. That is inside the cold threshold in Stage 9 (15 minutes), and later runs use the cache.

**Not used, compared with the plan:**
- **No `--state-file`.** The base is the pushed range (`CI_COMMIT_BEFORE_SHA`). If a deploy pipeline fails, the next report doesn't cover the failed push's commits. Adding `--state-file` to the script fixes that.
- **No MR or warm jobs.** The template's jobs remain for projects that want them ([docs/ci.md](../ci.md)).
- **No GitLab registry.** The public image on ghcr.io is used.

### Rolled out and checked

- The job runs on several internal projects.
- The QA lead reviewed their deploy reports, including deploys with several merge requests, and confirmed the attribution and the checklists.
- 8.5: a real CI report was run again on the server with the same image and commits, and matched the artifact (leaving out `run`). The internal projects' reports can't be public fixtures, so the public fixture for "same input, same report" is the acme-shop example and its test ([examples/acme-shop](../../examples/acme-shop/README.md)).

### Later (optional)

- `--state-file` in the server script, so a failed deploy's commits appear in the next report (above).
- The server-script setup as a recipe in [docs/ci.md](../ci.md).
