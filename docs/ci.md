# QA Impact in GitLab CI

QA Impact runs in three GitLab jobs. Each job attaches the report (`qa-impact.md` and `qa-impact.json`) to its pipeline:

| Job | Runs on | Compares | What QA gets |
|---|---|---|---|
| `qa-impact:mr` | every merge request pipeline | the commit GitLab shows the diff from, against the MR's commit | a **QA Impact** link on the merge request |
| `qa-impact:deployed` | after each successful deploy | the previously deployed commit against the deployed one | one checklist for exactly what reached the environment, split by merge request |
| `qa-impact:warm` | pushes to the default branch | – | nothing; it keeps the index built so the other jobs start fast |

The template is [ci/gitlab/qa-impact.gitlab-ci.yml](../ci/gitlab/qa-impact.gitlab-ci.yml). It works on a Docker executor and on a shell runner.

## 1. The image

Every release is published as `ghcr.io/hattabgroup/qa-impact:<version>`, for example `ghcr.io/hattabgroup/qa-impact:0.1.0`. Use that if your runners can reach ghcr.io.

Otherwise, build the image yourself and push it to your registry:

```
docker build -f docker/Dockerfile -t registry.example.com/qa/qa-impact:0.1.0 .
docker push registry.example.com/qa/qa-impact:0.1.0
```

The image holds PHP 8.3, Git and the tool (`qa-impact` on the `PATH`). It has no entry point, so GitLab's Docker executor can run job scripts in it. `make release-image` builds it as `qa-impact:0.1`.

## 2. Include the template and define the jobs

In the project's `.gitlab-ci.yml`, include the template straight from GitHub. Always pin a release tag, never `main`:

```yaml
include:
  - remote: https://raw.githubusercontent.com/hattabgroup/qa-impact/v0.1.0/ci/gitlab/qa-impact.gitlab-ci.yml
  # Or, from a GitLab mirror of this repository:
  # - project: tools/qa-impact
  #   ref: v0.1.0
  #   file: ci/gitlab/qa-impact.gitlab-ci.yml

variables:
  QA_IMPACT_IMAGE: ghcr.io/hattabgroup/qa-impact:0.1.0
  QA_IMPACT_SCENARIOS_CATALOGS: qa/qa-scenarios.yml    # optional
  QA_IMPACT_MAGENTO_ROOT: /var/www/acme-shop           # optional, shell runners: see below

qa-impact:mr:
  extends: .qa-impact-mr
  tags: [acme-runner]

qa-impact:deployed:
  extends: .qa-impact-deployed
  tags: [acme-runner]
  needs: [deploy-dev]              # your deploy job
  rules:
    - if: '$CI_COMMIT_BRANCH == "dev"'

qa-impact:warm:
  extends: .qa-impact-warm
  tags: [acme-runner]
  variables:
    QA_IMPACT_WARM_BRANCH: dev     # the branch merge requests target
```

Notes:
- **Merge request pipelines.** The MR job only runs in merge request pipelines (`merge_request_event`). If the project's other jobs use `only:` branch rules, GitLab runs an extra, small pipeline for each merge request with just this job.
- **The deployed job.** It must run after the deploy job and only when it succeeds, which `needs:` does. Give it the same `rules` (or `only`) as the deploy job.

## Variables

| Variable | Default | Meaning |
|---|---|---|
| `QA_IMPACT_IMAGE` | `ghcr.io/hattabgroup/qa-impact:0.1` | The image. On a shell runner it is used only when `qa-impact` is not installed. |
| `QA_IMPACT_OUT` | `qa-impact-out` | Report directory in the project directory: the job artifact |
| `QA_IMPACT_CACHE_DIR` | `$HOME/.cache/qa-impact/<project>` | The index. On a shell runner, `$HOME` is kept between jobs, so the index stays warm. |
| `QA_IMPACT_SCENARIOS_CATALOGS` | none | Scenario catalogs, comma-separated, relative to the project directory ([docs/scenarios.md](scenarios.md)) |
| `QA_IMPACT_MAGENTO_ROOT` | none | An installed Magento on the runner's machine. Its `vendor/` is linked into the clone, and its `app/etc/config.php` is copied there (see below). |
| `QA_IMPACT_ENVIRONMENT` | `dev` | Deployed job: the environment name in the report |
| `QA_IMPACT_STATE_FILE` | `$HOME/.qa-impact/state/<project>/<branch>` | Deployed job: holds the last deployed commit |
| `QA_IMPACT_WARM_BRANCH` | the default branch | Warm job: the branch whose index is kept built |
| `QA_IMPACT_STORE` | none | A report store on the runner's machine. Every report is also kept there, filed under the project, for `qa-impact dashboard` ([docs/dashboard.md](dashboard.md)). |

