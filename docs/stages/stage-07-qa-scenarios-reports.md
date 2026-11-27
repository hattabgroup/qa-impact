# Stage 7: QA scenario mapping and reports

**Status:** Done (2026-11-26)  
[← Stage 6](stage-06-impact-analysis.md) · [Plan overview](README.md) · [Stage 8 →](stage-08-gitlab-ci-deployments.md)

**Objective.**
- Map impacts onto an optional, team-owned scenario catalog.
- Generate specific questions for uncovered entry points.
- Freeze JSON v1 and the full Markdown rendering.

**Dependencies.** S6.

**Owner.** Eng B, with the QA lead co-owning the catalog schema. **Estimate:** 5–7 days.

## Commands

```
qa-impact analyze --repo=<path> --base=<rev> --head=<rev> [--out=<dir>]     # uses scenarios.catalogs
qa-impact scenarios:validate --repo=<path> [<catalog>…] [--rev=HEAD] [--syntax-only]
qa-impact report:render <qa-impact.json> [--out=<file>]
```

- **`analyze`** reads the catalogs listed in `scenarios.catalogs`, from `qa-impact.yml`, `--set` or `QA_IMPACT_SCENARIOS_CATALOGS`.
  - An invalid catalog stops it before any analysis, with exit code 2 and every error as `file:line`.
  - With `--out`, the summary line now also counts scenarios:
    ```
    QA Impact a143b82..97d4a2e: complete, 6 entry point(s), 1 changed symbol(s), 1 scenario(s) to run, 5 entry point(s) without a scenario
    ```
- **`scenarios:validate`** checks catalogs, given as arguments or taken from the configuration.
  - Errors exit with code 2.
  - Warnings exit with code 0: a scenario without steps or expected outcomes, and a selector that matches nothing in the index of `--rev`.
  - `--syntax-only` skips the index.
- **`report:render`** renders a saved result document (schema `1.x`) as the Markdown report. The output is the same as the report `analyze` wrote.

The catalog format and selectors are documented for QA authors in [docs/scenarios.md](../scenarios.md). The JSON Schema is [resources/schema/qa-scenarios.v1.json](../../resources/schema/qa-scenarios.v1.json).

## Catalog (`qa-scenarios.yml` v1)

```yaml
version: 1
scenarios:
  - id: ACME-GREET-001            # stable; never reused once retired (retired: true keeps the ID reserved)
    title: Greeting API returns the configured greeting
    owner: team-storefront
    priority: high                 # business priority: critical|high|medium|low
    entry_points:                  # rest, soap, http, graphql, cron, consumer, entry_point, event, symbol, module
      - rest: "GET /V1/acme/greeting"
      - symbol: 'Acme\Greeting\Api\GreeterInterface::greet'
    steps:
      - "Call GET /V1/acme/greeting as guest"
    expected:
      - outcome: "HTTP 200 with greeting text from config"
        source: { type: spec, ref: "SPEC-12" }       # approved source: jira|spec|confluence|test|qa-lead
    tests:
      - { type: phpunit, ref: 'Acme\Greeting\Test\Unit\Model\DefaultGreeterTest' }
```

### Loading (`CatalogLoader`)

- **Several files merge into one catalog.** Ids are unique across files, and the check ignores case. A scenario that has other errors still reserves its id, so a duplicate is never hidden behind another error.
- **Errors are collected and reported together**, each as `file:line: <id>: message`:
  - invalid YAML;
  - a missing or wrong `version`;
  - unknown keys at the top level, in a scenario, or in an expected item;
  - a missing `id`, `title` or `priority`;
  - an empty or missing `entry_points` on an active scenario;
  - a malformed or unknown selector;
  - an expected outcome without a `source`.
- **Line numbers.** symfony/yaml returns no line numbers, so `YamlLines` finds them by scanning the block-style text.
- **Paths in the report.** A file under the repository root is shown relative to it. The configured paths are relative to the file that sets them (`qa-impact.yml`) or to the working directory.
- **Reproducibility.** `input.catalogs` records each file's path, sha256 and scenario count.

