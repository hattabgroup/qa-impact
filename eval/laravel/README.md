# Laravel validation corpus

Two parts of stage L10 use this folder:
- **Route recall (L10.1):** each app's `php artisan route:list --json`, compared with what QA Impact reads. This is the rest of this page.
- **Labelled pull requests (L10.2):** [prs.yml](prs.yml) lists 16 merged pull requests of these apps, with the entry points a tester should check for each. They were labelled before QA Impact ran on them, following [LABELLING.md](LABELLING.md), which also explains how a second labeller can contribute.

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
