# Stage 1: Package and CLI foundation

**Status:** Done (2026-11-24). Covers tickets QI-001 and QI-002. Revised the same day to support PHP 8.3.  
[Plan overview](README.md) · [Stage 2 →](stage-02-git-change-detection.md)

**Objective.** A clean install yields a working `--version` and help. Configuration is resolved for a target repository that is supplied separately from the tool directory.

**Dependencies.** None.

**Owner.** Eng A, with the CI engineer for the pipeline. **Estimate:** 2–3 days.

## Tasks

| ID | Task | Result |
|---|---|---|
| 1.1 | `composer.json` | Done. Package `qa-impact/qa-impact` (placeholder vendor, see D1), MIT. Requires `php ^8.3`, `ext-dom`, `ext-libxml`, `ext-pdo_sqlite`, and `symfony/console`, `symfony/process`, `symfony/yaml` (`^7.4 \|\| ^8.0`). Dev requires `phpunit ^12`, `phpstan ^2`, `php-cs-fixer ^3.64`. `config.platform.php = 8.3.0` keeps the lock file installable on the 8.3 floor. This resolves Symfony to 7.4 LTS; Symfony 8 needs PHP 8.4. |
| 1.2 | `bin/qa-impact` | Done. Autoloader lookup order: `$_composer_autoload_path`, then the tool's own `vendor/`, then a parent `vendor/` when installed as a dependency. The file checks the PHP version before loading anything and is kept parseable by PHP < 8.3, which is why it is excluded from CS and PHPStan. |
| 1.3 | `Application` and `ExitCode` | Done. Exit codes are 0, 1, 2, 3, 4 and 5 (see [README](README.md#architecture)). `QaImpactException` uses the exit code as the exception code. Usage errors (unknown command or option, missing argument) map to **2**. PHP errors map to **1** through `setCatchErrors(true)`. The console never prompts, so a terminal and CI behave identically. |
| 1.4 | `TargetRepository` and `ConfigLoader` | Done. `--repo` (default: cwd) is resolved to the Git top level with `git rev-parse --show-toplevel`. Precedence: flags > `QA_IMPACT_*` env > `--config`/`QA_IMPACT_CONFIG`/`<repo>/qa-impact.yml` > defaults. The cache dir is computed outside the target repository. |
| 1.5 | `config:dump` | Done. Text or `--format=json`; shows each value and where it came from. |
| 1.6 | Quality gates and CI | Done. PHPStan level 8, php-cs-fixer (PER-CS and PHP **8.3** migration rules, so no 8.4-only syntax is introduced). PHPStan runs with `phpVersion: 80300–80599`, so 8.4-only functions are reported, PHPUnit with unit and integration suites. CI for the tool repo is defined in both `.gitlab-ci.yml` and `.github/workflows/ci.yml`, each with a PHP 8.3, 8.4 and 8.5 matrix. The `.gitlab-ci.yml` copy was removed for the open-source release: GitHub Actions is the tool's only CI. |

**Deviations from the original plan**
- **The PHP floor is 8.3, not 8.4.** Teams can run the tool inside Magento 2.4.7 containers, which run PHP 8.2 or 8.3, and directly on hosts with PHP 8.3. This resolves decision D2.
- `nikic/php-parser` is not required yet. It is added in Stage 3, where it is first used.
- `opis/json-schema` is deferred to Stage 6, when the first result schema exists.
- A generic `--set key=value` flag was added so any key can be overridden from the CLI. Dedicated flags such as `--cache-dir` still take precedence over `--set`.
- `TargetCommand` was added as a base class. It supplies `--repo`, `--config`, `--cache-dir` and `--set` to every future command (`changes`, `analyze`, and so on).

## Files

```
bin/qa-impact
composer.json  composer.lock
src/Cli/Application.php              src/Cli/ExitCode.php
src/Cli/Command/TargetCommand.php    src/Cli/Command/ConfigDumpCommand.php
src/Config/Config.php                src/Config/ConfigLoader.php
src/Config/ConfigSchema.php          src/Config/TargetRepository.php
src/Exception/QaImpactException.php  src/Exception/InvalidInputException.php
tests/Support/TempDirectory.php
tests/Unit/Config/ConfigLoaderTest.php
tests/Integration/Cli/CliSmokeTest.php
phpunit.xml.dist  phpstan.neon.dist  .php-cs-fixer.dist.php
docker/Dockerfile.dev  Makefile  .github/workflows/ci.yml
.gitignore  .gitattributes
```

## Configuration reference

`qa-impact.yml` lives at the target repository root, or is passed with `--config`. Every key is optional.

```yaml
version: 1
cache_dir: /var/cache/qa-impact       # relative paths resolve against this file's directory
adapters: [magento]
index:
  vendor: all                          # all | xml-only | none
analysis:
  max_depth: 8
  max_fanout: 200
scenarios:
  catalogs: []                         # e.g. [qa/checkout.yml]  (used from Stage 7)
```

| Key | Env var | Default |
|---|---|---|
| `cache_dir` | `QA_IMPACT_CACHE_DIR` | `$XDG_CACHE_HOME/qa-impact/<sha1(repo root)>`, else `~/.cache/…` |
| `adapters` | `QA_IMPACT_ADAPTERS` (comma list) | `[magento]` |
| `index.vendor` | `QA_IMPACT_INDEX_VENDOR` | `all` |
| `analysis.max_depth` | `QA_IMPACT_ANALYSIS_MAX_DEPTH` | `8` |
| `analysis.max_fanout` | `QA_IMPACT_ANALYSIS_MAX_FANOUT` | `200` |
| `scenarios.catalogs` | `QA_IMPACT_SCENARIOS_CATALOGS` (comma list) | `[]` |

The following are input errors (exit 2): unknown keys (typos are caught), wrong types, values outside the allowed choices, invalid YAML, and an unsupported `version`.

## How to run it

The dev tooling runs in Docker (`docker/Dockerfile.dev`, which is php-cli, git, unzip and composer), so every supported version can be tested from one machine:

```
make install            # composer install on PHP 8.3 (the floor)
make check              # php-cs-fixer + phpstan + phpunit on PHP 8.3
make check PHP=8.5      # same on PHP 8.5
make check-all          # 8.3, 8.4 and 8.5 in sequence
make smoke              # bin/qa-impact --version
```

With PHP ≥ 8.3 installed locally:

```
$ composer install
$ bin/qa-impact --version
QA Impact 0.1.0-dev
$ bin/qa-impact list
QA Impact 0.1.0-dev
...
Available commands:
  completion   Dump the shell completion script
  help         Display help for a command
  list         List commands
 config
  config:dump  Show the resolved configuration for a target repository
$ bin/qa-impact config:dump --repo=/tmp/target
repo:                /tmp/target                                                     (flag --repo or current directory)
tool_dir:            /tmp/clean                                                      (tool installation)
config_file:         (none)                                                          (no qa-impact.yml found)
cache_dir:           /tmp/.cache/qa-impact/e8a3cf5f685e9d0edfb83f2ed0eb287c3c7be3a5  (default)
adapters:            [magento]                                                       (default)
index.vendor:        all                                                             (default)
analysis.max_depth:  8                                                               (default)
analysis.max_fanout: 200                                                             (default)
scenarios.catalogs:  []                                                              (default)
```

## Negative tests

```
$ bin/qa-impact config:dump --repo=/nonexistent ; echo $?
[ERROR] Target repository not found or not a Git repository: /nonexistent      (stderr)
2
$ bin/qa-impact analyse-everything ; echo $?        # unknown command → usage error
2
$ php8.2 bin/qa-impact --version ; echo $?
QA Impact requires PHP 8.3 or newer; you are running 8.2.36.
2
```

## Definition of done

| Criterion | Evidence |
|---|---|
| A clean install followed by `--version` prints exactly `QA Impact 0.1.0-dev` and exits 0 | A fresh copy without `vendor/` in `php:8.3-cli` (and earlier in `php:8.4-cli`): `composer install` exited 0, and `--version` printed the expected line and exited 0. It also runs directly on the host PHP 8.3.6. |
| Smoke, config-precedence and negative tests pass | 24 tests, 66 assertions, all green on PHP 8.3.37, 8.4.28 and 8.5.13 |
| PHPStan reports zero errors | Level 8, `[OK] No errors` |
| Code style is clean | php-cs-fixer: 0 files to fix |

> **Milestone M1 reached: first runnable CLI.**

## Notes for Stage 2

- **pdo_sqlite on hosts:** Composer's platform check verifies only the PHP version, not extensions. A host without `pdo_sqlite` (such as the current dev host) still runs Stage 1–3 commands. Before Stage 4, install it (`apt install php8.3-sqlite3`) and add a clear runtime check for it.

- New commands extend `TargetCommand` and call `loadConfig()`. Throw `InvalidInputException` for exit 2.
- These notes were applied in Stage 2: `HistoryUnavailableException` was added, `TempGitRepo` was built, and `TargetRepository` now runs git through `GitRunner`. `GIT_CONFIG_NOSYSTEM` was dropped; see the Stage 2 deviations.