### Selectors (`Selector`)

| Selector | Normalised to | Example |
|---|---|---|
| `rest` | `ep:rest:<METHOD or *>:<path>` | `"GET /V1/carts/mine"`, `"/V1/carts/*"` |
| `soap` | `ep:soap:<Interface>::<method>` | `'Acme\Cart\Api\CartItemManagementInterface::add'` |
| `http` | `ep:http:<area or *>:<front/controller/action>` | `"frontend:checkout/cart/add"` |
| `graphql`, `cron`, `consumer` | `ep:<kind>:<name>` | `"Query.products"`, `"sales_clean_quotes"` |
| `entry_point` | the id itself | `"ep:cron:acme_*"` |
| `event` | `event:<name>` | `"sales_order_place_after"` |
| `symbol` | a method, or a class with all its members | `'Acme\Cart\Model\Adder::add'`, `'Acme\Cart\Model\Adder'` |
| `module` | a module name | `"Acme_Cart"` |

- `*` matches any characters, including `/` and `\`, and matching ignores case.
- A method written without `()` gets them.

## Matching (`Matcher`)

| Selector | Matches | Evidence of the match |
|---|---|---|
| Entry-point selectors | A reached entry point | The entry point's strength and hop count |
| `symbol`, `event` | A symbol whose code can run the changed code: any state of any trace. The tracer now records each reached symbol with its shortest path length and strength. | The path to that symbol. The best match per selector is kept. |
| `module` | A module with a changed file, a module-level file, or a reached entry point. Not a module a trace only passes through, because on a large merge that is most of the application. | `module` |

- **Coverage.** Only entry-point selectors cover an entry point. A symbol selector does not cover REST `POST /V1/acme/cart/items` even though its path passes through that symbol. This is why the team catalog below leaves 5 entry points uncovered, not 4.
- **Retired scenarios** never match.
- **Order of a scenario's matches:**
  1. strongest evidence first (`proven`, `inferred`, `module`);
  2. at equal strength, entry points before symbols and modules, because they are what QA calls;
  3. then fewer hops.

  The first match is the "Reached via" column and the "Why" line.
- **Order of scenarios:** by business priority, then strength, then id.

## Questions (`QuestionBuilder`)

There is one question per uncovered entry point, built from the shortest path. Uncovered entry points are ordered by strength, then id. A question names:
- the changed symbol, how it changed, and its file and line;
- the entry point and its hop count;
- the strength of the evidence;
- the handler, when it is not the changed symbol itself;
- how many other changes reach the same entry point.

An entry point whose own definition changed gets "The definition of … changed".

```
`DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and
cron `acme_checkout_reminder` reaches it in 4 hop(s), inferred evidence, through its handler `Reminder::execute()`.
No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its
approved source?
```

The Markdown states the last two sentences once, at the top of the section, and lists only the evidence per entry point. The JSON `text` keeps the full question.

## Linked tests (`TestLinker`)

| Link | When | Strength |
|---|---|---|
| `references_change` | A class under a `Test/`, `Tests/` or `tests/` directory has a static reference to a changed symbol, its class or the class's constructor. Reference kinds: call, static call, `new`, constant, extends, implements, trait. | The strongest reference. Up to 5 references are kept, plus a count. |
| `declared` | A matched scenario lists the test in `tests:`. A PHPUnit class is looked up in the index (`indexed: true/false`). When it also references the change, it is one test with `link: references_change` and `declared_by`. | `null` |

There are no name-similarity guesses. Linked tests are found with or without a catalog.

## Result document v1 (frozen)

The schema is [resources/schema/qa-impact-result.v1.json](../../resources/schema/qa-impact-result.v1.json), with `schema_version` `1.0`. It now describes every array item, and `tests/Support/SchemaAssert` validates emitted documents against it with opis/json-schema, a dev dependency.

Top-level keys, in this order:

```
schema_version, tool, input, status, partial_reasons, coverage, changes, changed_symbols, config_changes,
seeds, entry_points, scenarios, uncovered_entry_points, questions, tests, affected_modules, unresolved,
possible_callers, truncated, run
```

