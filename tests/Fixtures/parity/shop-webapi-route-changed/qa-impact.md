# QA Impact — 97d4a2e..1398baf (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 2 entry point(s) without a scenario · 2 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (2)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### REST (2)

- <a id="q:ep:rest:POST:/V1/acme/cart/items"></a>REST `POST /V1/acme/cart/items` — proven, 1 hop(s) · [evidence](#ep:rest:POST:/V1/acme/cart/items)
  The definition of REST `POST /V1/acme/cart/items` changed (removed, `app/code/Acme/Cart/etc/webapi.xml:3`).
- <a id="q:ep:rest:POST:/V1/acme/cart/lines"></a>REST `POST /V1/acme/cart/lines` — proven, 1 hop(s) · [evidence](#ep:rest:POST:/V1/acme/cart/lines)
  The definition of REST `POST /V1/acme/cart/lines` changed (added, `app/code/Acme/Cart/etc/webapi.xml:3`).

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (2)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:rest:POST:/V1/acme/cart/items"></a>REST <code>POST /V1/acme/cart/items</code> · proven · 1 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`

</details>

<details><summary><a id="ep:rest:POST:/V1/acme/cart/lines"></a>REST <code>POST /V1/acme/cart/lines</code> · proven · 1 hop(s) · Acme_Cart</summary>

1. REST → `CartItemManagementInterface::add()` — declared [webapi_rest], proven — `app/code/Acme/Cart/etc/webapi.xml:3`

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Cart

## Coverage

Changed files 1 (1 configuration) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base tracked, head tracked

Catalog scenarios 0 · matched 0 · entry points without a scenario 2 · linked tests 0
