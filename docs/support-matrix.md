# Support matrix

What QA Impact understands about a code base, and how it reports what it does not. The rule is **never drop something silently**. A relationship the tool cannot resolve is either recorded with a reason and a location, or listed as unsupported below.

Evidence strengths:
- `proven`: an exact static fact, such as a fully qualified call or an XML binding.
- `inferred`: resolved through a declared type, a naming convention, an area merge or the class hierarchy.
- `module`: the file is only associated with the module that owns it.

## Tool runtime

| Item | Status |
|---|---|
| PHP 8.3, 8.4, 8.5, 8.6 | Tested in CI (`make check-all`) |
| PHP syntax understood | Up to PHP 8.6 (nikic/php-parser 5.10). PHP 8.6's partial function application, `f(?, 1)`, counts as a call to `f`. |
| Extensions | `dom`, `libxml`, `pdo_sqlite`; `phar` for `--debug-bundle`. `mbstring` isn't needed: the tool uses `symfony/polyfill-mbstring` (the `php:8.6` Docker images no longer include it). |

The tool's runtime PHP does not depend on the target project's PHP version, because the tool parses code and never executes it. For example, QA Impact on PHP 8.3 analyses a Magento 2.4.9 project that runs on PHP 8.5.

PHP 8.3 is in security-only support until 2027-12-31 (php.net), and stays the tool's lowest supported version until then.

## Target Magento versions

Adobe's [system requirements](https://experienceleague.adobe.com/en/docs/commerce-operations/installation-guide/system-requirements) (last updated 2026-10-13, checked 2026-12-07) list these PHP versions. They are the same for Adobe Commerce on-premises and on cloud, and Magento Open Source follows them:

| Magento | PHP (Adobe) | QA Impact |
|---|---|---|
| 2.4.7, up to 2.4.7-p10 | 8.3, 8.2 | **Validated** on a real 2.4.7-p4 project with `vendor/` indexed: 501 modules found, matching `app/etc/config.php`. |
| 2.4.8, up to 2.4.8-p5 | 8.4, 8.3 | Supported: the same configuration file formats, covered by the fixtures. Not yet validated on a real installation. |
| 2.4.9 | 8.5 | Supported: the same configuration file formats, covered by the fixtures. Not yet validated on a real installation. |
| 2.4.10 (alpha) | 8.5 | Not tested |
| 2.4.6 and older | 8.2, 8.1 and older | Not tested. 2.4.6 is in extended support until 2027-08-30. |

A report from a 2.4.8 or 2.4.9 project, good or bad, helps: see [reporting an inaccurate finding](reporting-inaccurate-findings.md).

## Magento adapter (v0.1)

