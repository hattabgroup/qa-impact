# Laravel validation corpus

Four parts of stage L10 use this folder:
- **Route recall (L10.1):** each app's `php artisan route:list --json`, compared with what QA Impact reads. This is the rest of this page.
- **Labelled pull requests (L10.2):** [prs.yml](prs.yml) lists 16 merged pull requests of these apps, with the entry points a tester should check for each. They were labelled before QA Impact ran on them, following [LABELLING.md](LABELLING.md), which also explains how a second labeller can contribute. How to score them is near the end of this page.
- **Timing and determinism (L10.3):** [timing.php](timing.php) times cold and warm runs of the same pull requests and checks that both give the same report.
- **Negative check (L10.4):** [negative.php](negative.php) shows that the score fails when the tool loses the view edges. See the last two sections.

Five public MIT-licensed Laravel apps, pinned in `corpus.yml`, used to check the Laravel adapter's route extraction against `php artisan route:list --json`. Only manifests and route lists live here, never the apps' code. `baselines/<name>.routes.json` is the raw `route:list --json` output, pretty-printed (2 spaces) and sorted by `uri`, then `method`. Dev dependencies are installed and `APP_ENV=local`, so dev-only package routes (debugbar, ignition, boost, log-viewer) are included.

How they were captured (in Docker only, per app, `<php>` = the PHP image listed in the app's notes):

```sh
git clone --depth 1 -b <branch> <repository> app   # check HEAD == commit
docker run --rm -u $(id -u):$(id -g) -e HOME=/tmp -v $PWD/app:/app -w /app composer:2 \
  composer install --no-interaction --no-scripts --prefer-dist --ignore-platform-req=ext-* --ignore-platform-req=php
docker run --rm --network none -u $(id -u):$(id -g) -e HOME=/tmp -v $PWD/app:/app -w /app <php> sh -c '
  cp .env.example .env   # then set: DB_CONNECTION=sqlite, DB_DATABASE=/app/database/corpus.sqlite (empty file),
                         # CACHE_STORE/CACHE_DRIVER=array, SESSION_DRIVER=array, QUEUE_CONNECTION=sync,
                         # BROADCAST_*=log, MAIL_MAILER=log, APP_ENV=local,
                         # APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
  php artisan route:list --json' > raw.json
python3 -c 'import json,sys;r=json.load(open(sys.argv[1]));r.sort(key=lambda x:(x["uri"],x["method"],x["domain"] or "",x["name"] or "",x["action"]));print(json.dumps(r,indent=2,ensure_ascii=False))' raw.json > baselines/<name>.routes.json
```

The APP_KEY is a fixed, public all-zero dummy rather than `key:generate`, because Livewire 4 derives its route prefix (`livewire-<hash>`) from APP_KEY. A random key would make the baselines change on every capture. koel needs `ext-gd` at boot, so it runs on `php:8.4-cli` with `docker-php-ext-install gd exif` added.

To refresh: update `commit`, `commit_date` and `laravel` (from `composer.lock`) in `corpus.yml`, rerun the steps above, and review the diff of the baseline.

To check recall, clone an app at its pinned commit outside this repository, then compare. `laravel:routes --compare` reports recall, the routes missed (marked "outside the project" when a package registers them, or with the panel when a Filament panel serves the page), the extra routes, and middleware differences, followed by the route issues. Project recall, the measure the 0.2.0 gate uses, leaves out the packages' routes and counts Filament pages as found, since each is an entry point of its own:

```sh
git init app && git -C app fetch --depth 1 <repository> <commit> && git -C app checkout FETCH_HEAD
qa-impact laravel:routes --repo=app --compare=eval/laravel/baselines/<name>.routes.json
```

## Scoring the labelled pull requests

[score.php](score.php) runs `analyze --base --head` on each pull request in prs.yml and compares the entry points of each report with the labels. The apps' clones need their history back to each pull request's base. The pinned shallow clones above don't have it: fetch with `--shallow-since=2025-01-01`, or the full history for pingcrm. From the repository root, in Docker:

```sh
docker run --rm -u $(id -u):$(id -g) -e HOME=/tmp -v $PWD:/app -v <clones>:/eval -v <out>:/out -w /app qa-impact-dev:8.3 \
  sh -c "git config --global --add safe.directory '*' && php eval/laravel/score.php --apps=/eval --out=/out"
```

`<clones>` has one clone per app, named as in prs.yml (`koel`, `bookstack`, `laravelio`, `pingcrm`). `--out` gets each report (`<app>-<number>/qa-impact.json`), a cache per app and `score.json`. `--only=koel-3031,pingcrm-162` scores some of them, and `--no-run` scores the reports already in `--out`.

The output is a table per pull request and the recall, then each miss with its label. Each miss also says whether its id is an entry point QA Impact knows at the head (the trace missed it) or not (the extraction missed it, or the id is wrong). [misses.yml](misses.yml) classifies each miss: bug, unsupported construct or labelling error, and what in the report explains it. With it, the score also gives the recall without labelling errors and counts the **silent misses**: misses that are not labelling errors and that no partial reason, unresolved entry or possible caller in the report explains. A miss misses.yml does not list is counted as unclassified. After a change to the tool, rerun the score and classify any new miss.

The exit code is 1 when a gate fails: recall below 0.80, a silent miss, or an unclassified miss. An unclassified miss counts because it may be silent until someone classifies it.

## Timing and determinism

[timing.php](timing.php) runs each pull request in prs.yml twice and checks the 0.2.0 gates for run time and determinism:
- **Cold:** `analyze` with an empty index cache, so it indexes both revisions, including `vendor/` when the clone has one installed.
- **Warm:** `index:build --rev=<base>` into another empty cache (not timed), then `analyze`. This is the CI case: a job keeps the target branch's index built, and a pull request's run indexes only its head.
- **Determinism:** the two runs' `qa-impact.json` and `qa-impact.md` must be byte-identical. `SOURCE_DATE_EPOCH` fixes `run.generated_at`, the only field allowed to differ.

For timings that include vendor indexing, install each clone's dependencies first (`composer install --no-scripts`, in Docker, as for the baselines). The installed `vendor/` matches the pinned commit's lock file, so at a pull request's revisions it is indexed as `partial`. Then, from the repository root:

```sh
docker run --rm -u $(id -u):$(id -g) -e HOME=/tmp -v $PWD:/app -v <clones>:/eval -v <new out dir>:/out -w /app qa-impact-dev:8.3 \
  sh -c "git config --global --add safe.directory '*' && php eval/laravel/timing.php --apps=/eval --out=/out"
```

`--out` must be new or empty. It gets each run's reports (`<app>-<number>/cold` and `/warm`) and `timing.json`. The caches are deleted after each pull request, unless you pass `--keep-caches`. The output is a table of the times, the median and slowest cold and warm runs against the gates (10 and 2 minutes), the number of identical pairs and the peak memory of the largest run. The exit code is 1 if a gate fails.

## Negative check

[negative.php](negative.php) checks that the score catches a regression. It copies the tool into `<out>/broken-tool`, and in the copy the trace stops following the view edges (`view`, `view_layout`, `view_include`, `view_component`, `view_class`). It then scores the pull requests that change a Blade template with the normal tool and with the copy:

```sh
docker run --rm -u $(id -u):$(id -g) -e HOME=/tmp -v $PWD:/app -v <clones>:/eval -v <new out dir>:/out -w /app qa-impact-dev:8.3 \
  sh -c "git config --global --add safe.directory '*' && php eval/laravel/negative.php --apps=/eval --out=/out"
```

It prints both scores and, for each pull request, the entry points found by each build. It exits 0 when the check holds: the normal build's score passes, the broken build's fails, and every Blade pull request finds fewer entry points without the view edges. If the line in `ImpactGraph` that lists the edge kinds the trace skips changes, the script stops and says so.

