# QA Impact — 156898f..b99f81d (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 2 entry point(s) without a scenario · 2 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (2)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (2)

- <a id="q:ep:layout:frontend:customer_account"></a>page layout `frontend customer_account` — inferred, 2 hop(s) · [evidence](#ep:layout:frontend:customer_account)
  `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` changed (file changed, `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4`) and page layout `frontend customer_account` reaches it in 2 hop(s), inferred evidence.
- <a id="q:ep:layout:frontend:customer_account_index"></a>page layout `frontend customer_account_index` — inferred, 3 hop(s) · [evidence](#ep:layout:frontend:customer_account_index)
  `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` changed (file changed, `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4`) and page layout `frontend customer_account_index` reaches it in 3 hop(s), inferred evidence.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (2)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:customer_account"></a>page layout <code>frontend customer_account</code> · inferred · 2 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle customer_account` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (pages with layout handle customer_account)
2. `layout handle customer_account` → `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (module Acme_Menu layout file of handle customer_account)

</details>

<details><summary><a id="ep:layout:frontend:customer_account_index"></a>page layout <code>frontend customer_account_index</code> · inferred · 3 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle customer_account_index` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/customer_account_index.xml:1` (pages with layout handle customer_account_index)
2. `layout handle customer_account_index` → `layout handle customer_account` — layout update [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account_index.xml:3` (handle customer_account_index includes customer_account)
3. `layout handle customer_account` → `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (module Acme_Menu layout file of handle customer_account)

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Menu

## Coverage

Changed files 1 (1 configuration) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 2 · linked tests 0