| Feature | Status | How it is reported |
|---|---|---|
| Module discovery: `app/code`, `app/design`, `app/i18n`, `lib/internal`, `setup/src`, Composer packages in `vendor/` | **Resolved** | `registration.php` is read statically. A file belongs to the component with the longest matching root (`magento:modules --owner=<path>`). |
| Module status and load order | **Resolved** | Read from `app/etc/config.php` at the revision, or from disk when it is git-ignored (see the Notes). Issues are listed under the next three rows. |
| Module registered but absent from `config.php` | Treated as enabled | Status `unlisted`, issue `module_unlisted`. Its place in the order comes from the `module.xml` sequence. |
| Module listed in `config.php` but not registered | Reported | Status `missing`, issue `module_not_found`. The usual cause is that `vendor/` is not indexed. |
| No `config.php` | Every registered module is enabled | Issue `module_config_missing`. Modules are ordered by their `module.xml` sequence. |
| `di.xml` preferences, global and per area | **Resolved** | `di_preference`, `proven`, one effective binding per area. An area that only inherits the global declaration is marked "inherited from global configuration". |
| Plugins: before/around/after, `disabled`, `sortOrder`, per area | **Resolved** | `plugin`, `proven`. Attributes are merged across declarations, so a later `disabled="true"` keeps the earlier type. |
| Plugins declared on an interface or parent class | **Resolved** | Subtypes that declare the method get `plugin` edges, `inferred`. |
| Plugin methods inherited from a parent plugin class | **Resolved** | The edge points at the declaring class's method. |
| Plugins on virtual types | Not applied, because Magento does not apply them | Issue `plugin_on_virtual_type` |
| Plugin without a type after merging | Reported | Issue `plugin_without_type` |
| Plugin class not indexed | Partial | Only the class-level binding is recorded. Issue `plugin_methods_unknown`. |
| Virtual types | Partial | `virtual_type` edge from the name to its base type, followed when resolving cron, observer, plugin and resolver classes. `<argument>` objects are recorded as evidence (`magento:bindings`) and are not traced. |
| `webapi.xml` REST routes | **Resolved** | Entry point `ep:rest:<METHOD>:<url>`, `proven`, targeting the service interface method. The concrete class comes from the `webapi_rest` preference. |
| SOAP | Partial | `ep:soap:<Interface>::<method>`, `inferred`: the same services as REST |
| Observers and events | Partial | `events.xml` per area gives `event:<name> → Observer::execute()`, `proven`. PHP `->dispatch('literal')` gives `dispatch` edges. Computed names such as `$this->_eventPrefix . '_save_after'` become `unresolved(dynamic_event_name)`. |
| Cron jobs | **Resolved** | `ep:cron:<job>`, `proven`, targeting `instance::method` |
| Controllers | Partial | `ep:http:<area>:<frontName>/<controller>/<action>`, `inferred`, from the `routes.xml` frontName plus the `Controller/` class convention. Abstract classes are skipped. URL rewrites and custom routers are not resolved. |
| Queue consumers | Partial | `ep:consumer:<name>` targeting the `handler`, `proven`. Without a handler, `consumerInstance::process()` is used, `inferred`, with issue `consumer_handler_unresolved`. `communication.xml` is not read, and publisher-to-topic links are not resolved. |
| GraphQL | Detected | `schema.graphqls` `@resolver(class:)` gives `ep:graphql:<Type>.<field>` targeting `resolve()`, `inferred`. A pattern scanner is used, not a full GraphQL parser. |
| Generated classes | Partial (convention) | `XFactory::create()` maps to `X::__construct()`, and `X\Proxy::m()` and `X\Interceptor::m()` map to `X::m()`. A call on the factory's product, such as `$this->fooFactory->create()->bar()`, resolves to `Foo::bar()`, `inferred`, with the factory named in the evidence. Edges are `generated`, `inferred`, and apply only when the generated class is not declared in the code base. `generated/` is never read. Extension attributes (`*ExtensionInterface`) are not mapped. |
| Layout XML: blocks and object arguments | Partial | `ep:layout:<area>:<handle>`, `inferred`, targeting each class a layout file creates: `<block class>`, `<referenceBlock class>`, and `<argument xsi:type="object">` (view models). Module files (`view/<area>/layout`, `base` meaning frontend and adminhtml) and theme files (`<theme>/<Vendor_Module>/layout`) count when the module is enabled. Every theme counts, since the theme a store uses is set in the database, and the theme is named in the evidence. `<update handle>` puts a handle's blocks on the including handles too. A di.xml preference for the block class in that area is applied. `remove`, `move`, page layouts (`page_layout/`), and handle-to-URL mapping are not evaluated. |
| Layout files and templates as files | Partial | Every handle with a layout file is a page, `ep:layout:<area>:<handle>`, targeting the pseudo-symbol `layout handle <handle>`. Edges: `layout_file` from the handle to each of its layout files (`proven` for a module file, `inferred` for a theme file), `layout_update` from a handle to each handle it includes, and `template` from a layout file to each template file its blocks render. A template comes from the `template` attribute of `<block>` and `<referenceBlock>`, or from a string argument named `template` (block arguments and `<action method="setTemplate">`). `Vendor_Module::path.phtml` resolves to the module's `view/<area>/templates/` or `view/base/templates/` (`proven`), and to `<theme>/Vendor_Module/templates/` in every theme of the area (`inferred`, a theme override). A relative template uses the module of the block's class. UI components and email templates are not linked. |
| Templates set in PHP | Partial | Read statically from every PHP file that mentions `_template` or `setTemplate` (extractor `magento-php-template`). `protected $_template = '…'` in class C links `C::$_template` to the template file, and the same goes for every subclass that does not declare `$_template` itself, with the template resolved against the subclass's module as Magento does. A layout block of class C, after di.xml preferences, that sets no template of its own (no `template` attribute or argument in the same file) links to `C::$_template` (`block_template`, `inferred`). `->setTemplate('…')` or `$this->_template = '…'` inside C::m() links `C::m()` to the template, so the pages that create C, and the callers of m, reach it. Only string literals are read: constants, variables and `getTemplate()` overrides are not. A template set by another layout file for the same block is not taken into account. |
| Blocks created in templates | Partial | Read statically from every template that mentions `createBlock` (extractor `magento-phtml-block`). `$block->getLayout()->createBlock(C::class)` or `createBlock('C')` links the template to class C (`creates_block`, `inferred`), after a di.xml preference for C in the template's area. Any method or member of exactly C then reaches the pages that render the template, as it does for a class a layout file creates: a template that creates a parent class does not reach a subclass's code. A `->setTemplate('…')` chained on the same `createBlock()` call links the template straight to that template file (`template`). Only a class written as `C::class` or as a string literal is read, and only a `setTemplate()` in the same expression. |
| RequireJS configuration (`requirejs-config.js`) | Partial | Read as data, without running it (extractor `magento-requirejs-config`): `map` aliases, `paths`, `config.mixins` set to `true`, and `deps`. A module's `view/<area>/requirejs-config.js` and a theme's `requirejs-config.js` or `<Vendor_Module>/requirejs-config.js` count when their module or theme is active. The files of an area are merged, as Magento merges them, so a theme's file applies to every theme of its area. A changed `requirejs-config.js` reaches every page of its area (`requirejs_config`, `inferred`). A file with no `var config = {…}` or `require.config({…})` is a `parse_error`. |
| Scripts loaded by templates and layout | Partial | A template's `<script type="text/x-magento-init">` component keys, `data-mage-init` keys, inline `require([...])`, and `component`/`template` values inside them; layout jsLayout `<item name="component">` (extractors `magento-frontend-component`, `magento-layout@3`). Edges `js_component` from the template or layout file to the script. Ids resolve through `map` and `paths` to the enabled module's `view/<area>/web/` or `view/base/web/` (`proven` when no alias is used), to `<theme>/Vendor_Module/web/` in every theme of the area (`inferred`, a theme override), or for an id without a module to a theme's `web/` and `lib/web/`. PHP inside a script is ignored; an attribute written only by PHP is not read. |
| RequireJS mixins | Partial | `requirejs_mixin` from the target script to the mixin, `inferred`: a changed mixin reaches the pages that load its target. `requirejs_deps` links every page of the area to a `deps` script. |
| Project scripts | Partial | Scripts outside `vendor/` under a `web/` folder are read with patterns (extractor `magento-js-module`, not a JavaScript parser): `define([...])`/`require([...])` dependencies, relative ones included (`js_dependency`), `component: '…'` (`js_component`) and `template: '…'` (`ko_template`). Vendor scripts are listed, so they can be resolved, but not read: a theme override of a vendor script that only other vendor scripts load is not traced. `*.min.js` is not read. |
| Knockout templates | Partial | `ko_template` from a layout file (jsLayout `<item name="template">`) or a script to `web/template/<path>.html`. |
| `<head>` assets | Partial | `<css src>`, `<link src>` and `<script src>` of a layout file (not URLs): `page_asset` to the file, and for a `.css` to its `.less` source. |
| Styles (LESS, CSS) | Partial | A theme's `web/css/**` and `<Vendor_Module>/web/css/**`, and an enabled module's `view/<area>/web/css/source/**`, are compiled into the theme's `styles-m.css`/`styles-l.css`, which every page loads: `theme_style` from `layout handle default`, `inferred`, so a changed style reaches every page of the area. Which partial a theme imports is not checked. E-mail styles (`_email*`, `email*`) are compiled into transactional e-mails and are reported partial (`untraced_view_file`) with an e-mail message. |
| Widgets (`etc/widget.xml`) | Partial | `widget_template` from the widget class's `$_template` to each template its `template` parameter offers, theme overrides included. A widget that layout XML creates is traced to that page. Editors place widgets in CMS pages, CMS blocks and widget instances, which are in the database, so a widget template, or a script it loads, that reaches no page stays partial with a message naming the widget. A `widget` entry point kind is planned for 0.2. |
| UI components (`ui_component/*.xml`) | Module-level | The owning component, via `magento:modules --owner`. Not traced to pages, so a changed file makes the result partial (`untraced_view_file`). |
| Dynamic dispatch, magic getters, `call_user_func` | Unresolved | Listed with reason and location (Stage 3). `analyze` lists computed names on traced code under "May also reach", and calls on an unknown receiver type under "Possible callers" (see below). |
| Malformed XML | Reported | A `parse_error` for that file only. Every other file is still indexed. |

