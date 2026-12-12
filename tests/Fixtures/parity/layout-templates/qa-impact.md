# QA Impact — 156898f..a44e6e8 (explicit)

**Status: PARTIAL** · 0 scenario(s) to run · 4 entry point(s) without a scenario · 4 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> **Partial result.** Something the analysis needed could not be read or followed, so entry points may be missing:
> - `untraced_view_file` Changed view file reaches no entry point: no layout file, block class or other template the index knows renders this template. Find the pages or admin screens that show it and test them by hand. (`app/code/Acme/Menu/view/frontend/templates/unused.phtml`)

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (4)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### page layout (4)

- <a id="q:ep:layout:frontend:catalog_product_view"></a>page layout `frontend catalog_product_view` — inferred, 3 hop(s) · [evidence](#ep:layout:frontend:catalog_product_view)
  `app/code/Acme/Menu/view/base/templates/price.phtml` changed (file changed, `app/code/Acme/Menu/view/base/templates/price.phtml:2`) and page layout `frontend catalog_product_view` reaches it in 3 hop(s), inferred evidence.
- <a id="q:ep:layout:frontend:customer_account"></a>page layout `frontend customer_account` — inferred, 3 hop(s) · [evidence](#ep:layout:frontend:customer_account)
  `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml` changed (file changed, `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml:2`) and page layout `frontend customer_account` reaches it in 3 hop(s), inferred evidence.
- <a id="q:ep:layout:frontend:customer_account_index"></a>page layout `frontend customer_account_index` — inferred, 4 hop(s) · [evidence](#ep:layout:frontend:customer_account_index)
  `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml` changed (file changed, `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml:2`) and page layout `frontend customer_account_index` reaches it in 4 hop(s), inferred evidence.
- <a id="q:ep:layout:frontend:default"></a>page layout `frontend default (every page)` — inferred, 3 hop(s) · [evidence](#ep:layout:frontend:default)
  `app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml` changed (file changed, `app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml:2`) and page layout `frontend default (every page)` reaches it in 3 hop(s), inferred evidence.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (4)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:layout:frontend:catalog_product_view"></a>page layout <code>frontend catalog_product_view</code> · inferred · 3 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle catalog_product_view` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:1` (pages with layout handle catalog_product_view)
2. `layout handle catalog_product_view` → `app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:1` (module Acme_Menu layout file of handle catalog_product_view)
3. `app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml` → `app/code/Acme/Menu/view/base/templates/price.phtml` — template [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/catalog_product_view.xml:8` (template argument of block "product.price" Acme_Menu::price.phtml)

</details>

<details><summary><a id="ep:layout:frontend:customer_account"></a>page layout <code>frontend customer_account</code> · inferred · 3 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle customer_account` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (pages with layout handle customer_account)
2. `layout handle customer_account` → `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (module Acme_Menu layout file of handle customer_account)
3. `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` → `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml` — template [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4` (block "account.nav" template Acme_Menu::account/nav.phtml)

</details>

<details><summary><a id="ep:layout:frontend:customer_account_index"></a>page layout <code>frontend customer_account_index</code> · inferred · 4 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle customer_account_index` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/customer_account_index.xml:1` (pages with layout handle customer_account_index)
2. `layout handle customer_account_index` → `layout handle customer_account` — layout update [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account_index.xml:3` (handle customer_account_index includes customer_account)
3. `layout handle customer_account` → `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:1` (module Acme_Menu layout file of handle customer_account)
4. `app/code/Acme/Menu/view/frontend/layout/customer_account.xml` → `app/code/Acme/Menu/view/frontend/templates/account/nav.phtml` — template [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/customer_account.xml:4` (block "account.nav" template Acme_Menu::account/nav.phtml)

</details>

<details><summary><a id="ep:layout:frontend:default"></a>page layout <code>frontend default (every page)</code> · inferred · 3 hop(s) · Acme_Menu</summary>

1. page layout → `layout handle default` — declared [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/default.xml:1` (pages with layout handle default)
2. `layout handle default` → `app/code/Acme/Menu/view/frontend/layout/default.xml` — layout file [frontend], proven — `app/code/Acme/Menu/view/frontend/layout/default.xml:1` (module Acme_Menu layout file of handle default)
3. `app/code/Acme/Menu/view/frontend/layout/default.xml` → `app/design/frontend/Acme/shop/Acme_Menu/templates/menu.phtml` — template [frontend], inferred — `app/code/Acme/Menu/view/frontend/layout/default.xml:4` (block "acme.menu" template Acme_Menu::menu.phtml; theme frontend/Acme/shop overrides it)

</details>

## Affected modules (2)

- **With a reached entry point (1):** Acme_Menu
- **Changed, no entry point reached (1):** frontend/Acme/shop

## Coverage

Changed files 4 (4 module level) · seeds 3 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 4 · linked tests 0
