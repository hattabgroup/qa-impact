# QA Impact in GitHub Actions

QA Impact runs as a GitHub Action, `hattabgroup/qa-impact@v0.2`. Each run writes the report in three places:

- **The job summary.** The short report: the scenarios to run and the entry points without a scenario.
- **The artifact `qa-impact`.** The full report: `qa-impact.md` and `qa-impact.json`.
- **One pull request comment** (optional, `comment: true`). The short report, updated in place when a later push changes the result.

It has three modes:

| Mode | Runs on | Compares | What QA gets |
|---|---|---|---|
| `pr` | `pull_request` events (the default there) | the pull request's base branch against its head commit | the checklist for the pull request |
| `push` | other events (the default there) | the commit before the push against the pushed commit | the checklist for the push; on the default branch, the index saved for pull requests |
| `deployed` | after a deployment | the last deployed commit against the deployed one | one checklist for exactly what reached the environment, split by pull request |

The action runs the image `ghcr.io/hattabgroup/qa-impact:0.2` with Docker, so the job needs a Linux runner with Docker, such as `ubuntu-latest`. If `qa-impact` is already on the runner's `PATH`, the action runs that instead.

## Pull requests

Copy [ci/github/examples/qa-impact-pull-request.yml](../ci/github/examples/qa-impact-pull-request.yml) to `.github/workflows/` in your repository:

```yaml
name: QA Impact
on:
  pull_request:
permissions:
  contents: read
  pull-requests: write    # the comment
jobs:
  qa-impact:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          fetch-depth: 0    # optional
      - uses: hattabgroup/qa-impact@v0.2
        with:
          comment: true
```

The pull request is compared with its base branch the way GitHub shows its diff: from the commit where the branch left the base branch. `fetch-depth: 0` is optional. Without it, the action fetches the base branch and the history it needs, which takes a little longer.

The scenario catalog comes from `scenarios.catalogs` in the repository's `qa-impact.yml`, or from the `catalogs` input. See [docs/scenarios.md](scenarios.md).

## The default branch

Copy [ci/github/examples/qa-impact-default-branch.yml](../ci/github/examples/qa-impact-default-branch.yml). It reports what each push to the default branch changed. More importantly, it saves the index in the Actions cache. Pull request runs can read the default branch's caches, so they start from it instead of building the index from scratch.

## Deployments

Copy [ci/github/examples/qa-impact-deployed.yml](../ci/github/examples/qa-impact-deployed.yml) and set the name of your deployment workflow in it. It runs after each successful deployment:

```yaml
on:
  workflow_run:
    workflows: [Deploy]
    types: [completed]
concurrency:
  group: qa-impact-deployed-staging
  cancel-in-progress: false
jobs:
  qa-impact:
    if: github.event.workflow_run.conclusion == 'success'
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
        with:
          ref: ${{ github.event.workflow_run.head_sha }}
          fetch-depth: 0
      - uses: hattabgroup/qa-impact@v0.2
        with:
          mode: deployed
          environment: staging
          head: ${{ github.event.workflow_run.head_sha }}
          artifact-name: qa-impact-staging
```

You can also add the same step as a job in your deployment workflow, with `needs:` on the deploy job.

- **The last deployed commit** is kept in the Actions cache, one entry per environment. The next run starts from it. The `concurrency` group keeps runs in order, so each one starts where the previous one ended.
- **The first run** has no recorded commit, so it compares with the commit before the push, or the deployed commit's parent. Set `base` to start from a known commit.
- **Failed runs** record nothing, so the next run covers the missed range too.
- **Each environment** needs its own `environment` and `artifact-name`, and its own `concurrency` group.

**Pull requests in the report.** The report lists each pull request in the range in the order it reached the branch. For each one it shows the scenarios, entry points and untraced view files that its own files lead to. Then comes the combined checklist. Commits are grouped by their messages:

- A merge commit `Merge pull request #21 from owner/branch` is pull request #21, titled by its description line.
- A commit whose subject ends with `(#22)`, which is how GitHub writes a squash merge, is pull request #22.
- `Merge branch 'TICKET-1' into …` is "Branch TICKET-1".
- Anything else is "Commits pushed without a merge request". This includes rebase merges, which leave no trace of the pull request.

A commit pushed straight to the branch whose subject ends with `(#N)`, such as a reference to an issue, counts as pull request #N. A rollback or a force push is labelled, as in [GitLab CI](ci.md#the-deployed-job).

## Inputs