**Areas:** `global`, `frontend`, `adminhtml`, `webapi_rest`, `webapi_soap`, `graphql`, `crontab`. A relationship effective in all of them is stored once, with area `*`.

## Impact analysis (`analyze`)

| Feature | Status | How it is reported |
|---|---|---|
| Changed PHP methods, functions, classes and properties | **Resolved** | Removed code is traced in the base revision, added and changed code in the head revision, and changed signatures in both. A changed property affects every method of its class. |
| Changed preferences, plugins, virtual types and observers | **Resolved** | Compared per area between the two revisions, and listed under `config_changes`. Each difference is traced in the areas where it differs. When only one revision has vendor code indexed, both are compared without vendor (`coverage.configuration_compared`). |
| Added, removed or changed entry points | **Resolved** | Reported directly |
| Changed `<argument>` objects in `di.xml` | Not traced | Listed with the note `configuration_not_traced` |
| Interfaces and parent classes | **Resolved** | Followed through `di.xml` preferences per area. A type with no preference is followed through `implements`/`extends`. Inherited methods are followed to subclasses that do not override them, but only for code that runs the change, never for sibling classes. Constructors are not lifted to parent types. |
| `$this->m()` inside a parent class | **Resolved** | Followed only for the subclass that contains the change |
| Observers and GraphQL resolvers | **Resolved** | Reached through their `events.xml` events and `schema.graphqls` fields. They are not lifted to `ObserverInterface::execute()` or `ResolverInterface::resolve()`, whose only callers are Magento's generic dispatchers. |
| Plugins | **Resolved** | Followed through the intercepted methods. The plugin's class-level binding is used only when its methods are unknown. |
| Areas | **Resolved** | A path through an area-specific binding stays in that area. A frontend-only preference does not reach `adminhtml` or REST. |
| Calls on an unknown or union receiver type | Not followed | Listed under "Possible callers" when the method name matches a traced method: a count and three sample sites per name |
| Computed method, class, function or event names on traced code | Not followed | Listed under "May also reach" with their location |
| Blocks and view models created by layout XML | Partial | A trace that runs any method of exactly the class a layout file creates reaches that handle's page (`ep:layout:…`), because the page creates the object and its template may call any public method. A subclass or parent class does not count unless the trace runs its code on that class. |
| Changed layout files and templates | Partial | A changed file the index links to a page is a seed (`origin: file`): a layout file reaches its handle's page and every page whose handle includes it, and a template reaches the pages whose layout files render it. A deleted file is traced in the base revision. A template no layout file renders stays module-level. |
| JS, LESS and other module-level files | Module-level | The owning module is listed as affected |
| Trace limits | `analysis.max_depth` 8, `analysis.max_fanout` 200, and 50,000 states per trace | Hitting any limit gives partial reason `truncated` and lists the stopped traces. Steps within the type hierarchy do not count toward the depth limit. |
| Missing vendor side, parse errors, unreadable `config.php`, unowned code paths | Partial | `partial_reasons`, exit code 3 |
| Changed view files that reach no entry point | Partial | `untraced_view_file`, one per file: a template, layout file, JavaScript, style sheet or UI component of a module's `view/` or of a theme that the trace links to no page. Such a file is shown somewhere, so the report must not read as "nothing to test". The message says why (for example "JavaScript, styles and Knockout templates are not traced to pages", or that the module is disabled). The Markdown report shows 10 per code; `qa-impact.json` has them all. |

