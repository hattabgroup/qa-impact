# Stage 11: Report store and dashboard

**Status:** In progress: 0.1.1 is prepared; finding a real project's report in the dashboard remains  
[← Stage 10](stage-10-open-source-release.md) · [Plan overview](README.md)

**Objective.** QA finds any past report again by commit hash, commit message or merge request, long after the CI artifact has expired. This is the base for [Stage 14](stage-14-test-cases.md), where an AI model turns a stored report into test cases saved next to it.

**Dependencies.** S8 (deployed reports), S10 (0.1.0).

**Constraints.**
- **The analysis output doesn't change.** `qa-impact.json` and `qa-impact.md` stay byte-identical, and every existing test passes unchanged.
- **Opt-in.** Without `--store`, nothing changes.
- **Simple.** No web framework and no JavaScript. The only new dependency is league/commonmark, and it adds no PHP extension.

| ID | Task |
|---|---|
| 11.1 | `src/Store/`: `ReportStore`, `StoredReport`, `ReportQuery` and `CommitLog`.<br>• `<dir>/reports/<project>/<id>/` holds the two report files, written to a temporary folder and renamed into place.<br>• `<dir>/index.sqlite` (WAL) holds the `reports` and `commits` tables and a `meta` schema version.<br>• The id is `<generated_at>-<head 12>`. The same report added twice is kept once; another report of the same moment gets `-2`. |
| 11.2 | `analyze --store=<dir> [--project=<name>]`, which only warns on failure. `reports:add` back-fills, and `reports:list` searches. |
| 11.3 | Search. Every word must match one of: a commit hash prefix (head, base or any commit in the range), a commit subject, a merge request title or reference, the project, the environment or the id. Matching ignores case, and `%` and `_` are plain text. |
| 11.4 | `report:render --format=html` (`HtmlRenderer`, GFM, unsafe links dropped) |
| 11.5 | `qa-impact dashboard --store --listen=127.0.0.1:5555 --workers=4`. It runs `php -S` with `resources/dashboard/router.php`, through `pcntl_exec` when available so signals reach the server.<br>• Pages: the list (search, project, environment and status filters, 50 per page) and the report (facts, commits, the report as HTML, downloads).<br>• Only GET and HEAD are allowed, and ids are matched by a strict pattern.<br>• The CSP allows no script, and all text is escaped. |
| 11.6 | The GitLab template's `QA_IMPACT_STORE` adds `--store` and `--project=$CI_PROJECT_PATH_SLUG` to the merge request and deployed jobs, and mounts the store for the Docker fallback. The image gets `EXPOSE 5555`. |
| 11.7 | Docs: [docs/dashboard.md](../dashboard.md), the README, [docs/ci.md](../ci.md) and the CHANGELOG |

**Tests.**
- `tests/Unit/Store/ReportStoreTest.php`: filing, idempotence, every search path, LIKE escaping, facets, invalid input, newer-store refusal.
- `tests/Unit/Dashboard/DashboardTest.php`: list, search, report page, escaping of hostile commit and merge request text, downloads, 404 and 405.
- `tests/Integration/Cli/ReportStoreCommandsTest.php`: `analyze --store`, `reports:add` and `reports:list`, HTML rendering, the real dashboard on a free port, and exit 2 for invalid use.
- `tests/Integration/Ci/GitLabTemplateTest.php`: the deployed job with `QA_IMPACT_STORE`.

**Done when.**
- `make check-all` passes on PHP 8.3-8.6.
- In the Docker image, the dashboard serves a store and stops at once with `--init`.
- A report produced by the GitLab template on a real project is found in the dashboard by its commit message.
- 0.1.1 is tagged.