- **New:**
  - `scenarios`: id `scn:<id>`, with `matched_by`, steps, expected outcomes, test ids and the catalog location;
  - `uncovered_entry_points`: a list of entry point ids;
  - `questions`: id `q:<entry point id>`;
  - `tests`: id `test:<type>:<ref>`;
  - `input.catalogs`;
  - coverage counters `catalog_scenarios`, `scenarios_matched`, `uncovered_entry_points` and `linked_tests`;
  - an `id` on every `unresolved` note: `unr:<side>:<path>:<line>:<reason>`, with `:2`, `:3` … for repeats at the same place.
- **Finding ids:** `ep:`, `sym:`, `cfg:`, `scn:`, `q:`, `test:` and `unr:`. Each one is anchored exactly once in the Markdown.
- **Compatibility policy:** a minor version (`1.x`) only adds keys. Removing or changing a key is version 2. `report:render` accepts any `1.x` document.
- The plan listed `unresolved` and `questions` but not `config_changes`, `seeds`, `affected_modules`, `possible_callers` or `truncated`. Those Stage 6 keys stay.

## The report (`MarkdownRenderer`)

The Markdown is rendered from the decoded JSON only. Sections, in order:

1. **Title and status.** Scenario and uncovered counts, partial reasons, and the catalog files, or a note that there is no catalog.
2. **Scenarios to run.** A table of scenario, priority, evidence and "reached via". Then a block per scenario: priority, owner, catalog location, steps, expected outcomes with their sources, linked tests, the **Why** chain (changed code ← … ← entry point, every step with file and line), and other matches.
3. **Entry points without a scenario.** Grouped by kind in the order REST, SOAP, GraphQL, HTTP, consumer, cron. Each has a link to its evidence and the question's evidence text.
4. **What changed.** Changed symbols and configuration changes.
5. **Linked automated tests.**
6. **Evidence: entry points reached.** One collapsed `<details>` block per entry point with its shortest path.
   - Class names are short; the file path identifies them, and the JSON keeps full names.
   - `via` is left out where it only repeats the two classes (preference, extends, implements, inherited).
   - "Also reached from" shows 5 changes and a count.
7. **May also reach, possible callers.** Possible callers are capped at 15.
8. **Stopped traces.** Grouped by symbol and limit, most frequent first, top 25. The full list is in the JSON.
9. **Affected modules.** Three groups: with a reached entry point, changed, and passed through only. Each group lists up to 40 names.
10. **Coverage.**

## Runnable at end

The fixture is the Stage 6 shop, with the team catalog above in `qa/greeting.yml` and `qa-impact.yml` containing `scenarios: {catalogs: [qa/greeting.yml]}`:

```
$ qa-impact scenarios:validate --repo=<shop> --config=qa-impact.yml
Catalog OK: 2 scenario(s) (1 retired) in 1 file(s), selectors checked against HEAD (97d4a2e), 0 warning(s)
$ qa-impact analyze --repo=<shop> --config=qa-impact.yml --base=v1 --head=v2 --out=out
QA Impact a143b82..97d4a2e: complete, 6 entry point(s), 1 changed symbol(s), 1 scenario(s) to run, 5 entry point(s) without a scenario
```

