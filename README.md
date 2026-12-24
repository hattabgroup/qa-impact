# QA Impact

QA Impact is an open-source PHP CLI that turns changes in a Git repository into evidence-backed regression checklists. It understands Magento 2 and Laravel projects. The core works offline, with no AI. Optionally, the dashboard asks an AI model to write test cases from a report.

> **Status:** 0.2 is the stable release, for Magento 2 and Laravel ([docs/laravel.md](docs/laravel.md)), with a GitLab CI template and a GitHub Action. The Magento support runs in production GitLab CI. See [docs/support-matrix.md](docs/support-matrix.md) for what is supported, [docs/install.md](docs/install.md) to install it, [docs/scenarios.md](docs/scenarios.md) for writing a scenario catalog, [docs/ci.md](docs/ci.md) for running it in GitLab CI, [docs/ci-github.md](docs/ci-github.md) for GitHub Actions, [docs/dashboard.md](docs/dashboard.md) for keeping and searching every report, and [docs/stages/](docs/stages/README.md) for how it was built.

## Requirements

- PHP 8.3 or newer (8.3, 8.4, 8.5 and 8.6 are tested), with `dom`, `libxml` and `pdo_sqlite` (the index needs SQLite)
- Git 2.30 or newer
- Composer 2

## Install

**Docker.** This needs no PHP on the machine. Images are published for every release at [ghcr.io/hattabgroup/qa-impact](https://github.com/hattabgroup/qa-impact/pkgs/container/qa-impact):

```
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD" ghcr.io/hattabgroup/qa-impact:<version> qa-impact --version
```

**Composer:**

```
composer create-project --no-dev hattabgroup/qa-impact /opt/qa-impact
/opt/qa-impact/bin/qa-impact --version
```

**From source:**

```
git clone https://github.com/hattabgroup/qa-impact.git
cd qa-impact
composer install
bin/qa-impact --version      # QA Impact and its version
```

[docs/install.md](docs/install.md) has the details: the index cache, upgrading and troubleshooting. To run it in GitLab CI, see [docs/ci.md](docs/ci.md); in GitHub Actions, [docs/ci-github.md](docs/ci-github.md).

Install QA Impact **standalone**, not as a `require-dev` dependency of the project you analyse. The tool reads the target repository from `--repo`:

```
bin/qa-impact config:dump --repo=/path/to/your/project
bin/qa-impact changes --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0
bin/qa-impact changes --repo=/path/to/your/project --mr --target=origin/main --format=json
bin/qa-impact symbols:changed --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0
bin/qa-impact symbols:file app/code/Acme/Shop/Model/Cart.php --repo=/path/to/your/project --rev=HEAD
bin/qa-impact index:build --repo=/path/to/your/project --rev=HEAD
bin/qa-impact index:callers 'Acme\Shop\Model\Cart::save()' --repo=/path/to/your/project
bin/qa-impact magento:modules --repo=/path/to/your/project
bin/qa-impact magento:bindings 'Magento\Catalog\Api\ProductRepositoryInterface' --repo=/path/to/your/project
bin/qa-impact laravel:routes --repo=/path/to/your/laravel-app                                # the routes it reads; --compare=<route:list --json>
bin/qa-impact laravel:bindings 'App\Contracts\PaymentGateway' --repo=/path/to/your/laravel-app
bin/qa-impact entry-points --kind=rest --repo=/path/to/your/project
bin/qa-impact index:issues --repo=/path/to/your/project
bin/qa-impact analyze --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0 --out=qa-impact-out
bin/qa-impact analyze --repo=/path/to/your/project --deployed --environment=dev --state-file=/var/lib/qa-impact/dev --head=<deployed commit> --out=qa-impact-out
bin/qa-impact scenarios:validate --repo=/path/to/your/project qa/checkout.yml
bin/qa-impact report:render qa-impact-out/qa-impact.json
bin/qa-impact report:render qa-impact-out/qa-impact.json --format=html --out=qa-impact.html   # one page that opens offline
bin/qa-impact analyze --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0 --store=/srv/qa-impact   # also keep it for the dashboard
bin/qa-impact reports:list --store=/srv/qa-impact --search="cart totals"
bin/qa-impact dashboard --store=/srv/qa-impact                                               # browse and search the kept reports
bin/qa-impact analyze --repo=/path/to/your/project --base=v1.2.0 --head=v1.3.0 --debug-bundle   # a zip to attach to an issue
bin/qa-impact repro:init /tmp/repro                                                          # a small repository to reproduce a wrong result
```

`analyze` writes `qa-impact-out/qa-impact.json` (schema [v1](resources/schema/qa-impact-result.v1.json)) and `qa-impact-out/qa-impact.md`, a checklist for QA:
- **Scenarios to run.** Scenarios from your team's catalog (`scenarios.catalogs`, see [docs/scenarios.md](docs/scenarios.md)) that the change reaches, by business priority. Each has steps, expected outcomes and a "why" line with the evidence.
- **Entry points without a scenario.** The entry points the change reaches that no scenario names. For Magento these are REST and SOAP services, controllers, pages, cron jobs, queue consumers, GraphQL fields and `bin/magento` commands. For Laravel they are routes, Livewire components, Filament pages, Artisan commands, queued jobs and scheduled tasks. Each has a question for QA. Without a catalog, every reached entry point is listed here.
- **What changed and linked tests.** The changed symbols and configuration, and the tests that reference the changed code. With a PHPUnit XML coverage report of the head commit (`tests.coverage_xml`), also the tests that executed it ([docs/test-coverage.md](docs/test-coverage.md)).
- **Evidence.** The shortest path to each entry point, with revision, file and line for every hop.
- **Caveats.** The places the trace could not follow, possible callers it could not prove, where traces stopped, and the affected modules.

With `--deployed`, the base is the last deployed commit, read from `--state-file` (or `--base` on the first run). The report is split by merge request, and a rollback or force push is labelled. Once the report is written, the deployed commit is recorded in the state file. See [docs/ci.md](docs/ci.md).

With `--store`, every report is also kept in a report store, and `qa-impact dashboard` serves them as a website. QA finds a report by commit hash, commit message or merge request, long after the CI artifact has expired. See [docs/dashboard.md](docs/dashboard.md). With a password and an AI provider set, the dashboard also turns a report into test cases, saved in the report. See [docs/test-cases.md](docs/test-cases.md).

Without `--out`, the Markdown report is printed (`--format=json` prints the JSON). The index is built for both revisions as needed. Exit code 3 means the result is partial, and the report says why.

The target repository is only read. Nothing is checked out, fetched or written. The working tree is read only for an installed `vendor/` (all of it when its `composer.lock` matches the revision, otherwise only the packages locked at the same version), and for a git-ignored `app/etc/config.php`.

## Development

The tool's own checks run in Docker, so the host PHP version does not matter:

```
make install
make check            # php-cs-fixer, phpstan (level 8), phpunit on PHP 8.3
make check PHP=8.5
make check-all        # 8.3, 8.4, 8.5 and 8.6
```

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Completed |
| 1 | Internal error |
| 2 | Usage, input or configuration error |
| 3 | Completed with partial results |
| 4 | Git history unavailable (deepen the fetch and retry) |
| 5 | Transient resource error (retry) |

## Contributing

Contributions are welcome: bug reports, reports of wrong results, fixes, and support for more Magento and Laravel features. A new framework is an adapter ([docs/adapter-api.md](docs/adapter-api.md)). Read [CONTRIBUTING.md](CONTRIBUTING.md) to get started. Report a wrong result with the [inaccurate finding](https://github.com/hattabgroup/qa-impact/issues/new?template=inaccurate-finding.yml) form ([how](docs/reporting-inaccurate-findings.md)), and security problems as described in [SECURITY.md](SECURITY.md). Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## License

QA Impact is released under the [MIT License](LICENSE).