Any [configuration key](../README.md) can also be set as `QA_IMPACT_<KEY>`, for example `QA_IMPACT_INDEX_VENDOR=xml-only`.

Your own modules ship as Composer packages? Set `QA_IMPACT_VENDOR_DIFF_PACKAGES`, for example to `acme/*`, so an upgrade of one is analysed file by file instead of giving a partial report ([docs/vendor-packages.md](vendor-packages.md)). Keep the cache directory between jobs: it holds the package archive.

## vendor/ and app/etc/config.php

A CI clone has neither:
- **`vendor/`.** Without it, calls into third-party code are not traced.
- **`app/etc/config.php`.** Without it, the tool cannot tell which modules are disabled, so every module counts as enabled.

On a **shell runner** on a machine that has the project installed, such as the dev server the project deploys to, set `QA_IMPACT_MAGENTO_ROOT` to that installation:
- The job replaces the clone's `vendor/` with a link to the installed one, if the clone has no Composer install of its own. A clone that tracks only `vendor/.htaccess` counts as having none.
- It copies `app/etc/config.php` into the clone if the clone has none.

The installation itself is only read. When its `composer.lock` differs from the analysed revision, only the packages at the same version are used, and the report says which ones were skipped.

On a **Docker executor**, the installation is not visible inside the job container. Either commit `app/etc/config.php` (Magento recommends it), or produce `vendor/` in an earlier job and pass it as an artifact.

## The deployed job

**The previous deployment.** The job reads it from `QA_IMPACT_STATE_FILE`, and records the deployed commit there once the report is written:
- **First run.** The file doesn't exist yet, so the job uses the commit before the push (`CI_COMMIT_BEFORE_SHA`).
- **Docker executor.** The job's home directory is not kept between jobs, so every run uses the commit before the push. That's correct as long as every push to the branch is deployed.
- **Failed runs.** The state file is not updated, so the next run covers the missed range too.

**Merge requests.** The report lists each merge request in the range, in the order they reached the branch, with the scenarios, entry points and untraced view files that its own files lead to. Then comes the combined checklist. Commits are grouped as follows:
- A merge commit with `See merge request group/project!42` is merge request !42. Merging it twice still counts as one.
- `Merge branch 'TICKET-1' into …` without a merge request is "Branch TICKET-1".
- Anything else is "Commits pushed without a merge request".

**Rollback.** If the deployed commit is older than the previous one, the report says **Rollback** and lists the merge requests that were taken away.

**Force push.** If the deployed commit does not descend from the previous one (force push or branch reset), the report shows a warning, compares the two trees, and lists only the new commits.

## Where QA finds the reports

- **Merge request.** The **QA Impact** link in the merge request widget, or the job's artifacts.
- **Latest deployment.** Stable links that always point at the last deployed report, worth bookmarking:
  - the file: `https://<gitlab>/<group>/<project>/-/jobs/artifacts/<branch>/raw/qa-impact-out/qa-impact.md?job=qa-impact:deployed`
  - the artifacts folder: `https://<gitlab>/<group>/<project>/-/jobs/artifacts/<branch>/browse?job=qa-impact:deployed`

- **Every report, searchable.** Set `QA_IMPACT_STORE` and run `qa-impact dashboard` on the runner's machine. It lists every report the jobs produced and finds one by commit hash, commit message or merge request: see [docs/dashboard.md](dashboard.md).

## Exit codes and job status

| Code | Job | Why |
|---|---|---|
| 0 | passed | |
| 3 | passed with a warning | Partial: the report is written and says what could not be followed (`allow_failure: exit_codes: [3]`) |
| 4 | the job fetches the full history once and runs again | Git history missing, such as a shallow clone |
| 5 | GitLab retries the job, up to 2 times | Another job was writing the index (`retry: exit_codes: [5]`, GitLab 16.10 or newer) |
| 2 | failed | Bad input, for example an invalid scenario catalog |
| 1 | failed | A bug in the tool: please report it |

## Reproducing a CI report locally

Every job prints its command as `Reproduce locally: qa-impact analyze …`. With the same commits, catalog and tool version, the JSON is identical, because the jobs set `SOURCE_DATE_EPOCH` to the analysed commit's date:

```
SOURCE_DATE_EPOCH=$(git log -1 --format=%ct <head>) qa-impact analyze --repo=. --base=<base> --head=<head> --out=out
```

The deployed job's command includes `--state-file`. Locally, replace it with `--base=<previous deployed commit>` so your run doesn't record a deployment.
