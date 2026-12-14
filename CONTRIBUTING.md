# Contributing to QA Impact

Thanks for helping. QA Impact is useful only if its reports can be trusted, so most of this guide is about keeping results correct and reproducible.

- **Questions and ideas:** [GitHub Discussions](https://github.com/hattabgroup/qa-impact/discussions).
- **A wrong or missing result in a report:** the [inaccurate finding](https://github.com/hattabgroup/qa-impact/issues/new?template=inaccurate-finding.yml) issue form.
- **Other bugs and feature requests:** [open an issue](https://github.com/hattabgroup/qa-impact/issues/new/choose).
- **Security problems:** never in a public issue. See [SECURITY.md](SECURITY.md).

Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Before you start

For anything larger than a small fix, open an issue or a discussion first, so we can agree on the approach before you write the code. A change to the JSON result, a new framework adapter, or a new runtime dependency always needs that discussion. [docs/adapter-api.md](docs/adapter-api.md) is the contract an adapter implements.

## Never share proprietary code

QA Impact runs on private code bases. Issues, fixtures, tests and reproducers must use **synthetic code only**: invented module and class names with the smallest number of files that shows the problem. Do not paste code, file paths, commit messages or reports from a project you are not allowed to publish.

## Setting up

The checks run in Docker, so the PHP on your machine does not matter:

```
git clone https://github.com/<you>/qa-impact.git
cd qa-impact
make install          # composer install on PHP 8.3
make check            # php-cs-fixer, PHPStan (level 8) and PHPUnit on PHP 8.3
make check-all        # the same on PHP 8.3, 8.4, 8.5 and 8.6, as CI does
make cs-fix           # fix the code style
```

With PHP 8.3 or newer installed locally (with `dom`, `libxml` and `pdo_sqlite`), `composer install && composer check` does the same.

## Rules for code

- **PHP 8.3 is the floor.** Don't use syntax or functions that need 8.4 or newer. php-cs-fixer and PHPStan are configured to catch them.
- **PHPStan level 8 and the code style must pass.** Don't add baseline entries or `@phpstan-ignore` without a comment explaining why.
- **Bug fixes start with a failing test.** Reproduce the bug first:
  - in a unit test under `tests/Unit/`;
  - or in an integration test that builds a throwaway Git repository with `tests/Support/TempGitRepo.php`, reusing the synthetic Acme fixtures in `tests/Support/` where you can.

  Then fix it. The test proves the fix and stops the bug from coming back.
- **Never drop something silently.** If the tool cannot resolve something, it records the reason and the location, or [docs/support-matrix.md](docs/support-matrix.md) lists it as unsupported. A change that adds or removes support updates that page.
- **Same input, same output.** The JSON result must be byte-identical across runs for the same commits, configuration and tool version. Don't introduce timestamps, random IDs or unsorted iteration.
- **The v1 JSON result is frozen.** [resources/schema/qa-impact-result.v1.json](resources/schema/qa-impact-result.v1.json) is a public contract. You may add optional fields. Removing or renaming a field, or changing its meaning, needs a new schema version.
- **Decisions are recorded.** A significant design choice, such as a new dependency or a new analysis approach, gets an Architecture Decision Record in [docs/adr/](docs/adr/).
- **Dependencies must be MIT, BSD-2/3-Clause, Apache-2.0 or ISC licensed.** Check them with `composer licenses --no-dev`.

## Pull requests

1. Fork the repository and create a branch from `main`.
2. Keep each pull request to one topic. Smaller pull requests are reviewed faster.
3. Add or update tests, and the docs the change affects.
4. Add a line under `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md) for any change users will notice.
5. Make sure `make check-all` passes. CI runs the same checks on PHP 8.3, 8.4, 8.5 and 8.6.
6. Fill in the pull request template.

A maintainer reviews every pull request. At least one approval and green CI are needed to merge.

## Releasing (maintainers)

1. Set `VERSION` in [src/Cli/Application.php](src/Cli/Application.php) to the new version, for example `0.2.0`.
2. In [CHANGELOG.md](CHANGELOG.md), rename `## [Unreleased]` to `## [0.2.0] - YYYY-MM-DD`, start a new empty `## [Unreleased]` section, and update the links at the bottom.
3. Merge these changes to `main`, then tag the merge commit and push the tag:
   ```
   git tag v0.2.0
   git push origin v0.2.0
   ```
4. The [release workflow](.github/workflows/release.yml) checks that the tag matches `VERSION`. It then publishes `ghcr.io/hattabgroup/qa-impact:0.2.0` (and `:0.2`), creates the GitHub release, and moves the tag `v0.2` to the release, which is what GitHub Action users pin (`uses: hattabgroup/qa-impact@v0.2`). A tag with a suffix, such as `v0.2.0-beta.1`, becomes a pre-release and moves nothing. Packagist picks up the tag by itself.
5. After the release, set `VERSION` back to a `-dev` version, for example `0.3.0-dev`.

## License

By contributing, you agree that your contributions are licensed under the [MIT License](LICENSE), the same license as the project.