## Scenario mapping (Stage 7)

| Feature | Status | How it is reported |
|---|---|---|
| Entry-point selectors (`rest`, `soap`, `http`, `graphql`, `cron`, `consumer`, `entry_point`) with `*` wildcards | **Resolved** | Matched scenarios carry the entry point's evidence strength and hop count. Only these selectors cover an entry point. |
| `symbol` and `event` selectors | **Resolved** | They match any symbol whose code can run the change, with the shortest path's strength |
| `view` selectors | **Resolved** | They match a view file the trace passes through (Laravel: a Blade dot name or Inertia page; any framework: a path), with the shortest path's strength |
| `module` selectors | Module-level | Evidence `module`. A module a trace only passes through does not match. |
| Linked tests | **Resolved** for static references from `Test/` and `tests/` classes, and for declared tests | `references_change` with the reference's strength, or `declared`. No guesses from names. |
| Tests that use only `X::class`, mocks or the object manager | Not linked | Nothing is reported. The index does not record `X::class` as a reference. |
| Catalog errors | **Resolved** | Exit code 2, every error as `file:line` |

## Notes

- **Reading the configuration.** `app/etc/config.php` is read from the revision. When the project git-ignores it, the copy in the working tree is used and recorded with source `disk`. A different file on disk therefore produces a different snapshot. In CI, where no `config.php` exists, every registered module counts as enabled (open decision D14).
- **An older revision than the installed `vendor/`.** When the revision's `composer.lock` differs from the one `vendor/` was installed from, the packages locked at the same version and reference are still indexed. The others are not, and the report names them (`vendor_packages_skipped`, a partial reason). When `composer.lock` changed inside the analysed range, configuration is compared without vendor code, because each side may hold different packages.
- **Code changes inside packages (`vendor.diff_packages`).** For the packages this setting names, the other version is read from the package's Git clone in `vendor/` or from the package archive in the cache, so both sides are indexed and the files that differ are analysed like project files. See [vendor-packages.md](vendor-packages.md).
- **Excluded vendor packages.** `vendor/magento/magento2-base/` and `vendor/magento/magento2-ee-base/` are excluded by default. They hold the sources of files that Magento's installer copies into the project root.
- **Implementation and licensing.** The merge rules are reimplemented from Magento's public documentation. No Magento code or XSD is included (Magento code is OSL-3.0/AFL-3.0). Magector (semantic search over embeddings) is not a dependency, because it conflicts with the deterministic, offline, AI-off core and its license was not confirmed.
