# QA Impact — ac0a18d..0162168 (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (1)

- <a id="q:ep:layout:frontend:checkout_index_index"></a>page layout `frontend checkout_index_index` — inferred, 3 hop(s) · [evidence](#ep:layout:frontend:checkout_index_index)
  `app/code/Acme/Menu/view/frontend/web/template/summary.html` changed (file changed, `app/code/Acme/Menu/view/frontend/web/template/summary.html:1`) and page layout `frontend checkout_index_index` reaches it in 3 hop(s), inferred evidence. 1 other change(s) reach it too.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:checkout_index_index"></a>page layout <code>frontend checkout_index_index</code> · inferred · 3 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle checkout_index_index` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml:1` (pages with layout handle checkout_index_index)
2. `layout handle checkout_index_index` → `app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml:1` (module Acme_Menu layout file of handle checkout_index_index)
3. `app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml` → `app/code/Acme/Menu/view/frontend/web/template/summary.html` — ko template [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/checkout_index_index.xml:11` (layout Knockout template Acme_Menu/summary)

Also reached from 1 other change(s): `app/code/Acme/Menu/view/frontend/web/js/model/totals.js (file changed)`.

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Menu

## Coverage

Changed files 2 (2 module level) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
