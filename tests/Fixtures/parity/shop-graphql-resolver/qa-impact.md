# QA Impact — 97d4a2e..a7b76fb (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 1 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### GraphQL (1)

- <a id="q:ep:graphql:Query.acmeGreeting"></a>GraphQL `Query.acmeGreeting` — inferred, 1 hop(s) · [evidence](#ep:graphql:Query.acmeGreeting)
  `Greeting::resolve()` changed (body changed, `app/code/Acme/Greeting/Model/Resolver/Greeting.php:7`) and GraphQL `Query.acmeGreeting` reaches it in 1 hop(s), inferred evidence.

## What changed

### Changed symbols (1)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Greeting\Model\Resolver\Greeting::resolve()"></a>`Acme\Greeting\Model\Resolver\Greeting::resolve()` | `app/code/Acme/Greeting/Model/Resolver/Greeting.php:7` |

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:graphql:Query.acmeGreeting"></a>GraphQL <code>Query.acmeGreeting</code> · inferred · 1 hop(s) · Acme_Greeting</summary>

1. GraphQL → `Greeting::resolve()` — declared [graphql], inferred — `app/code/Acme/Greeting/etc/schema.graphqls:5` (@resolver directive)

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Greeting

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
