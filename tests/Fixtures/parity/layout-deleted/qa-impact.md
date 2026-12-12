# QA Impact — 156898f..df81849 (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (1)

- <a id="q:ep:layout:frontend:cms_index_index"></a>page layout `frontend cms_index_index` — inferred, 1 hop(s) · [evidence](#ep:layout:frontend:cms_index_index)
  The definition of page layout `frontend cms_index_index` changed (removed, `app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:4`).

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:cms_index_index"></a>page layout <code>frontend cms_index_index</code> · inferred · 1 hop(s) · Acme_Menu</summary>

1. page layout → `Banner` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml:4` (module Acme_Menu block "home.banner" in cms_index_index)

Also reached from 1 other change(s): `app/code/Acme/Menu/view/frontend/layout/cms_index_index.xml (file removed)`.

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Menu

## Coverage

Changed files 1 (1 configuration) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
