# QA Impact — ac0a18d..b78fb46 (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 1 entry point(s) without a scenario · 1 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (1)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (1)

- <a id="q:ep:layout:frontend:default"></a>page layout `frontend default (every page)` — inferred, 5 hop(s) · [evidence](#ep:layout:frontend:default)
  `app/design/frontend/Acme/shop/Acme_Menu/web/js/menu-mixin.js` changed (file changed, `app/design/frontend/Acme/shop/Acme_Menu/web/js/menu-mixin.js:2`) and page layout `frontend default (every page)` reaches it in 5 hop(s), inferred evidence.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (1)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:default"></a>page layout <code>frontend default (every page)</code> · inferred · 5 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle default` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/default.xml:1` (pages with layout handle default)
2. `layout handle default` → `app/code/Acme/Menu/view/frontend/layout/default.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/default.xml:1` (module Acme_Menu layout file of handle default)
3. `app/code/Acme/Menu/view/frontend/layout/default.xml` → `app/code/Acme/Menu/view/frontend/templates/init.phtml` — template [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/default.xml:4` (block "acme.menu.init" template Acme_Menu::init.phtml)
4. `app/code/Acme/Menu/view/frontend/templates/init.phtml` → `app/code/Acme/Menu/view/frontend/web/js/menu.js` — js component [frontend], inferred — `app/code/Acme/Menu/view/frontend/templates/init.phtml:3` (template x-magento-init acmeMenu; map acmeMenu → Acme_Menu/js/menu (app/code/Acme/Menu/view/frontend/requirejs-config.js:4))
5. `app/code/Acme/Menu/view/frontend/web/js/menu.js` → `app/design/frontend/Acme/shop/Acme_Menu/web/js/menu-mixin.js` — requirejs mixin [frontend], inferred — `app/design/frontend/Acme/shop/requirejs-config.js:5` (Acme_Menu/js/menu-mixin is a mixin of Acme_Menu/js/menu (app/design/frontend/Acme/shop/requirejs-config.js:5); theme frontend/Acme/shop file)

</details>

## Affected modules (2)

- **With a reached entry point (1):** Acme_Menu
- **Changed, no entry point reached (1):** frontend/Acme/shop

## Coverage

Changed files 1 (1 module level) · seeds 1 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 1 · linked tests 0
