# Changelog

All notable changes to QA Impact are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). The JSON result has its own version (`schema_version`), which changes only when the result changes incompatibly.

## [Unreleased]

## [0.2.7] - 2026-12-30

The dashboard's **Run a report** page warns when a range would cover far more commits than you expect. The settings, the JSON result and the index don't change, so upgrading only takes the new image. Use `ghcr.io/hattabgroup/qa-impact:0.2.7`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Added

- **Run a report asks when a range starts on a merged branch.** A commit made on a feature branch lacks what was already on `dev` when the branch was merged. A range from that commit to `dev` therefore had all of it too: 672 commits instead of 6 in a real case. The page now says so before it runs, and offers to start just before the merge. See [docs/dashboard.md](docs/dashboard.md#3-run-a-report).

## [0.2.6] - 2026-12-30

The dashboard's **Run a report** page compares more than branches: one commit, or any commit, branch or tag with another. The environment variables, the JSON result and the index don't change, so upgrading only takes the new image. Use `ghcr.io/hattabgroup/qa-impact:0.2.6`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Added

- **Run a report for one commit or a range from the dashboard.** **Run a report** now asks what to compare: a branch with its target branch, as before, one commit, or from one point to another. Each point of a range is a commit hash, a branch or a tag, so `v1.2.0` to `v1.3.0` and `v1.3.0` to `main` work. One commit is compared with its first parent, so a merge commit shows everything it brought in. The list and the report's page show what was compared. See [docs/dashboard.md](docs/dashboard.md#3-run-a-report).

## [0.2.5] - 2026-12-22

Magento reports read your own Composer packages on a development server: a module moved from `app/code` into a package is analysed as before, its scripts included. Set `QA_IMPACT_VENDOR_USE_INSTALLED` (for example to `revton/*`) on a server whose `vendor/` installs your packages from develop branches. Use `ghcr.io/hattabgroup/qa-impact:0.2.5`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Added

- **`vendor.use_installed`: index your own packages at the version installed on a development server.** A development server often installs your packages from their develop branch (`dev-2.4-develop`), while the branch being analysed locks a tag (`2.4.0`). Before, QA Impact left such a package out, and the report was partial. A package moved from `app/code` into a Composer package then lost all its code. For the packages the setting names (for example `QA_IMPACT_VENDOR_USE_INSTALLED='revton/*'`), the installed copy is indexed when the locked version is neither in `vendor/`, the package archive nor the package's Git clone. A package the branch installs is listed as added from it. An upgrade is still compared with the old version only, and stays partial when that version is not on the machine. `coverage.vendor_substituted` and the Coverage section list each package indexed this way. See [docs/vendor-packages.md](docs/vendor-packages.md#use-the-installed-develop-branch-vendoruse_installed).

- **Your own packages' scripts reach their pages.** Scripts and the PHP classes that name scripts were read only outside `vendor/`. A module moved into a Composer package then lost the pages of its scripts, its Knockout templates and the theme overrides of them, and each one became an `untraced_view_file`. The packages that `vendor.diff_packages` or `vendor.use_installed` names are now read like project code. Other vendor scripts are still only listed. Setting either option rebuilds the index cache once.

### Fixed

- **Configuration in packages is compared when `vendor/` misses the same packages on both sides.** When `composer.lock` changed and `vendor/` was installed from a third lock, configuration was compared without vendor code. A module moved into a Composer package then lost its plugins, preferences and observers from the report. When both revisions leave out the same packages, the configuration is now compared with the rest of the vendor code, as when nothing is left out.

## [0.2.4] - 2026-12-22

Fewer Magento reports are partial, and a partial report says what it may be missing. The causes came from four partial reports of real merge requests. Use `ghcr.io/hattabgroup/qa-impact:0.2.4`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Added

- **`bin/magento` commands are entry points** (kind `cli`, label "bin/magento command", id `ep:cli:<name>`). Each item of the `commands` argument of `Magento\Framework\Console\CommandListInterface` in a global `di.xml` runs its class's `execute()`. The name comes from the class: `setName()` in `configure()` (a string or a constant of the class), `protected static $defaultName`, or `#[AsCommand]`. When the class doesn't name itself, the item name is used. Scenarios select them with `cli: indexer:reindex`. A result that reaches one is written as schema `1.2` ([ADR 0005](docs/adr/0005-result-schema-1-2.md)). Before, a change that only a command runs had no entry point, and its trace climbed into Symfony Console and every tool built on it (Composer, PsySH, php-cs-fixer, Codeception).
- **UI component files reach their pages.** `<uiComponent name="x"/>` in a layout file links it to every `ui_component/x.xml` of the area: the module's `base` and area files (proven), and themes of the area (inferred). Before, every changed form or listing was an `untraced_view_file`. A UI component that no layout file loads is still one, and its message names the `<uiComponent>` it needs.
- **A UI component's data provider reaches the component's pages.** `<dataProvider class="X">` in `ui_component/*.xml`, or the older `configurableObject` argument `dataProvider` with a `class`, links the file to class X (`ui_data_provider`, after a di.xml preference or virtual type of the area). Any member of exactly X then reaches the pages whose layout loads the component, as for a block a template creates. Before, a changed data provider reached its admin form and listing pages only by chance.
- **Scripts a block names in PHP reach their pages.** A project class whose PHP names `'component' => 'Vendor_Module/js/…'` or `'template' => 'Vendor_Module/…'` (typically the jsLayout a block builds) is linked to those scripts and Knockout templates (inferred). The pages that create the block reach them.

### Fixed

- **A trace stopped at `analysis.max_depth` makes the report partial only when it hides an entry point.** The tracer follows the callers beyond the cut, up to twice `analysis.max_depth` and within a state budget, and drops the cut when they reach no entry point the report lacks. Most cuts were above a controller already reached (front controller, application bootstrap). It does not follow callers in development code: packages that composer.lock installs only for development (PHPUnit, PsySH, PHP CS Fixer) and `Test/`, `Tests/` or `tests/` directories. When the cut does hide entry points, the `truncated` message names up to ten of them and says to raise `analysis.max_depth`.
- **A trace through a generic base class stays in the changed class's module** after it climbs into the base class's code ([ADR 0006](docs/adr/0006-generic-supertype-scope.md)). When that code called a method on `$this`, and the method resolved on a subclass other than the changed class (`Field::prepare()` calling `$this->prepareChildComponent()` in Magento's UI components), the scope ended. The trace then followed every caller in every module. A change to one data provider reached every admin mass action, and the `truncated` message listed dozens of them.
- **`data-mage-init` with PHP in it is read.** An attribute such as `data-mage-init='{"Vendor_Module/js/x": {"size": <?= (int) $size ?>}}'` names its component, with the PHP read as a neutral value. The `Vendor_Module/js/…` keys of an array that PHP encodes into the attribute (`$block->encodeJson([…])`) count too. Before, such an attribute was skipped, and the script and the scripts it requires were `untraced_view_file`s.
- **Library packages at another version no longer make a report partial.** `vendor_packages_skipped` now names only the packages that can add modules, themes or providers. Libraries, Composer plugins, coding standards and Magento language packs that register no component are counted in the message. When they are the only packages that differ, the report is complete, and its coverage still says `vendor: partial`.
- **A new class no longer seeds the plugins it inherits.** Magento's plugins on `ActionInterface` and similar types apply to every new controller. Each one was listed as an added plugin, declared in `vendor/magento/…/di.xml`, and traced. A plugin of a class added or removed in the range is a configuration change only when the range changes the file that declares it. The class's own code is traced as before.

### Changed

- Index caches are rebuilt on first use: the Magento adapter has new extractors, and the vendor package comparison records each package's kind.

## [0.2.3] - 2026-12-16

QA can run a report for a branch from the dashboard, before it is merged. Reports don't change. Use `ghcr.io/hattabgroup/qa-impact:0.2.3`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Added

- **Run a report for a branch from the dashboard.** The home page's **Run a report** button opens a form: a project, a branch (such as `ZNB-551`) and the branch it is compared with (`main` by default). The dashboard fetches both from origin and compares them as a merge request would. When a report of the same commits exists, it links it and asks whether to re-generate it. Otherwise the report runs in the background, and its page opens the report when it is ready. It needs the **Generate test cases** password (`QA_IMPACT_GENERATE_PASSWORD`) and the projects' folders (`QA_IMPACT_DASHBOARD_REPOS`). The Docker image now includes `openssh-client`, for the fetch. See [docs/dashboard.md](docs/dashboard.md#3-run-a-report-for-a-branch).

### Changed

- The GitHub Action uses `actions/cache` v6 and `actions/upload-artifact` v7, which run on Node 24: self-hosted runners need Actions Runner 2.327.1 or later.

## [0.2.2] - 2026-12-15

A deployment that moves a whole Magento module into a Composer package no longer ends in an out-of-memory error, and its report lists what the move can break, not every page of the store. Magento reports of other changes that add or change a model, block or collection list fewer entry points: the ones that were reached only through framework base classes such as `AbstractModel`. Laravel reports don't change. Use `ghcr.io/hattabgroup/qa-impact:0.2.2`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Fixed

- **A module moved to another namespace is compared across the move.** When classes removed at base come back at head under another namespace prefix (for example `app/code/Acme/Looks` becoming the package `vendor/vendorco/looks` with namespace `Vendorco\Looks`), each moved file is translated into the new namespace and compared with its counterpart. Unchanged code is listed as `moved` and not traced. Only what really changed (including strings that name the module, such as ACL resources) is a change. The moved module's configuration (plugins, observers, preferences) and its view files are matched the same way. Before, every symbol was reported as removed and added, and each one was traced.
- **Calls through generic framework types stay in the changed module.** A class that overrides a method of a type that 50 or more classes extend or implement (`DataObject`, `AbstractModel`, `AbstractDb`, `Template`, UI component data providers) reaches callers typed against that type only in its own module, and in the modules of its supertypes. Other modules call those methods on objects of their own. Code they leave out is listed once per method, with the reason `dispatch_scoped`, under "May also reach". Before, a new model or block reached nearly every page of the store. Real extension points (shipping carriers, totals collectors, payment methods, product types) have far fewer subtypes and are followed as before. See [ADR 0006](docs/adr/0006-generic-supertype-scope.md).
- **Oversized results stay writable.** With more than 2,000 paths, each entry point lists its 3 shortest. With more than 2,000 stopped traces, `truncated` lists each place once. Both add a `truncated` partial reason that says so. Merge requests still count every path. Writing the JSON no longer holds an encoded copy of the whole result, and running out of memory while writing it says the result is too large instead of pointing at `index.max_file_kb`.

## [0.2.1] - 2026-12-14

The GitHub Action can be published to GitHub Marketplace. Reports don't change. Use `ghcr.io/hattabgroup/qa-impact:0.2.1`, or `:0.2`, which now points at it; `uses: hattabgroup/qa-impact@v0.2` now runs this release.

### Changed

- The GitHub Action is named "QA Impact Checklist" (`name` in `action.yml`), since GitHub Marketplace needs a name no other action or account uses. `uses: hattabgroup/qa-impact@v0.2` is unchanged.

## [0.2.0] - 2026-12-14

Laravel support, and a GitHub Action. It includes everything in [0.2.0-beta.1](https://github.com/hattabgroup/qa-impact/releases/tag/v0.2.0-beta.1), listed below. Magento projects get the same reports as with 0.1.4, apart from the tool's version, and keep their index.

From this release on, the command-line options, the exit codes, the JSON result (schema 1.2), the scenario selectors, the GitHub Action's inputs and outputs, and the adapter contract change only in a new minor version (0.3.0), and such changes are listed here. Use `ghcr.io/hattabgroup/qa-impact:0.2.0`, or `:0.2`, which follows the 0.2 releases. In GitHub Actions, use `uses: hattabgroup/qa-impact@v0.2`. See [docs/laravel.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0/docs/laravel.md) and [docs/ci-github.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0/docs/ci-github.md).

### Changed

- Adapter API v1 is stable: the contract in [docs/adapter-api.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0/docs/adapter-api.md) changes only through an ADR and a new minor version.
- The GitLab CI template's default image is `ghcr.io/hattabgroup/qa-impact:0.2` instead of `:0.1`. Set `QA_IMPACT_IMAGE` to `ghcr.io/hattabgroup/qa-impact:0.1` to stay on 0.1.
- `make release-image` builds `qa-impact:0.2`.

## [0.2.0-beta.1] - 2026-12-14

A pre-release of 0.2: Laravel support, and a GitHub Action. QA Impact now finds the framework of the project it analyses (`adapters: auto`, the new default) and turns a change in a Laravel application into the routes, commands, jobs, schedules, Livewire components and Filament pages to test, with the same evidence as for Magento. A GitHub Action runs it on pull requests, pushes and deployments.

Magento projects get the same reports as with 0.1.4, byte for byte apart from the tool's version: the JSON result still says schema 1.1, and the index is not rebuilt. A Laravel report uses result schema 1.2, which accepts entry point kinds a consumer may not know yet. The adapter contract, for anyone adding a framework, is documented in [docs/adapter-api.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/adapter-api.md) and becomes stable with 0.2.0.

To try it, use `ghcr.io/hattabgroup/qa-impact:0.2.0-beta.1`, or in GitHub Actions `uses: hattabgroup/qa-impact@v0.2.0-beta.1` with `image: ghcr.io/hattabgroup/qa-impact:0.2.0-beta.1`. A pre-release publishes neither the `:0.2` image nor the `v0.2` action tag; both come with 0.2.0. With Composer, `composer create-project --no-dev hattabgroup/qa-impact:0.2.0-beta.1 /opt/qa-impact`. Options and selectors added in 0.2 may still change before 0.2.0; the 0.1 ones don't.

### Added

- The Laravel adapter: Laravel 11, 12 and 13 supported and validated on public apps, 10 and older best effort. See [docs/laravel.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/laravel.md) and the [support matrix](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/support-matrix.md#laravel-adapter-v02). Everything is read statically: the tool never boots the application.
  - Entry points: routes (`ep:route:`, with their middleware, and `ep:route_group:` for a middleware group), artisan commands, the schedule, queued jobs and listeners, Livewire components, and the pages, resources and widgets of Filament panels (detected level).
  - Routes are read from `bootstrap/app.php` (Laravel 11+) or the `RouteServiceProvider`, with groups, prefixes, resources, controllers and middleware. A form request's hooks and a bound model's route key are part of the route.
  - The trace follows container bindings and facades, `app()` and `resolve()`, job dispatches, events and their listeners, model observers and closures, mailables and notifications, local scopes, and the methods Laravel calls on the app's objects (an API resource's `toArray()`, a rule's `validate()`, a `Responsable`, an exception's `render()`, a queued job's `failed()`, a model's custom casts).
  - Views: Blade templates (layouts, includes, components and `view()` calls), Livewire components, and Inertia pages with the scripts and styles they import. A changed template reaches the routes that render it.
  - Notes for what Laravel runs by convention, under **May also reach**: policies and gates, accessors, relations, model properties Eloquent reads (`$with`, `casts()` …), service providers, controller methods no route reaches, and callables in configuration files.
  - What can't be read is reported: a computed route URI or middleware, routes that packages register, a view that doesn't exist, a computed view name, and files the trace can't follow (configuration, migrations, translations: the partial reason `untraced_file`).
  - Scenario selectors `route`, `route_group`, `command`, `schedule`, `job`, `livewire`, `filament` and `view`. See [docs/scenarios.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/scenarios.md).
  - Commands: `laravel:routes` lists every route read and, with `--compare=routes.json` (the output of `php artisan route:list --json`), the routes missed; `laravel:bindings` lists the container bindings and facades, or what one type is bound to and the entry points that use it; `laravel:filament` lists each panel and what it serves.
  - `examples/laravel-shop`, a small Laravel 12 shop with its expected report, and `repro:init --framework=laravel` for a Laravel reproducer.
- `adapters: auto`: the framework is detected on the commit analysed (Laravel when `composer.json` requires `laravel/framework`, Magento from `app/etc/config.php`, `bin/magento` or a `registration.php`). If both match, both run and the report warns. If neither does, Magento runs as before, with a warning. `config:dump` shows what was picked, for example `auto → laravel (detected)`.
- `qa-impact entry-points` lists the entry points of the adapters in use, grouped by kind, for Laravel and Magento alike. `magento:entry-points` is unchanged.
- A GitHub Action, `uses: hattabgroup/qa-impact@v0.2`, in three modes: `pr` (the pull request), `push` and `deployed` (exactly what reached an environment since the last deployment, split by pull request). It writes the short report to the job summary, uploads the report directory as an artifact, and with `comment: true` keeps one pull request comment up to date. The index is kept in the Actions cache and saved from the default branch. A partial report is a warning, not a failure. See [docs/ci-github.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/ci-github.md) and the example workflows in `ci/github/examples/`.
- `report:render --format=summary` (the scenarios to run and the entry points without a scenario, no evidence) and `--format=comment` (the summary with a hidden marker and result hash, to update one comment in place).
- Deployment reports read GitHub's merges: a merge commit `Merge pull request #21 from …` and a squash merge `Title (#22)` belong to pull request `#21` or `#22`, shown as `#21` in the report. GitLab's `!42` is unchanged.
- Result schema 1.2: entry point kinds and ids follow a pattern instead of a fixed list, the file kind `view`, the partial reason `untraced_file`, and `input.warnings` for the "several frameworks" warning. A result is written as 1.2 only when it uses one of these, so Magento results stay 1.1. Consumers that read `kind` should accept values they don't know.
- New unresolved reasons, shown as notes: `dynamic_view_name` and `container_resolution`.
- [docs/adapter-api.md](https://github.com/hattabgroup/qa-impact/blob/v0.2.0-beta.1/docs/adapter-api.md) documents the contract for a new framework adapter, with the contract test suite every adapter must pass.

### Changed

- `adapters` defaults to `auto` instead of `magento`. A Magento project is detected, or falls back to Magento, so nothing changes for it. An explicit list in `qa-impact.yml` still wins.
- The scenario schema (still version 1) accepts any lower-case selector kind, checked against the adapters in use, and `module:` accepts any adapter's component names.
- Generated test cases say which framework the project uses: the prompt describes a Magento store, a Laravel application, or a web application, with notes for each framework's entry points.
- The release workflow also moves the action's `v<major>.<minor>` tag (`v0.2`), so `uses: hattabgroup/qa-impact@v0.2` follows the latest 0.2 release.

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

[Unreleased]: https://github.com/hattabgroup/qa-impact/compare/v0.2.7...HEAD
[0.2.7]: https://github.com/hattabgroup/qa-impact/compare/v0.2.6...v0.2.7
[0.2.6]: https://github.com/hattabgroup/qa-impact/compare/v0.2.5...v0.2.6
[0.2.5]: https://github.com/hattabgroup/qa-impact/compare/v0.2.4...v0.2.5
[0.2.4]: https://github.com/hattabgroup/qa-impact/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/hattabgroup/qa-impact/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/hattabgroup/qa-impact/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/hattabgroup/qa-impact/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/hattabgroup/qa-impact/compare/v0.2.0-beta.1...v0.2.0
[0.2.0-beta.1]: https://github.com/hattabgroup/qa-impact/compare/v0.1.4...v0.2.0-beta.1
[0.1.4]: https://github.com/hattabgroup/qa-impact/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/hattabgroup/qa-impact/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/hattabgroup/qa-impact/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/hattabgroup/qa-impact/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/hattabgroup/qa-impact/compare/v0.1.0-beta.1...v0.1.0
[0.1.0-beta.1]: https://github.com/hattabgroup/qa-impact/releases/tag/v0.1.0-beta.1
