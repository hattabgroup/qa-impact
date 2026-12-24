# Tests linked by test coverage

QA Impact links automated tests to a change in three ways:

| Link | How it is found | Strength |
|---|---|---|
| `references_change` | A class under `Test/` or `tests/` names the changed code, its class or its constructor | The reference's |
| `declared` | A matched scenario lists the test in `tests:` | — |
| `covers_change` | Test coverage shows the test executed a changed line of a symbol (see [Which tests](#which-tests)) | `proven` |

`proven` means the run shows the test **executed** the changed code. It does not mean the test checks its behaviour: a test can run a line without asserting anything about it.

The first two read the code. They miss the tests that matter most to QA: a feature test that only calls a route, a test that reaches a class picked from configuration at runtime (`app(config('shipping.driver'))`), a test that builds its objects through mocks or the container. Test coverage records what each test actually ran, so it links those too.

## Producing the coverage

QA Impact reads PHPUnit's **XML coverage format**, the one that records which test executed each line. It needs **PHPUnit 12.5 or later** (php-code-coverage 12.5.0 added the SHA-1 of each file to the report, see below). An older report is rejected with exit code 2 and a message that says so; there is no fallback. Pest 4 runs on PHPUnit 12, so the same applies to Pest.

```
XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-xml build/coverage-xml
# or, with pcov:
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-xml build/coverage-xml
```

A Clover report (`--coverage-clover`) is not enough: it counts how often a line ran, not which test ran it.

**Run the tests on the head commit**, the commit you analyse. QA Impact checks this for every changed file: the report stores the SHA-1 of the contents it measured, and only a file whose SHA-1 equals its contents at `--head` is used. Coverage from another commit would name tests for lines that have moved.

## Using it

```
bin/qa-impact analyze --repo=. --base=origin/main --head=HEAD --set tests.coverage_xml=build/coverage-xml
```

or in `qa-impact.yml` (a relative path is relative to the file):

```yaml
tests:
  coverage_xml: build/coverage-xml
```

or with the environment variable `QA_IMPACT_TESTS_COVERAGE_XML`.

A directory that is not a PHPUnit XML coverage report fails before any analysis, with exit code 2.

### In CI

Run the tests with coverage in the same pipeline, then the analysis on the same commit:

```yaml
qa-impact:
  script:
    - XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-xml build/coverage-xml
    - qa-impact analyze --repo=. --mr --target=origin/$CI_MERGE_REQUEST_TARGET_BRANCH_NAME --set tests.coverage_xml=build/coverage-xml --out=qa-impact-out
```

## Which tests

For each changed symbol at the head revision (a method, function or class), a test is linked when it executed one of the symbol's **changed lines** (`scope: changed_lines`). A test that ran only other lines of the symbol, for example the logging at the top of a method whose last branch changed, is not linked.

When none of the changed lines ran, the whole symbol counts (`scope: symbol`). That covers changes that have no executed line of their own: a removed line, a new signature, a non-executable line such as a comment or a property declaration. PHPUnit's report lists only executed lines, so an executable changed line that no test ran also falls back to the symbol: the tests that ran the symbol are then the closest ones, and the report says so with `scope: symbol`.

A test that is already linked by a static reference or declared by a scenario keeps that link; coverage adds its executions as evidence. Only a test that nothing else links gets `covers_change`.

### Pest

Pest runs each test under a generated class and method: `it('pays with card')` in `tests/Feature/CheckoutTest.php` runs as `P\Tests\Feature\CheckoutTest::__pest_evaluable_it_pays_with_card`. QA Impact maps it back: the test is `pest` with the file as its `ref` (`test:pest:tests/Feature/CheckoutTest.php`, the same id a catalog's `{type: pest, ref: …}` gives), and the execution shows the readable name, `it pays with card`.

## What the report shows

Each test linked by coverage has `executions`: the test method, the changed symbol it ran, the symbol's file and lines at the head revision and the `scope` (the first 5, sorted; `execution_count` has the total). A test linked another way keeps its link and gets the executions as extra evidence.

A change to a middleware or a service provider can be executed by most of a feature suite. The JSON result lists every linked test; the Markdown report shows the first 20 tests linked only by coverage and the total. Tests linked by a reference or a scenario are always shown.

```json
{
    "id": "test:phpunit:Tests\\Feature\\CheckoutTest",
    "type": "phpunit",
    "ref": "Tests\\Feature\\CheckoutTest",
    "link": "covers_change",
    "strength": "proven",
    "indexed": true,
    "path": "tests/Feature/CheckoutTest.php",
    "reference_count": 0,
    "references": [],
    "declared_by": [],
    "execution_count": 1,
    "executions": [
        {"test": "Tests\\Feature\\CheckoutTest::testPaysWithCard", "symbol": "App\\Services\\ShippingService::cost()", "rev": "…", "path": "app/Services/ShippingService.php", "lines": "41-67", "scope": "changed_lines"}
    ]
}
```

`coverage.test_coverage` counts the changed PHP files at the head revision:

| Counter | Meaning |
|---|---|
| `files_matched` | The report has the file, measured on the same contents. Its tests are linked. |
| `files_stale` | The report has the file, measured on other contents. Nothing is linked for it, and `input.warnings` names it. |
| `files_not_covered` | The report doesn't have the file: no test executed it, or it is outside PHPUnit's `<source>`. |

## Limits

- Only changed symbols at the head revision are looked up. Removed code, and the old side of a changed signature, ran in no test of the head commit.
- Only the report's `index.xml` is read in full. A file's line data is parsed only for a changed file whose SHA-1 matches, so a large report costs the size of the change.
- Paths are matched by the file's path below the report's source root (for example `Services/ShippingService.php` matches `app/Services/ShippingService.php`), confirmed by the SHA-1.
- A result that uses test coverage is schema `1.3` ([ADR 0007](adr/0007-test-coverage-links.md)). Without it the result is unchanged.
