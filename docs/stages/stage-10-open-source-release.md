# Stage 10: Open-source release

**Status:** In progress: 0.1.0 is prepared (see [Progress](#progress-2026-12-07)); the acceptance run by an engineer outside the team remains  
[← Stage 9](stage-09-validation.md) · [Plan overview](README.md) · [Stage 11 →](stage-11-dashboard.md)

**Objective.** An external engineer can install the tool, run it on public synthetic data, and report inaccuracies with a minimal reproducer.

**Dependencies.** S9.

**Owner.** Eng A, with the CI engineer. **Estimate:** 4–6 days.

| ID | Task |
|---|---|
| 10.1 | `LICENSE` (MIT, D1). A `composer licenses --no-dev` check in CI against an allowlist of MIT, BSD-2/3, Apache-2.0 and ISC. No Magento source in the repo. |
| 10.2 | `examples/acme-shop/build.sh` deterministically builds a synthetic Magento-shaped Git repo, with tags `v1` and `v2` and the S5–S7 fixtures. A published mirror `qa-impact-example-acme` exists for cloning. |
| 10.3 | Compatibility matrix in `docs/support-matrix.md`.<br>• Tool runtime: PHP 8.3, 8.4 and 8.5 run in the tool's CI; 8.6 is added once it is GA and green.<br>• Target Magento: 2.4.7, 2.4.8 and 2.4.9, by XML/PHP fixture conformance.<br>• PHP and Magento combinations are cross-checked against Adobe's official system requirements on the release date. |
| 10.4 | `docs/install.md`, `CONTRIBUTING.md` (fixture-first bug fixes, ADRs, CS/PHPStan) and `CHANGELOG.md` (Keep a Changelog) |
| 10.5 | `.github/ISSUE_TEMPLATE/inaccurate-finding.yml` and `docs/reporting-inaccurate-findings.md` |
| 10.6 | Tag `v0.1.0`, publish to Packagist, and publish the Docker image |

**Acceptance run** (clean environment, about 10 minutes):
```
docker run --rm -it php:8.4-cli bash
apt-get update && apt-get install -y git unzip && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
composer create-project hattabgroup/qa-impact /opt/qa-impact 0.1.0 --no-dev
/opt/qa-impact/bin/qa-impact --version                        # → QA Impact 0.1.0
git clone https://github.com/hattabgroup/qa-impact-example-acme /tmp/acme
/opt/qa-impact/bin/qa-impact analyze --repo=/tmp/acme --base=v1 --head=v2 --out=/tmp/out ; echo $?   # → 0
diff <(jq -S 'del(.run, .tool)' /tmp/out/qa-impact.json) <(jq -S 'del(.run, .tool)' /tmp/acme/expected/qa-impact.json)  # → no output
```
The expected report contains 1 matched scenario, 3 uncovered entry points with questions (SOAP, a controller and a cron job), and 1 possible caller the index could not prove.

**Reporting an inaccurate finding**
1. Run `analyze … --debug-bundle`. It writes `bundle.zip` containing the JSON, the resolved config, the tool and adapter versions, the PHP and git versions, and the finding IDs. Source code is excluded unless `--include-sources` is passed.
2. Run `qa-impact repro:init <dir>`, which scaffolds a 2-commit synthetic repo with the right module layout.
3. Reproduce the finding with the fewest synthetic files.
4. File the issue template with the finding ID, expected versus actual, the bundle (without proprietary code), and a link to or tarball of the reproducer.

Maintainers turn accepted reports into a fixture under `tests/Fixtures/`.

**Negative test.** `composer create-project` on PHP 8.2 fails the platform check, and `bin/qa-impact` on PHP 8.2 prints "requires PHP 8.3 or newer" and exits 2. This is documented.

**Definition of done.**
- An engineer outside the team completes the acceptance run unaided.
- The license check is green, and the tag and Packagist release are published.

## Progress (2026-12-07)

| ID | State |
|---|---|
| 10.1 | Done: `LICENSE` (MIT), and the `licenses` job in `.github/workflows/ci.yml` |
| 10.2 | Done: [examples/acme-shop/build.sh](../../examples/acme-shop/build.sh) builds the repository with the same SHAs every time; `expected/` holds the report, and `tests/Integration/Examples/AcmeShopExampleTest.php` keeps it in step with the tool. Published as [hattabgroup/qa-impact-example-acme](https://github.com/hattabgroup/qa-impact-example-acme). |
| 10.3 | Done (2026-12-07): checked against Adobe's system requirements (last updated 2026-10-13); PHP 8.6 added to CI after its release. Check again on the release date if Adobe has updated the page. |
| 10.4 | Done: `CONTRIBUTING.md`, `CHANGELOG.md` and [docs/install.md](../install.md) |
| 10.5 | Done: the issue form, [docs/reporting-inaccurate-findings.md](../reporting-inaccurate-findings.md), `analyze --debug-bundle` (with `--include-sources`) and `repro:init` |
| 10.6 | The release workflow publishes the image and the GitHub release (`v0.1.0-beta.1`). On [Packagist](https://packagist.org/packages/hattabgroup/qa-impact), updated automatically. `v0.1.0`: `VERSION` and the changelog section are set; the tag remains. |

The acceptance run's diff leaves out `tool` as well as `run`: `tool.version` changes with every release.

**Dry run of the acceptance run (2026-12-07):** in a clean `php:8.4-cli` container, `composer create-project` of `dev-main` from Packagist, then `analyze` on a clone of the published example: exit 0, and no difference from `expected/qa-impact.json` (leaving out `run` and `tool`). It took about 30 seconds. The definition of done still needs an engineer outside the team to do it unaided, on `0.1.0`.
