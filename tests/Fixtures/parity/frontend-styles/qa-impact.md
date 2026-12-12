# QA Impact — ac0a18d..32724bd (explicit)

**Status: PARTIAL** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> **Partial result.** Something the analysis needed could not be read or followed, so entry points may be missing:
> - `untraced_view_file` Changed view file reaches no entry point: e-mail styles are compiled into transactional e-mails, not pages. Send the e-mails that use them. Find the pages or admin screens that show it and test them by hand. (`app/design/frontend/Acme/shop/web/css/source/_email-extend.less`)

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (1)

- <a id="q:ep:layout:frontend:default"></a>page layout `frontend default (every page)` — inferred, 2 hop(s) · [evidence](#ep:layout:frontend:default)
  `app/code/Acme/Menu/view/frontend/web/css/source/_module.less` changed (file changed, `app/code/Acme/Menu/view/frontend/web/css/source/_module.less:1`) and page layout `frontend default (every page)` reaches it in 2 hop(s), inferred evidence. 1 other change(s) reach it too.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:default"></a>page layout <code>frontend default (every page)</code> · inferred · 2 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle default` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/default.xml:1` (pages with layout handle default)
2. `layout handle default` → `app/code/Acme/Menu/view/frontend/web/css/source/_module.less` — theme style [frontend], inferred — `app/code/Acme/Menu/view/frontend/web/css/source/_module.less:1` (module styles compiled into styles-m.css/styles-l.css of every frontend theme, which every page loads)

Also reached from 1 other change(s): `app/design/frontend/Acme/shop/web/css/source/_extend.less (file changed)`.

</details>

## Affected modules (2)

- **With a reached entry point (1):** Acme_Menu
- **Changed, no entry point reached (1):** frontend/Acme/shop

## Coverage

Changed files 3 (3 module level) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
