# Stage 12: Fewer partial reports (0.1.2)

**Status:** In progress: 0.1.2 is prepared; re-running the partial dashboard reports on the CI server remains  
[← Stage 11](stage-11-dashboard.md) · [Plan overview](README.md) · [Stage 13 →](stage-13-vendor-package-diff.md)

**Objective.** A report is partial only when the tool really can't say which pages to test. On the first dashboard, 5 of 6 production reports were partial, for two causes:
- **A bug.** A deploy that changed only `composer.json` and `composer.lock` (the lock's `content-hash` changes) left every package at the same version, yet the report said "0 package(s) differ" and compared configuration without vendor/.
- **Front-end files weren't traced.** A theme RequireJS mixin, theme and module styles, a UI component's script, and a widget template all ended as `untraced_view_file`.

**Dependencies.** S5 (Magento adapter), S6 (impact analysis), S11 (0.1.1).

**Constraints.**
- **Schema stays 1.1.** No new entry point kind: scripts and styles reach the existing `ep:layout:<area>:<handle>`. Hop kinds are free text, so new ones are additive.
- **Read, never run.** JavaScript and RequireJS configuration are read as data or with patterns; nothing is evaluated.
- **Simple.** No JavaScript parser and no new dependency.

| ID | Task |
|---|---|
| 12.1 | `SourceLister`: a `composer.lock` whose packages all match the installed ones (only the `content-hash` changed, or packages were only added) gives vendor state `indexed`. `skippedPackagesReason()` never reports 0 packages. |
| 12.2 | The index also lists `js`, `html`, `less` and `css` files. `index.vendor: xml-only` keeps vendor `requirejs-config.js`. The index settings hash changes, so the first run after the upgrade rebuilds the index once. |
| 12.3 | Extractors: `magento-requirejs-config` (`map`, `paths`, `config.mixins`, `deps`), `magento-frontend-component` (`x-magento-init`, `data-mage-init`, inline `require`), `magento-js-module` (project scripts: dependencies, `component`, `template`), `magento-widget` (`etc/widget.xml` templates), and `magento-layout@3` (jsLayout `component`/`template` items, `<head>` assets). `JsLiteral` reads object literals for the first two. |
| 12.4 | `RequireJsResolver` (map, paths, module files, theme overrides, `lib/web`), `FrontendDerivation` (edges `js_component`, `requirejs_mixin`, `requirejs_deps`, `requirejs_config`, `js_dependency`, `ko_template`, `page_asset`, `theme_style`) and `WidgetDerivation` (`widget_template`). |
| 12.5 | Clearer `untraced_view_file` messages: the widget a template or script belongs to, a script nothing loads, a Knockout template nothing uses, e-mail styles. Changed scripts stay `module_level` in "What changed"; `requirejs-config.js` is `configuration`. |
| 12.6 | Docs: the [support matrix](../support-matrix.md), the schema's hop kind description, the CHANGELOG, and the backlog's `widget` entry point kind for 0.2. |

**Tests.**
- `tests/Unit/Magento/FrontendExtractorsTest.php`: RequireJS configuration (comments, trailing commas, fallback paths, disabled mixins, `require.config`, an unreadable file), template components (PHP inside JSON, HTML entities, PHP-only attributes), project scripts, layout jsLayout and head assets, widget templates.
- `tests/Integration/Impact/FrontendTracingTest.php`: a theme mixin of an aliased component loaded by `x-magento-init` reaches every page; theme and module styles reach every page, e-mail styles are named; a jsLayout component's dependency and Knockout template reach checkout; a widget template and its script name the widget, then reach the page once layout XML places the widget; a changed `requirejs-config.js` reaches every page, an unreadable one is a `parse_error`.
- `tests/Integration/Index/IndexBuilderTest.php` and `tests/Integration/Impact/ImpactPrecisionTest.php`: a lock that changed only its `content-hash`; a newly installed package's entry points and plugins.
- Mutations: switching off the `map` resolution or the mixin edge fails the tests.

**Validation on real code** (2026-12-09, the local checkouts; the production ranges are on the CI server):
- A theme `menu-mixin.js` change: before, `untraced_view_file` and no entry point. After: `ep:layout:frontend:default` through `default.xml` → `init.phtml` → `x-magento-init` alias → the vendor `menu.js` → the theme mixin.
- A theme override of `Magento_CatalogWidget::product/widget/content/grid.phtml`: linked to widget "Catalog Products List" (`products_list`). A theme LESS partial: every page of its theme.
- Derived on a 482-module project: 1311 `js_component`, 584 `js_dependency`, 89 `requirejs_mixin`, 85 `ko_template`, 111 `page_asset`, 732 `theme_style`, 27 `widget_template` edges, in 2.1 s.
- Cold index of a 56,000-file project, same range and machine: 131.8 s before, 140.5 s after (+6.6%); peak memory unchanged at about 265 MB.

**Done when.**
- `make check-all` passes on PHP 8.3-8.6.
- On the CI server, the five partial dashboard reports re-run as: the three `composer.lock` reports complete, the menu mixin complete, the widget grid partial with only the widget message.
- 0.1.2 is tagged.