| Input | Default | |
|---|---|---|
| `mode` | `pr` on `pull_request` events, `push` otherwise | `pr`, `push` or `deployed` |
| `base` | see the modes above | `pr`: the branch or commit to compare with. `push`: the commit. `deployed`: the commit for the first run. |
| `head` | the pull request's head commit, or the event's commit | the commit to analyse |
| `catalogs` | `scenarios.catalogs` in `qa-impact.yml` | scenario catalogs, comma-separated, relative to `working-directory` |
| `environment` | `dev` | `deployed`: the environment's name in the report and in its cache entry |
| `working-directory` | `.` | the checked-out repository |
| `out` | `qa-impact-out` | the report directory, relative to `working-directory` |
| `artifact-name` | `qa-impact` | the artifact with the report directory; empty: no artifact. Each use of the action in one workflow run needs its own name. |
| `comment` | `false` | `true`: one pull request comment (needs `pull-requests: write`) |
| `github-token` | `github.token` | the token that writes the comment |
| `image` | `ghcr.io/hattabgroup/qa-impact:0.2` | the image, for a registry of your own |

**Settings.** Any [configuration key](../README.md) can also be set as `QA_IMPACT_<KEY>` in the step's `env`, for example `QA_IMPACT_ANALYSIS_MAX_DEPTH: 10`. The action passes every `QA_IMPACT_*` variable to the tool.

## Outputs

| Output | |
|---|---|
| `exit-code` | the tool's exit code (see below) |
| `status` | `complete`, `partial` or `failed` |
| `report-dir` | the directory with `qa-impact.md` and `qa-impact.json` |

For example, to fail a later step on a partial result: `if: steps.qa.outputs.status == 'partial'`.

## The pull request comment

With `comment: true`, the action comments on the pull request once. Each later run edits the same comment, and leaves it alone if the result hasn't changed, so the pull request's notifications only show real changes. The comment's hidden first line is what the action finds it by: `<!-- qa-impact:<working-directory> result:<hash> -->`. The hash is computed from the result without the time it ran. Two uses of the action with different `working-directory` values get one comment each.

- **Forks.** Pull requests from forks get no comment, because their token can't write to your repository. The job summary and the artifact are still there.
- **Permissions.** The job needs `pull-requests: write`. Without it, the comment step shows a warning, and the job passes.
- **Size.** The comment and the summary list at most 50 scenarios and 50 entry points. The full report is in the artifact, which the comment links to.

To render the same text yourself: `qa-impact report:render qa-impact.json --format=summary`, or `--format=comment --marker=<key>`.

## The index cache

The index lives in `$RUNNER_TEMP/qa-impact-cache`, saved in the Actions cache under a key built from `composer.lock` and the commit. Every run restores the newest index for the same `composer.lock`, else the newest one. Only runs on the default branch save it, because every branch and pull request can read the default branch's caches, but not each other's. Before saving, the action deletes all but the 10 newest snapshots (`index:gc --keep=10`).

## Exit codes and job status

| Code | Step | Why |
|---|---|---|
| 0 | passes | |
| 3 | passes with a warning | Partial: the report is written and says what could not be followed. The report is still uploaded, commented and, for `deployed`, recorded. |
| 4 | fetches the full history once and runs again | Git history missing, such as a shallow checkout |
| 5 | runs again after 10 seconds, up to 2 times | Another process was writing the index |
| 2 | fails | Bad input, for example an invalid scenario catalog |
| 1 | fails | A bug in the tool: please report it |

A failed run writes the reason to the job summary.

## Versions

Until 0.2.0 is released, `@v0.2` and the `:0.2` image don't exist yet: use the pre-release, `@v0.2.0-beta.1` with `image: ghcr.io/hattabgroup/qa-impact:0.2.0-beta.1`.

`@v0.2` follows the latest 0.2.x release: each release moves the tag. Its default image, `:0.2`, moves with it. To pin one release, use `@v0.2.0` together with `image: ghcr.io/hattabgroup/qa-impact:0.2.0`.

## Reproducing a report locally

The step prints its command as `Reproduce locally: qa-impact analyze …`. The action sets `SOURCE_DATE_EPOCH` to the analysed commit's date, so with the same commits, catalog and tool version, the JSON is identical:

```
SOURCE_DATE_EPOCH=$(git log -1 --format=%ct <head>) qa-impact analyze --repo=. --mr --target=origin/main --head=<head> --out=out
```

## How the action is tested

[action-selftest.yml](../.github/workflows/action-selftest.yml) runs the action from the current commit, with an image built from that commit, on the [laravel-shop example](../examples/laravel-shop/README.md). It checks the exit code, the status and the report against the example's expected JSON. On a pull request it then runs the action a second time and checks that the pull request still has exactly one QA Impact comment. On a push to `main` it runs in mode `push`. The job summary and the comment's text are checked by `GitHubActionTest`, which runs the scripts with a stand-in `gh` and `docker`.
