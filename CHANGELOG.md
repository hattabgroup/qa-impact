# Changelog

All notable changes to QA Impact are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). The JSON result has its own version (`schema_version`), which changes only when the result changes incompatibly.

## [Unreleased]

## [0.1.4] - 2026-12-11

Test cases from a report: on a report's page on the dashboard, **Generate test cases** asks an AI model to write happy-path, negative and edge test cases for each entry point, and saves them in the report, to read on the page or download as JSON, Markdown or CSV. It is off until you set a password, `QA_IMPACT_GENERATE_PASSWORD`, and an API key, so the dashboard stays read-only by default. The analysis and the JSON result (schema 1.1) don't change, and the index is not rebuilt. Use `ghcr.io/hattabgroup/qa-impact:0.1.4`, or `:0.1`, which now points at it.

### Added

- Test cases from a report: on a report's page, the dashboard's **Generate test cases** button sends the report's details (no source code) to an AI model, which writes happy-path, negative and edge test cases for each entry point. They are checked against a schema, saved in the report, shown on its page, and downloadable as JSON, Markdown or CSV. **Regenerate** replaces them after a confirmation. The button needs a password, `QA_IMPACT_GENERATE_PASSWORD`; without it, the dashboard is unchanged. Claude through Anthropic's PHP SDK is the default provider; any OpenAI-compatible API also works, including a local model. See [docs/test-cases.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.4/docs/test-cases.md).
- `qa-impact reports:test-cases` writes the test cases for a stored report from the command line.
- The report list has a **Test cases** column, and `qa-impact dashboard` says at startup whether test case generation is on.
- New dependencies: `anthropic-ai/sdk` and `guzzlehttp/guzzle`.

### Changed

- The dashboard sends `Referrer-Policy: same-origin` instead of `no-referrer`, so a browser sends the dashboard's origin with the test case form, which the dashboard checks.

## [0.1.3] - 2026-12-10

Package upgrades analysed file by file: when `composer.lock` installs, upgrades or removes a Composer package you name in `vendor.diff_packages`, the code that changed inside it is traced like your own code, instead of a partial report. The setting is empty by default, so reports stay the same until you set it. The JSON result stays at schema 1.1 and the index is not rebuilt. Use `ghcr.io/hattabgroup/qa-impact:0.1.3`, or `:0.1`, which now points at it.

### Added

- `vendor.diff_packages`: the code inside the Composer packages you name is compared when `composer.lock` installs, upgrades or removes them, and the files that differ are analysed like the project's own code. The other version comes from `vendor/`, from the package's Git clone, or from a package archive that each run keeps in the cache. The setting is empty by default, so nothing changes until you set it. See [docs/vendor-packages.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.3/docs/vendor-packages.md).
- The report's "What changed" lists the Composer packages whose files differ.
- In a deployment report, the files inside packages belong to the merge request that changed `composer.lock`.

## [0.1.2] - 2026-12-09

Fewer partial reports: a fix for `composer.lock` changes, and front-end files traced to the pages that load them. The JSON result stays at schema 1.1. The first run after the upgrade rebuilds the index once, because the index now also lists scripts, Knockout templates and styles. Use `ghcr.io/hattabgroup/qa-impact:0.1.2`, or `:0.1`, which now points at it.

### Added