```markdown
# QA Impact — a143b82..97d4a2e (explicit)

**Status: COMPLETE** · 1 scenario(s) to run · 5 entry point(s) without a scenario · 6 entry point(s) reached · 1 changed symbol(s) · qa-impact 0.1.0-dev

> Scenario catalog: `qa/greeting.yml` (2).

## Scenarios to run (1)

Sorted by business priority, then evidence strength.

| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| <a id="scn:ACME-GREET-001"></a>ACME-GREET-001 Greeting API returns the configured greeting | high | inferred | REST `GET /V1/acme/greeting` (2 hop(s)) |

### ACME-GREET-001 — Greeting API returns the configured greeting

Priority **high** · owner team-storefront · catalog `qa/greeting.yml:3`

**Steps**

1. Call GET /V1/acme/greeting as guest

**Expected**

- HTTP 200 with greeting text from config — source: spec SPEC-12

**Linked tests:** [`Acme\Greeting\Test\Unit\Model\DefaultGreeterTest`](#test:phpunit:…) (declared, not found in the index)

**Why:** `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) ← `GreeterInterface::greet()` (di preference webapi_rest, `app/code/Acme/Greeting/etc/di.xml:4`) ← REST `GET /V1/acme/greeting` (entry point webapi_rest, `app/code/Acme/Greeting/etc/webapi.xml:4`) · [evidence](#ep:rest:GET:/V1/acme/greeting)

Also matched: `symbol: Acme\Greeting\Api\GreeterInterface::greet` → `GreeterInterface::greet()` (1 hop(s)) (inferred).

## Entry points without a scenario (5)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### REST (1)

- <a id="q:ep:rest:POST:/V1/acme/cart/items"></a>REST `POST /V1/acme/cart/items` — inferred, 4 hop(s) · [evidence](#ep:rest:POST:/V1/acme/cart/items)
  `DefaultGreeter::greet()` changed (body changed, `app/code/Acme/Greeting/Model/DefaultGreeter.php:16`) and REST `POST /V1/acme/cart/items` reaches it in 4 hop(s), inferred evidence, through its handler `CartItemManagementInterface::add()`.

### SOAP (2) …   ### consumer (1) …   ### cron (1) …

## Evidence: entry points reached (6)

<details><summary><a id="ep:cron:acme_checkout_reminder"></a>cron <code>acme_checkout_reminder</code> · inferred · 4 hop(s) · Acme_Checkout</summary>

1. cron → `Reminder::execute()` — declared [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`
2. `Reminder::execute()` → `Adder::add()` — call, inferred — `app/code/Acme/Checkout/Cron/Reminder.php:15` (property $adder)
3. `Adder::add()` → `GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `GreeterInterface::greet()` → `DefaultGreeter::greet()` — di preference [crontab], inferred — `app/code/Acme/Greeting/etc/di.xml:4`

</details>
…
```

The shop fixture has no test class, so the declared test is flagged "not found in the index". In `ScenarioMappingTest`, the fixture adds `DefaultGreeterTest`, which calls `new DefaultGreeter(…)->greet()`, and the same test is then `references_change`, `proven`.

## Same analyzer, two catalogs (fixture change: `DefaultGreeter::greet` body)

| | Empty catalog | Team catalog above |
|---|---|---|
| `scenarios` | `[]` | `ACME-GREET-001` (priority high, strength inferred, tests 1) |
| `uncovered_entry_points` | 6 entry points, each with a question | 5 (REST GET is covered) |
| `tests` | `DefaultGreeterTest` (references_change, proven) | the same test, also `declared_by` ACME-GREET-001 |
| `status` | `complete` | `complete` |

The plan's table said 3 uncovered entry points and `proven`. The Stage 6 fixture reaches 6 entry points: two REST, two SOAP, a consumer and a cron job. The REST path passes a di.xml preference, which is `inferred`.

## Tests and negative tests

| Test | What it proves |
|---|---|
| `Unit/Scenario/SelectorTest` (22 cases) | Every selector kind normalises and matches as documented, including wildcards, any method or area, a class meaning its members, and case. Malformed selectors are explained. |
| `Unit/Scenario/CatalogLoaderTest::testLoadsAValidCatalog` | Selectors, lines, expected outcomes, file hash and retired scenarios |
| `…::testTheShippedJsonSchemaAcceptsTheSameCatalog` | `qa-scenarios.v1.json` accepts the documented catalog and rejects a missing source or an unknown selector |
| `…::testEveryErrorIsReportedWithItsFileAndLine` | **Negative:** a duplicate id across two files (even when the first copy has errors), an unknown selector, a missing source, a bad priority, a malformed REST selector and an unknown key, all with `file:line`, in one run. Exit code 2. |
| `…::testFileLevelErrors`, `…ScenariosWithoutSteps…AreWarnings`, `…MissingFile…` | File-level errors, warnings, a missing file |
| `Unit/Scenario/MatcherTest` | A module selector ignores modules a trace only passes through. Best evidence first, entry points before symbols. A symbol match covers no entry point. |
| `Integration/Scenario/ScenarioMappingTest::testWithoutACatalogEveryEntryPointGetsAQuestion` | 6 uncovered entry points, one question each, in order. The exact question text. A test linked by reference, and an unrelated test not linked. |
| `…::testTheTeamCatalogCoversTheGreetingApi` | The two-catalog table above, coverage counters and `input.catalogs` |
| `…::testSelectorKindsPriorityOrderAndRetiredScenarios` | REST wildcard, module, class and symbol matches; priority order; an unrelated cron job and a retired scenario not matched |
| `…::testMarkdownAnchorsEqualTheJsonFindingIdsAndJsonFollowsTheSchema` | **Parity:** the set of `<a id>` anchors equals the set of finding ids. The JSON validates against v1. The "Why" line, the question layout, the collapsed evidence and the section order. |
| `…::testTwoRunsAreByteIdentical` | Determinism with a catalog |
| `Integration/Cli/ScenarioCommandsTest` | `scenarios:validate` warnings at the right lines; **negative:** a missing source exits 2 with `file:line` from both `scenarios:validate` and `analyze`; `report:render` gives exactly what `analyze` wrote, and rejects invalid JSON, schema 2.0 or a missing file with exit code 2 |
| `Impact/ImpactAnalyzerTest::testDocumentIsDeterministicAndEveryHopHasEvidence` | Now validates the whole document against the v1 schema |
| `Unit/Config/ConfigLoaderTest` | Catalog paths are relative to the configuration file, or to the working directory for the environment |

Mutation check: matching retired scenarios, matching modules a trace only passes through, and linking callers outside test directories each make a test fail.

## Definition of done

| Criterion | Evidence |
|---|---|
| The empty and team catalog fixtures pass | `ScenarioMappingTest` |
| The parity test passes | `testMarkdownAnchorsEqualTheJsonFindingIdsAndJsonFollowsTheSchema` |
| All emitted JSON validates against the v1 schema | Same test, and `ImpactAnalyzerTest` |
| Two runs produce byte-identical JSON under `SOURCE_DATE_EPOCH` | `testTwoRunsAreByteIdentical`, `AnalyzeCommandTest::testPrintsTheReportAndIsReproducible` |
| **Negative:** a duplicate id or a missing `source` exits 2 with `file:line` | `CatalogLoaderTest`, `ScenarioCommandsTest` |
| Quality gates | 193 tests and 899 assertions, green on PHP 8.3, 8.4 and 8.5. PHPStan level 8 is clean, and php-cs-fixer reports nothing to fix. |
| **Milestone M3:** the QA lead receives the checklist for one real internal MR with a pilot catalog of 5–10 scenarios | **Open.** The tool side is ready and was run with a 5-scenario test catalog (below). The pilot catalog must come from the QA lead. |

## Real-repository check (internal Magento 2.4.7-p4, read-only, Docker PHP 8.3)

This is the same release merge as Stage 6: 48 changed symbols, 17 configuration changes, 124 entry points, and a partial result (stopped traces, base-side vendor unavailable). The index was warm.

| | Stage 6 | Stage 7 |
|---|---|---|
| `analyze` | 17 s | 16–22 s, with or without a catalog |
| Markdown | 687 KB | **300 KB**. The part above the collapsed evidence is about 81 KB. |
| Entry point evidence | 350 KB: a table plus every path step with full class names | 199 KB in 124 collapsed blocks (median 1.6 KB) |
| Stopped traces | 294 KB, one line per stopped trace (2,899) | 2 KB: one table of 891 places, top 25 shown |
| Affected modules | 5 KB, one line per module (150) | 3 lines: with an entry point, changed, passed through only |
| JSON | 7.4 MB | 7.5 MB (unchanged; see Notes for Stage 8) |

**A 5-scenario test catalog** (written by engineering to exercise the tool, not the QA pilot):
- **Matched (4 of 5):**
  - checkout matched through two REST selectors, one with a wildcard;
  - registration matched through REST and a frontend controller;
  - credit-memo e-mails matched through a `symbol` selector;
  - invoice PDF matched through a `module` selector.
- **Not matched:** a scenario with typo selectors.
- **Questions:** 120 entry points remain uncovered: 43 HTTP, 24 REST, 23 SOAP, 22 GraphQL and 8 cron.
- **Validation:** `scenarios:validate` on the full index took 4 s. It flagged exactly the two typo selectors, plus the missing steps and expected outcomes.
- **Linked tests:** none. The changed classes have no test classes that reference them.

## Deviations from the original plan

- **Selectors.**
  - `entry_point` (a raw id) and `soap` were added.
  - `*` wildcards and case-insensitive matching were added.
  - `symbol` matches any symbol a trace reached, which means "this code can run the change", not only the changed symbols.
- **`module` selectors** ignore modules a trace only passes through. Otherwise every module scenario would match on a large merge.
- **Only entry-point selectors cover entry points.** This is the plan's own example: REST is covered, the cart route is not.
- **`expected` and `steps` are optional and warned.** The plan only required a `source` on each expected outcome. That is still an error.
- **Questions in the Markdown** show the evidence per entry point and state the common question once. The JSON keeps the full text.
- **Linked tests** have their own top-level `tests` array and Markdown section. Tests that reference the changed code are listed even without a catalog.
- **Unresolved notes** got ids (`unr:…`) so that the parity rule covers every finding.
- **opis/json-schema** was added as a dev dependency for schema validation in tests. The runtime loader validates by hand to give `file:line` messages.

## Files

```
src/Scenario/{Catalog,CatalogException,CatalogIssue,CatalogLoader,Matcher,QuestionBuilder,
              Scenario,ScenarioMapper,ScenarioMatch,Selector,TestLinker,YamlLines}.php
src/Report/{Labels,MarkdownRenderer}.php
src/Impact/ReachedSymbol.php                 the tracer's reached symbols (TraceOutcome::$symbols)
src/Cli/Command/{ScenariosValidateCommand,ReportRenderCommand}.php
src/Result/AnalysisResult.php                v1: scenarios, uncovered_entry_points, questions, tests, unresolved ids
src/Index/IndexReader.php                    hasSymbolLike()
src/Config/ConfigLoader.php                  catalog paths relative to their source
resources/schema/qa-impact-result.v1.json    frozen v1
resources/schema/qa-scenarios.v1.json
docs/scenarios.md                            catalog guide for QA authors
tests/Unit/Scenario/*, tests/Integration/Scenario/ScenarioMappingTest.php,
tests/Integration/Cli/ScenarioCommandsTest.php, tests/Support/SchemaAssert.php
```

## Follow-up after the first real ticket (2026-11-26)

The first run on a single merged ticket from another Magento project (one method added to a menu block, merged months before) showed two gaps, both fixed:

- **Per-package vendor indexing.** The installed `vendor/` was built from a newer `composer.lock`, so the tool skipped all of `vendor/`, including the one package that held the new method's only caller. Now the packages locked at the same version and reference are indexed. The snapshot records the others (vendor state `partial`, index schema 4), and the report names them (`vendor_packages_skipped`). Metapackages are ignored, since they have no files. On that ticket, 6 packages were skipped instead of the whole `vendor/`.
- **Non-virtual calls after a lift.** With `vendor/` indexed, the trace lifted the block's `_construct()` to Magento's `Template::_construct()`. It then followed every `parent::_construct()` call in other blocks: 61 stopped traces, 152 modules and 13 "may also reach" notes. A `parent::m()`, `self::m()` or `T::m()` call runs exactly the method it names, so the tracer no longer follows it from a lifted method. After the fix the trace passes through 2 modules and stops cleanly.

- **Layout XML tracing (pulled forward from backlog item 2).** Blocks reach pages through layout XML, so the ticket still reached no entry point. Layout files now give page entry points `ep:layout:<area>:<handle>`, which target each class a layout file creates: blocks, `referenceBlock` classes, and object arguments such as view models. A trace that runs any method of exactly that class reaches the page. Theme files count for every theme, and the evidence names them. `<update handle>` is followed, and a di.xml preference for the block class is applied. Catalogs select pages with `layout: "[area:]handle"`. The Magento adapter is now version 3. On that project the index holds 586 handles (206 frontend, 380 adminhtml) from 3,558 declarations. The ticket now reaches `frontend default (every page)` in one hop: the theme re-declares the menu block with the changed class (a theme `layout/default.xml` file, present in three themes). `remove`, `move`, page layouts and handle-to-URL mapping are not evaluated.

- **Observers are not lifted to `ObserverInterface::execute()`.** Rerunning the release merge with layout tracing gave 9 new pages, and every path went through Magento's generic event invoker. A changed observer was lifted to `ObserverInterface::execute()`, whose only caller is the invoker that runs every observer of every event, and from there to every `dispatch()` in the code base. Adapters now name such framework-dispatched methods (`FrameworkAdapter::frameworkDispatchedMethods()`): Magento names the observer interface and the GraphQL resolver interfaces, whose implementations already have their real callers through `events.xml` and `schema.graphqls`.

- **Changed layout files and templates reach pages.** The release merge changed pages only through layout XML and templates, so it reached no page. Now every handle with a layout file is a page targeting the pseudo-symbol `layout handle <handle>`, and the Magento adapter adds three edge kinds: `layout_file` (handle → its layout files), `layout_update` (handle → each handle it includes) and `template` (layout file → each template its blocks render: the `template` attribute, or a string argument named `template`). A changed file the graph links to a page is a seed with origin `file`; a deleted one is traced in the base revision. A template resolves to the module's `view/<area|base>/templates/` file (`proven`) and to every theme's `<theme>/Vendor_Module/templates/` override (`inferred`). Handle pages are not compared as changed entry points: they come and go with layout files, which are already seeds, and without vendor/ a project file can look like the first file of a handle Magento declares. Layout extractor version 2, Magento adapter version 4.
- **Templates set in PHP.** A new extractor, `magento-php-template@1`, reads `protected $_template = '…'`, `->setTemplate('…')` and `$this->_template = '…'` with string literals. It parses only files that mention them. A class's default template is linked from `C::$_template` and inherited by subclasses that do not redeclare it. A layout block that sets no template links to its class's `$_template` (`block_template`). A method that sets a template links to it. Adding the extractor changes the fact key of every PHP file, so the first index build after upgrading re-extracts all PHP once. On the release project, 369 template declarations were read from vendor code and 4 from the project's own code, and 418 layout blocks link to their class's default template. For example, `Magento_Shipping::order/shipment.phtml` now reaches the customer and guest shipment pages. The release merge's report is unchanged, since its templates are set in layout XML.

Release merge, before and after these follow-ups (no catalog):

| | Before | After |
|---|---|---|
| Entry points | 124 | 120: 4 removed, all reached only through the generic event invoker (cron `indexer_reindex_all_invalid`, `indexer_update_all_views`, `system_backup`, and adminhtml `catalog/product/validate`). None added or changed. |
| Page entry points (`layout`) | – | 12, all frontend. The checkout page and the customer address list and edit pages are reached through the merge's layout files (2 hops). The theme's override of the customer address form template reaches 9 pages (3–4 hops), including the multishipping address pages, a payment provider's PayPal review page and the saved-cards page, whose layout files render that template. |
| Stopped traces | 2,899 | 919 |
| "May also reach" notes | 25 | 11 |
| Affected modules | 150 | 48 (the 2 added declare the pages) |
| Vendor, base side | unavailable | partial (only the packages that changed in the merge are skipped) |
| Markdown / JSON | 426 KB / 7.5 MB | 315 KB / 6.7 MB |

With the pilot catalog the same 4 scenarios match, and uncovered entry points go from 120 to 128 (4 invoker false positives removed, 12 pages added). The single ticket's report is unchanged.

Fixtures: `tests/Integration/Impact/LayoutTracingTest.php`, and `ImpactPrecisionTest::testAnObserverIsReachedThroughItsEventsNotThroughTheGenericInvoker`. Mutation checks: following layout entry points from dispatch states, dropping `<update handle>`, and comparing handle pages as changed entry points are all caught.

## Follow-up after the first QA walkthrough (2026-11-27)

Running real ticket branches end to end, the way QA will, showed three more gaps:

- **`soap:` selectors never matched.** A selector value written as `Class::method` gets `()` appended, which is right for `symbol:` but not for SOAP entry point ids (`ep:soap:<Interface>::<method>`, without `()`). A `soap:` selector now drops the trailing `()`, so it matches written with or without them. `SelectorTest` had the same wrong id format and was corrected.
- **Blocks created in templates.** A ticket changed only a theme's date-of-birth widget template. The widget's class sets that template in `_construct()`, but the class is created inside the registration, account-edit and header login templates with `$block->getLayout()->createBlock(…::class)`, and templates were not read as PHP. The report said COMPLETE with 0 entry points. A new extractor, `magento-phtml-block@1`, reads `createBlock()` with a literal class from templates that mention it, plus a `setTemplate('…')` chained on the same call. A template links to the created class (`creates_block`, after di.xml preferences) or directly to the chained template file. Any member of exactly that class reaches the template, as for a class a layout file creates, and only from a trace that runs that class's code: a template that creates Magento's plain `Template` must not reach a subclass's `_construct()`. A first version without that rule added 3 wrong pages on the ticket, through an order template that creates a plain `Template`. The ticket now reaches the 4 pages a person would list: account create, account edit, every page (the header login flyout), and multishipping registration, which includes account create.
- **A view file that reaches no page made the report read "nothing to test".** A changed template, layout file, JavaScript, style sheet or UI component under a module's `view/` or a theme that reaches no entry point now makes the result partial, with reason `untraced_view_file` and a message that says why and asks QA to test the pages that show it by hand. A theme's view files are its `web/` and `<Vendor_Module>/` folders; its `i18n/`, `etc/` and `media/` are not. A change to one style sheet is now PARTIAL with that reason, not COMPLETE with 0 entry points. The Markdown report shows at most 10 reasons per code; the JSON has them all.

The release merge is otherwise unchanged: the same 132 entry points, including the same 12 pages, 48 affected modules and 919 stopped traces. It gains 8 `untraced_view_file` reasons, all real: the checkout style sheets and LESS files, a `requirejs-config.js`, and two checkout JavaScript components the theme changed. A first version also counted the theme's translation CSV, which is why theme files are limited to `web/` and module folders.

Fixtures: `LayoutTracingTest::testATemplateThatCreatesABlockReachesThePagesThatRenderIt` (including the plain-`Template` guard and the partial reason for a style sheet), `testAChangedTemplateReachesThePagesWhoseLayoutRendersIt` (an unused template and a disabled module's template are partial), `PhpConfigExtractorsTest::testBlocksCreatedInTemplates` and `SelectorTest`. Mutation check: following `creates_block` from a lifted method is caught.

## Notes for Stage 8

- **The pilot.** M3 needs the QA lead's pilot catalog of 5–10 scenarios. Run it with `scenarios:validate` first. Then run `analyze` on one real MR and hand over `qa-impact.md`.
- **Anchors on GitLab.** The report uses `<a id>` anchors, `<details>` blocks and in-page links. Check how GitLab renders a Markdown artifact. If it strips `id` attributes, link to headings instead, but keep the anchors for the parity test.
- **JSON size.** The JSON is 7.5 MB on a large merge. It holds every seed's path to every entry point (850 paths) and every stopped trace. That is fine as a job artifact. If an integration needs less, add a `--json-paths=shortest` option instead of trimming v1.
- **REST and SOAP pairs.** The same service often appears as a REST route and a SOAP operation: 24 and 23 on the release merge. A later report could fold them into one item.
- **Catalog location in CI.** Catalogs are read from the job's checkout. Record the catalog's commit if the catalogs move to a separate repository; `input.catalogs` already has each file's sha256.
