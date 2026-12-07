# Open Decisions

[Plan overview](README.md)

Each decision lists the recommended default. Record the final choice and its date here once it is made.

| ID | Decision | Recommended default |
|---|---|---|
| D1 | Composer vendor name and license | An org-owned Packagist vendor (`<vendor>/qa-impact`) and **MIT**. All runtime dependencies are MIT or BSD. |
| D2 | Tool runtime PHP floor | **Resolved (2026-11-24): `^8.3`.** Tested on 8.3, 8.4 and 8.5, with 8.6 added when it is GA (added 2026-12-07, after its release on 2026-11-19). The tool runs inside Magento 2.4.7 containers and on the PHP 8.3.6 host. Code must avoid 8.4-only syntax and functions; php-cs-fixer `@PHP83Migration` and PHPStan `phpVersion` enforce this. Revisit when 8.3 reaches end of life (security support ends 2027-12-31). |
| D3 | Install mode | **Standalone** (`create-project` or Docker), never `require --dev` inside the Magento project, to avoid Symfony and parser version conflicts. A PHAR (box) is optional in v0.2. |
| D4 | Vendor indexing in CI | Index `vendor/` when present, reusing an existing build job's artifact. Otherwise `app/code` plus `composer.lock` only, flagged `partial` when the lock changes. Config `index.vendor: all\|xml-only\|none`, default `all`. |
| D5 | Index cache location | `$XDG_CACHE_HOME/qa-impact/<repo-hash>`. In CI, `$CI_PROJECT_DIR/.qa-impact-cache` with a GitLab cache that only the default branch pushes. |
| D6 | Source of the previous deployed SHA | **Resolved (2026-11-27):** deploys already run in GitLab CI, so the `qa-impact:deployed` job follows the deploy job, and `analyze --deployed --state-file` keeps the last deployed commit on the runner's machine (shell runner). Without a state file (first run, Docker executor) the pushed range `CI_COMMIT_BEFORE_SHA..CI_COMMIT_SHA` is used. |
| D7 | Traversal limits | `max_depth=8`, `max_fanout=200`. Hitting either limit is partial and reported, and both are tuned with Stage 9 data. |
| D8 | Status semantics | `partial` only for analysis gaps (parse failure, missing side, truncation, unowned path). Unresolved references and module-level files are reported but do not make the result partial. `--fail-on=partial` gives strict CI. |
| D9 | Retry mechanism | **Resolved (2026-11-27):** the GitLab server is 16.10 or newer, so the template uses `retry: {max: 2, exit_codes: [5]}`. Exit 4 deepens the clone once inside the job script. |
| D10 | Release gate if thresholds are missed | Ship v0.1.0 only if there are 0 silent misses. Other threshold misses ship as `v0.1.0-beta` with published metrics. |
| D11 | Public hosting | Public GitHub repo as the canonical home, with the internal GitLab mirror running the CI template. |
| D12 | Expectation source enforcement | Missing `expected[].source` is an **error**, because the stage requires an approved source. `qa-lead` counts as a valid source type. |
| D13 | Default `index.vendor` in CI | **Partly resolved (2026-11-27):** keep `all`. On a shell runner, `QA_IMPACT_MAGENTO_ROOT` links an installed `vendor/` into the clone, and the index stays in the runner's home directory (no GitLab cache upload). On a Docker executor, use a `vendor/` artifact or accept app-code-only results. Originally: On the internal project, `all` costs 262 s cold, 4 s warm and a 426 MB index; `none` costs 5 s and about 20 MB but misses third-party callers. Recommended default: keep `all` locally. In CI, use `all` with the default-branch warm cache; if cache size is a problem, `xml-only` after Stage 5. |
| D14 | Module status in CI when `app/etc/config.php` is git-ignored | **Partly resolved (2026-11-27):** on a shell runner, `QA_IMPACT_MAGENTO_ROOT` copies the installed `config.php` into the clone; otherwise commit it. Originally: Locally the tool reads it from disk; a CI clone has none, so every registered module counts as enabled (issue `module_config_missing`), which over-reports disabled modules. Recommended: commit `config.php` (Magento's own recommendation), or let the CI job provide it with `--config`/a future `magento.config_php` setting. |