- Front-end files are traced to pages (see the [support matrix](https://github.com/hattabgroup/qa-impact/blob/v0.1.2/docs/support-matrix.md)):
  - RequireJS configuration is read as data: `map` aliases, `paths`, mixins and `deps`. A changed theme mixin reaches the pages that load its target script.
  - Scripts that templates load (`x-magento-init`, `data-mage-init`, inline `require`), jsLayout components and Knockout templates in layout XML, `<head>` assets, and the dependencies of project scripts.
  - Theme styles and module `web/css/source` styles reach every page of the area, since they are compiled into the theme's `styles-m.css`/`styles-l.css`.
  - A changed `requirejs-config.js` reaches every page of its area.
  - Widget templates (`etc/widget.xml`): traced when layout XML places the widget, otherwise the partial reason names the widget, since editors place widgets in CMS content.
- New evidence hop kinds: `js_component`, `js_dependency`, `requirejs_mixin`, `requirejs_deps`, `requirejs_config`, `ko_template`, `page_asset`, `theme_style`, `widget_template`.

### Changed

- Clearer messages for a front-end file that still reaches no page: a script nothing loads, a Knockout template nothing uses, e-mail styles, and a widget's template or script.
- `index.vendor: xml-only` also keeps vendor `requirejs-config.js` files.
- Dependency updates: Symfony Console, Process and String 7.4 patch releases, and the Symfony polyfills 1.44.

### Fixed

- A `composer.lock` that changed only its `content-hash` (a `composer.json` edit), or only added packages, no longer makes the report partial with "0 package(s) differ": when every package of the revision is installed at its version, vendor code counts as indexed and configuration is compared with vendor.

## [0.1.1] - 2026-12-08

Keep every report and find it again: a report store, and a dashboard that searches it by commit hash, commit message or merge request. Everything is opt-in; the reports themselves and every existing option are unchanged. Use `ghcr.io/hattabgroup/qa-impact:0.1.1`, or `:0.1`, which now points at it.

### Added

- A report store and a dashboard, to keep every report and find it again by commit hash, commit message or merge request (see [docs/dashboard.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.1/docs/dashboard.md)):
  - `analyze --store=<dir> [--project=<name>]` also keeps the report, with the commit messages of its range. A store that can't be written only gives a warning.
  - `reports:add` back-fills a store with saved `qa-impact.json` files. `reports:list` searches it.
  - `qa-impact dashboard --store=<dir> [--listen=127.0.0.1:5555]` serves the store as a website. It only reads, has no login, and runs no script in the browser.
  - The GitLab CI template's `QA_IMPACT_STORE` variable keeps every job's report in a store on the runner's machine.
- `report:render --format=html`: the report as one HTML page that opens offline.
- The Docker image exposes port 5555 for the dashboard.

### Changed

- New dependency: league/commonmark, to show the Markdown report as HTML.

## [0.1.0] - 2026-12-07

The first stable release. QA Impact turns a Git change in a Magento 2 project into a regression checklist for QA, with evidence for every finding. It includes everything in [0.1.0-beta.1](https://github.com/hattabgroup/qa-impact/releases/tag/v0.1.0-beta.1), and has run in production GitLab CI since then.

From this release on, the command-line options, the exit codes, the JSON result (schema v1) and the GitLab CI template change only in a new minor version (0.2.0), and such changes are listed here. Install it with `composer create-project hattabgroup/qa-impact`, or use `ghcr.io/hattabgroup/qa-impact:0.1.0`: see [docs/install.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.0/docs/install.md).

### Added

- `analyze --debug-bundle[=<file.zip>]`: a zip to attach to a report of an inaccurate finding, with the result, the report, the resolved configuration, and the versions of QA Impact, PHP, SQLite and Git. The repository path and the home folder are written as `<repo>` and `~`. `--include-sources` adds the files the change touched and the files the evidence cites.
- `repro:init <dir>`: a small Magento-shaped repository with two commits, `base` and `head`, to reshape into a reproducer of an inaccurate finding.
- `examples/acme-shop`: a synthetic project to try QA Impact on, with the expected report.
- [docs/install.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.0/docs/install.md) and [docs/reporting-inaccurate-findings.md](https://github.com/hattabgroup/qa-impact/blob/v0.1.0/docs/reporting-inaccurate-findings.md).

### Changed

- PHP 8.6 is supported and tested, and its syntax is understood: partial function application, `f(?, 1)`, counts as a call to `f`. This needs nikic/php-parser 5.10, now the minimum.
- The [support matrix](https://github.com/hattabgroup/qa-impact/blob/v0.1.0/docs/support-matrix.md#target-magento-versions) lists the PHP versions Adobe supports for each Magento version, and which ones QA Impact has been validated on.
- The GitLab CI template's default image is the published `ghcr.io/hattabgroup/qa-impact:0.1` instead of a local `qa-impact:0.1`.

## [0.1.0-beta.1] - 2026-12-02

First public pre-release, for trying the tool and its GitLab CI template on real projects before 0.1.0. The command-line options and the CI template may still change before 0.1.0. The JSON result (schema v1) is stable.

### Added

- `qa-impact` CLI for PHP 8.3, 8.4 and 8.5, with configuration from `qa-impact.yml` and `QA_IMPACT_*` environment variables.
- Git change detection between two revisions or for a merge request (`changes`), reading Git objects only. Nothing is checked out or written to the analysed repository.
- PHP symbol analysis with nikic/php-parser (`symbols:changed`, `symbols:file`). It separates formatting-only changes from body and signature changes. A symbol that only moved within its file is not reported, and changes inside a renamed file are still found.
- A SQLite dependency index per revision (`index:build`, `index:callers`, `index:issues`, `index:gc`).
- A Magento 2 adapter (`magento:modules`, `magento:bindings`, `magento:entry-points`): modules and their status, DI preferences and plugins per area, and entry points. Entry points include REST and SOAP services, controllers, cron jobs, queue consumers, GraphQL fields, and pages by layout handle.
- Change impact analysis (`analyze`): the entry points a change reaches, with evidence for every hop and its strength (`proven`, `inferred`, `module`).
- QA checklists in Markdown and JSON (schema v1). A report has scenarios from an optional scenario catalog (`scenarios:validate`), questions for entry points no scenario covers, linked tests, and caveats.
- Deployment reports (`analyze --deployed`): the changes since the last deployed commit, split by merge request, with rollback and force-push detection.
- A GitLab CI template with merge request, deployment and index-warming jobs, for shell runners and Docker executors.
- A Docker image with the tool (`ghcr.io/hattabgroup/qa-impact`).

[Unreleased]: https://github.com/hattabgroup/qa-impact/compare/v0.1.4...HEAD
[0.1.4]: https://github.com/hattabgroup/qa-impact/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/hattabgroup/qa-impact/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/hattabgroup/qa-impact/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/hattabgroup/qa-impact/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/hattabgroup/qa-impact/compare/v0.1.0-beta.1...v0.1.0
[0.1.0-beta.1]: https://github.com/hattabgroup/qa-impact/releases/tag/v0.1.0-beta.1
