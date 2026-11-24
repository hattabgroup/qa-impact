# Stage 7: QA scenario mapping and reports

**Status:** Planned  
[← Stage 6](stage-06-impact-analysis.md) · [Plan overview](README.md) · [Stage 8 →](stage-08-gitlab-ci-deployments.md)

**Objective.**
- Map impacts onto an optional, team-owned scenario catalog.
- Generate specific questions for uncovered entry points.
- Freeze JSON v1 and the full Markdown rendering.

**Dependencies.** S6.

**Owner.** Eng B, with the QA lead co-owning the catalog schema. **Estimate:** 5–7 days.

**`qa-scenarios.yml` (v1)** is configurable as `scenarios.catalogs: [qa/checkout.yml, qa/catalog.yml]`. One file per team, merged, with globally unique IDs.
```yaml
version: 1
scenarios:
  - id: ACME-GREET-001            # stable; never reused once retired (retired: true keeps the ID reserved)
    title: Greeting API returns the configured greeting
    owner: team-storefront
    priority: high                 # business priority: critical|high|medium|low
    entry_points:                  # any of: rest, http, cron, consumer, graphql, event, symbol, module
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

| ID | Task |
|---|---|
| 7.1 | JSON Schema `qa-scenarios.v1.json`, `CatalogLoader`, and a `scenarios:validate` command.<br>• Errors: duplicate IDs, unknown selector, missing `expected[].source`. Warnings: a selector that matches no indexed entry point at HEAD. |
| 7.2 | **`Matcher`.** Normalizes selectors to `ep:*` or `sym:*` IDs, matches them against impacted entry points and symbols, and records `matched_by` together with the evidence strength of the matching path. |
| 7.3 | **`QuestionBuilder`.** For each uncovered entry point, it produces a template question with evidence. For example: "Change in `DefaultGreeter::greet()` (head 4a7d…, Model/DefaultGreeter.php:14) reaches `cron acme_checkout_reminder` through 4 hops (inferred). No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?" |
| 7.4 | **`TestLinker`.** Links a test only when a supported relationship exists:<br>• it is declared in `tests:`, or<br>• a test class under the module's `Test/` dir statically references an impacted symbol (`proven`).<br>No name-similarity guesses. |
| 7.5 | **Freeze `qa-impact-result.v1.json`.** Top-level keys: `schema_version, tool, input, status, coverage, changes, changed_symbols, entry_points, scenarios, uncovered_entry_points, unresolved, questions, run`.<br>Each finding has a stable `id` derived from canonical content, such as `ep:rest:GET:/V1/acme/greeting` or `scn:ACME-GREET-001`. |
| 7.6 | **Full `MarkdownRenderer`** (input is the JSON only), plus `report:render <json>`. Stable ordering:<br>• scenarios by priority, then strength, then ID<br>• uncovered entry points by strength, then ID<br>• unresolved by path, then line |
| 7.7 | **Parity test.** The set of finding IDs embedded in Markdown (as `<a id="…">` anchors) equals the set of JSON finding IDs. |

**Same analyzer, two catalogs (fixture change: `DefaultGreeter::greet` body)**

| | Empty catalog | Team catalog above |
|---|---|---|
| `scenarios` | `[]` | `ACME-GREET-001` (priority high, strength inferred, tests 1) |
| `uncovered_entry_points` | 3 entry points, each with a question | 2 (REST is covered) |
| `status` | `complete` | `complete` |

**Representative Markdown** (partial run, with a parse error injected in another file):
```markdown
# QA Impact — 9e1c2ab..4a7d01f (merge request !42)
**Status: PARTIAL** — 1 changed file could not be analysed (see Coverage).

## Scenarios to run (1)
| Scenario | Business priority | Evidence | Reached via |
|---|---|---|---|
| <a id="scn:ACME-GREET-001"></a>ACME-GREET-001 Greeting API returns the configured greeting | high | inferred | REST GET /V1/acme/greeting |

Steps: 1. Call GET /V1/acme/greeting as guest
Expected: HTTP 200 with greeting text from config — source: spec SPEC-12
Linked tests: Acme\Greeting\Test\Unit\Model\DefaultGreeterTest (proven reference)
Why: DefaultGreeter::greet() changed (Model/DefaultGreeter.php:14) ← preference webapi_rest (etc/di.xml:4) ← route (etc/webapi.xml:9)

## Entry points without a scenario (2)
- <a id="ep:rest:POST:/V1/acme/cart/items"></a>REST `POST /V1/acme/cart/items` — inferred, 3 hops
  **Question for QA:** DefaultGreeter::greet() changed and is reached via Adder::add (Adder.php:31). Which scenario should verify this, and what is the approved expected outcome?
- <a id="ep:cron:acme_checkout_reminder"></a>cron `acme_checkout_reminder` — inferred, 4 hops
  **Question for QA:** Which scenario should verify this, and what is the approved expected outcome?

## Coverage
Changed files 4 · analysed 3 · failed 1 (`app/code/Acme/Cart/Model/Broken.php` @4a7d01f:12 parse_error) · unresolved references on traced paths 1
```

**Negative test.** A catalog with a duplicated ID or a missing `source` makes `scenarios:validate` and `analyze` exit **2** with `qa-scenarios.yml:<line>`.

**Definition of done.**
- The empty and team catalog fixtures pass.
- The parity test passes.
- All emitted JSON validates against the v1 schema.
- Two runs produce byte-identical JSON under `SOURCE_DATE_EPOCH`.

> **Milestone M3: first QA checklist.** The QA lead receives the Markdown checklist for one real internal MR, with a pilot catalog of 5–10 scenarios.
