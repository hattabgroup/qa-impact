# QA Impact — ac0a18d..6b59ccb (explicit)

**Status: PARTIAL** · 0 scenario(s) to run · 0 entry point(s) without a scenario · 0 entry point(s) reached · 0 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> **Partial result.** Something the analysis needed could not be read or followed, so entry points may be missing:
> - `untraced_view_file` Changed view file reaches no entry point: it is the template of widget "Acme Products List" (acme_products_list, app/code/Acme/Products/etc/widget.xml); theme frontend/Acme/shop overrides it. Editors place widgets in CMS pages, CMS blocks or widget instances, which are in the database. Test the pages that show this widget. (`app/design/frontend/Acme/shop/Acme_Products/templates/product/widget/grid.phtml`)
> - `untraced_view_file` Changed view file reaches no entry point: it is loaded by the template of widget "Acme Products List" (acme_products_list, app/code/Acme/Products/etc/widget.xml); theme frontend/Acme/shop overrides it. Editors place widgets in CMS pages, CMS blocks or widget instances, which are in the database. Test the pages that show this widget. (`app/design/frontend/Acme/shop/Acme_Products/web/js/product-grid.js`)

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (0)

Every reached entry point is covered by a scenario above.

## What changed

### Changed symbols (0)

No PHP symbol changed.

## Evidence: entry points reached (0)

No entry point is reached by this change.

## Affected modules (2)

- **Changed, no entry point reached (1):** frontend/Acme/shop
- **Passed through by a trace only (1):** Acme_Products

## Coverage

Changed files 2 (2 module level) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 0 · linked tests 0
