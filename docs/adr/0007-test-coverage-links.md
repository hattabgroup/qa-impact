# ADR 0007: Link tests from PHPUnit XML coverage

**Status:** Proposed (2026-12-23); direction agreed in discussion #100.

## Context

Tests are linked to a change only through what the index can show: a test class that references the changed code (`references_change`), or a test a matched scenario declares (`declared`). The support matrix lists what that misses: tests that use only `X::class`, mocks or the container. Feature tests miss it too: a test that calls `POST /checkout` never names `ShippingService`, though it runs it. And so does code the static trace cannot follow, such as a class picked from configuration at runtime, which the report lists under "Possible callers" or "May also reach".

These are the tests QA most wants to run for a change. A coverage run records exactly which test executed which line.

## Decision

- **Input:** `tests.coverage_xml`, a PHPUnit XML coverage directory (`phpunit --coverage-xml`), PHPUnit 12.5 or later. Clover is rejected as an input: it counts executions per line and does not say which test ran it.
- **Read what the change needs:** only `index.xml` is read up front (paths, SHA-1s, file names). A file's line data is parsed only for a changed file whose SHA-1 matches.
- **Trust only matching contents.** Each file of the report carries the SHA-1 of the contents PHPUnit measured (written since php-code-coverage 12.5.0; a report without it is rejected with exit code 2, no fallback). A changed file is used only when that SHA-1 equals its contents at `--head`. Otherwise it is `stale`: nothing is linked for it, and `input.warnings` says so. Paths are matched by the file's path below the report's source root, which is how PHPUnit writes them, confirmed by the SHA-1.
- **Link:** a test that executed a changed head line of a changed symbol is linked as `covers_change`, `proven`: the run shows the test executed the code (not that it checks it). When no changed line ran (a removal, a signature, a non-executable or unexecuted line), any executed line of the symbol counts; each execution records its `scope`, `changed_lines` or `symbol`. Base-side seeds are not looked up.
- **Precedence:** coverage is linked last. A test linked by a reference (`references_change`) or a scenario (`declared`) keeps that link and gains `executions` as evidence.
- **Pest:** a test run as `P\…\XTest::__pest_evaluable_…` is the Pest file the class was generated from (`test:pest:<path>`, as a catalog writes it), with the readable description as the execution's test name.
- **Report size:** the Markdown report shows the first 20 tests linked only by coverage and the total; the JSON keeps every one.
- **Result schema 1.3:** adds the link value `covers_change`, the test fields `execution_count` and `executions`, and `coverage.test_coverage`. Following ADR 0005, a document says `1.3` only when the analysis used test coverage. Without it, the result is byte-identical to 1.2 and 1.1 results.
- **No new dependency:** the report is read with `ext-dom`, which the tool already requires. Index entries that point outside the report directory are rejected.

## Alternatives rejected

| Option | Why not |
|---|---|
| Read Clover | It cannot link a test: it has no per-test data. |
| Read PHPUnit's PHP coverage (`--coverage-php`) | It is a serialized object: reading it means `unserialize()` on a file from CI, and it ties the tool to php-code-coverage's internal classes. |
| Run the tests from QA Impact | The tool only reads the target repository. Running its tests needs its environment and services. |
| Trust the report without checking contents | A report from another commit names tests for lines that moved, silently. That breaks "never drop something silently" and "evidence-backed". |
| Use coverage to prove "Possible callers" | Valuable, and a natural next step: the same per-line data can show which possible caller sites actually ran. Kept out of this change to keep it reviewable. |

## Consequences

- Teams that already produce coverage in CI get feature and integration tests in the checklist with no extra configuration of the target project.
- Consumers that read `link` must accept `covers_change` in 1.3 documents.
- Coverage of the head commit has to be produced in the same pipeline; the warning and `coverage.test_coverage.files_stale` make a mismatch visible.
