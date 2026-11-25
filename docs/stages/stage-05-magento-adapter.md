# Stage 5: Magento adapter

**Status:** Done (2026-11-25)  
[← Stage 4](stage-04-dependency-index.md) · [Plan overview](README.md) · [Stage 6 →](stage-06-impact-analysis.md)

**Objective.** Discover enabled modules and source roots, and contribute DI, plugin, area and REST relationships to the shared index. Publish an honest support matrix.

**Dependencies.** S4.

**Owner.** Eng B (Magento). **Estimate:** 8–12 days.

**Requirement.** The PHP extensions `dom` and `pdo_sqlite`. They are present in the Docker images. On the development host, install `php8.3-xml` and `php8.3-sqlite3`.

**What is supported, and how gaps are reported:** see [docs/support-matrix.md](../support-matrix.md).

## How the adapter plugs into the index

The adapter contract is `src/Adapter/FrameworkAdapter.php`. Adapters contribute in two steps. Both are cached by content, like the PHP facts of Stage 4.

```php
interface FrameworkAdapter {
    public function id(): string;                     // "magento"
    public function version(): string;                // bump → derived facts are recomputed
    public function fileExtractors(): array;          // per-file, content-keyed
    public function environmentFiles(): array;        // e.g. app/etc/config.php when git-ignored
    public function derive(SnapshotView $view): DerivedFacts;   // multi-file facts, once per snapshot content
}
```

1. **Per-file extractors** record raw declarations (`config_fact` table) with the file's area and line. They never merge anything.
   - Keying: a file can have several extractors, and the fact key covers all of them. For example, `registration.php` is extracted by `php@2+magento-registration@1`.
   - Reuse: unchanged files are never re-read.

   | Extractor | File | Records |
   |---|---|---|
   | `magento-registration@1` | `registration.php` | component type, name, root (`__DIR__`, `__DIR__ . '/src'`) |
   | `magento-config@1` | `app/etc/config.php` | module list in order, enabled flag |
   | `magento-module@1` | `etc/module.xml` | `<sequence>` |
   | `magento-di@1` | `etc/di.xml`, `etc/<area>/di.xml` | preferences, plugins (merged attribute by attribute later), virtual types, object arguments |
   | `magento-webapi@1` | `etc/webapi.xml` | routes → service method, ACL resources |
   | `magento-events@1` | `etc/events.xml`, `etc/<area>/events.xml` | observers (event names lowercased) |
   | `magento-crontab@1` | `etc/crontab.xml` | jobs, group, schedule |
   | `magento-routes@1` | `etc/<area>/routes.xml` | router, route id, frontName, modules |
   | `magento-queue-consumer@1` | `etc/queue_consumer.xml` | consumers and handlers |
   | `magento-graphqls@1` | `etc/schema.graphqls` | `Type.field` with `@resolver(class:)` |

   XML is parsed with `LIBXML_NONET`, and entities are never expanded. A malformed file becomes a `parse_error` for that file only.

2. **`derive()`** runs at the end of a build, before the snapshot is marked complete.
   - Its facts set is keyed by `(adapter version, settings hash, snapshot content hash)`, so a commit with an identical tree reuses it.
   - Derived edges carry their own evidence path, because they come from many files. `IndexReader` returns per-file and derived edges together, so `index:callers` sees both.

## Derivation

| Step | Class | Output |
|---|---|---|
| Module discovery | `Derivation/ModuleDiscovery`, `ModuleMap` | `module` rows (modules, themes, libraries, language packs, setup), status, load order, owned root |
| DI merge | `Derivation/DiDerivation`, `Declaration`, `AreaCompressor` | `di_preference`, `virtual_type`, `plugin` edges per area |
| Events | `Derivation/EventDerivation` | `observer` edges `event:<name> → Observer::execute()` |
| Entry points | `Derivation/EntryPointDerivation` | `entry_point` rows (`rest`, `soap`, `http`, `graphql`, `cron`, `consumer`) |
| Generated classes | `Derivation/GeneratedClassMapper` | `generated` edges (Factory, Proxy, Interceptor) |

**Merge rules**
- **Order.** Declarations merge in module load order, then by file, then by line. `app/etc/di.xml` (primary configuration) comes first.
- **Areas.** The effective configuration of an area is the global configuration with that area's own files merged on top. Global alone is the `global` area.
- **Module scope.** Only files at `<module root>/etc/…` of **enabled** modules count. A disabled module contributes nothing: no preference, plugin, route or entry point. Its PHP stays indexed.
- **Storage.** A fact effective in all seven areas is stored once, with area `*`. Otherwise there is one row per area where it is effective.
- **Plugins.**
  - Plugins merge attribute by attribute.
  - An edge `Type::method() → Plugin::aroundMethod()` reads "calling the method runs the plugin", the same direction as a call.
  - Magento applies a type's plugins to its subtypes, so every subtype that declares the method gets an `inferred` edge too.
  - Methods inherited from a parent plugin class point at the declaring class.
- **Virtual types** are followed (up to 10 hops) when resolving plugin, observer, cron, consumer and resolver classes.

**PHP extractor changes (`php@2`)**
- `->dispatch('literal')` becomes a `dispatch` edge to `event:<name>`, inferred.
- A computed event name on an event manager becomes `unresolved(dynamic_event_name)`.
- Symbols carry `flags` (abstract, final, static, visibility), which are used to skip abstract controllers and private plugin methods.

## Schema v2

The schema is [src/Index/schema/002_adapters.sql](../../src/Index/schema/002_adapters.sql). New tables:
- `config_fact`
- `module`
- `issue`

Existing tables changed as follows:
- `entry_point` is now filled (target display, strength, via, module, path).
- `edge` gains `path` (for derived edges), and its default area becomes `*`.
- `symbol` gains `flags`.
- `snapshot_file.source` accepts `disk`.

Version 1 indexes are discarded on upgrade (only the vendor stat cache is kept), because every PHP fact set had to be re-extracted for `php@2` anyway.

## Commands

```
qa-impact magento:modules      [--rev] [--status=enabled|disabled|unlisted|missing] [--owner=<path>] [--format]
qa-impact magento:bindings     <Class|Interface> [--rev] [--area=<area>] [--format]
qa-impact magento:entry-points [--rev] [--kind=rest|soap|http|graphql|cron|consumer] [--module=<Name>] [--format]
qa-impact index:issues         [--rev] [--code=<code>] [--format]
```

`magento:bindings` is the plan's `index:query bindings`. `index:build` gains a summary line, and `index:callers` shows the area of area-specific edges.

## Runnable at end

The fixture is [AcmeGreetingFixture](../../tests/Support/AcmeGreetingFixture.php), a neutral Magento-shaped repository:
- `Acme_Greeting`
- `Acme_GreetingFriendly`, which declares a frontend-only preference
- `Acme_Legacy`, which is disabled
- `Acme_Audit`, a Composer package in vendor
- a theme

```
$ bin/qa-impact index:build --repo=<fixture> --rev=v1
Snapshot 1 of v1 (…) complete: 40 files, 38 PHP (38 parsed, 0 reused), 56 symbols, 55 edges, 3 unresolved, vendor: tracked, 0.05 s
magento: 4 modules (1 disabled, 3 enabled), 1 theme; relations: 7 di_preference, 1 generated, 1 observer, 26 plugin, 1 virtual_type;
         entry points: 1 consumer, 1 cron, 1 graphql, 3 http, 1 rest, 1 soap; 0 issue(s) (derived in 0.01 s)

$ bin/qa-impact magento:bindings 'Acme\Greeting\Api\GreeterInterface' --repo=<fixture> --rev=v1
Preference per area:
  global       → Acme\Greeting\Model\DefaultGreeter  app/code/Acme/Greeting/etc/di.xml:4
  frontend     → Acme\GreetingFriendly\Model\FriendlyGreeter  app/code/Acme/GreetingFriendly/etc/frontend/di.xml:4
  adminhtml    → Acme\Greeting\Model\DefaultGreeter  app/code/Acme/Greeting/etc/di.xml:4  (inherited from global configuration)
  webapi_rest  → Acme\Greeting\Model\DefaultGreeter  app/code/Acme/Greeting/etc/di.xml:4  (inherited from global configuration)
  …
Plugins on this type:
  Acme\Greeting\Plugin\LoggingPlugin  (acme_logging)  [global, frontend, webapi_rest, webapi_soap, graphql, crontab]  app/code/Acme/Greeting/etc/di.xml:6
Entry points targeting it:
  ep:rest:GET:/V1/acme/greeting → Acme\Greeting\Api\GreeterInterface::greet()  app/code/Acme/Greeting/etc/webapi.xml:4
```

`adminhtml` is absent from the plugin's areas because the fixture disables the plugin there.

## Tests and negative tests

| Case | Result |
|---|---|
| Area override: global, frontend, adminhtml and webapi_rest (plus webapi_soap, graphql, crontab) | Each area has its effective preference and declaration line; inherited areas are marked |
| Plugin `disabled="true"` in adminhtml | Effective in the other six areas only, with proven edges on the interface and inferred edges on both implementations |
| **Disabled module** (`=> 0`) | No preference, route or entry point. Enabling it makes its later-loaded global preference win (module order). |
| Unlisted module; `config.php` deleted | `unlisted` and still effective; without `config.php`, all modules are enabled, ordered by `module.xml` sequence |
| `config.php` git-ignored | Read from disk (`source: disk`); a different file on disk gives a new snapshot |
| Incremental equals clean rebuild after configuration edits (file deleted, area override added, plugin re-enabled with another sortOrder) | Canonical dumps identical, including derived facts |
| Malformed `di.xml` | `parse_error` for that file, everything else indexed |
| Plugin on a virtual type, plugin without type | Issues `plugin_on_virtual_type` and `plugin_without_type` with path:line, no edges |
| Plugin method inherited from a parent plugin class | Edge to the parent's method |
| Entry points | All six kinds, with an abstract controller skipped, `Controller/Message/Bulk/Send` routed as `message_bulk/send`, and no Adminhtml controllers on the frontend route |
| Events, generated factory | `dispatch` → `event:` → observer; `dynamic_event_name` unresolved; `XFactory::create()` → `X::__construct()` |
| Same tree, new commit | The derived facts set is shared |
| Extractors (unit) | di, webapi, events, crontab, routes, queue, module.xml, registration variants, config.php, GraphQL scanner, external entities not loaded |

## Definition of done

| Criterion | Evidence |
|---|---|
| Area-override fixture passes for all four areas | `MagentoAdapterTest::testPreferenceIsResolvedPerArea` checks all seven |
| Disabled-module and disabled-plugin tests pass | `testDisabledModuleContributesNothingUntilEnabled`, `testPluginDisabledInAdminhtmlAppliesEverywhereElse` |
| Discovery counts match `bin/magento module:status` | The real project's `config.php` has 500 entries (484 enabled, 16 disabled). The tool reports 476 enabled + 8 missing = 484, and 16 disabled. The 8 missing modules are stale entries absent from disk; 1 unlisted module is installed but not in `config.php`. Re-check against `bin/magento module:status` on an installation (Eng B). |
| `docs/support-matrix.md` published | [support-matrix.md](../support-matrix.md) |
| Quality gates | 132 tests and 555 assertions, green on PHP 8.3.37, 8.4.28 and 8.5.13. PHPStan level 8 is clean. |

## Real-repository check (internal Magento 2.4.7-p4, read-only, Docker PHP 8.3)

| Run | Result |
|---|---|
| `index.vendor: none` | 1,729 files, 5.3 s. 500 modules (35 enabled, 2 disabled, 463 missing because vendor is excluded), 449 `module_not_found` issues. Derivation took 0.40 s. |
| `index.vendor: all`, cold | 51,729 files, 46,104 PHP. 501 modules (476 enabled, 16 disabled, 8 missing, 1 unlisted), 4 themes, 5 libraries, 7 language packs. |
| Relations derived | 1,882 preferences, 16,411 plugin edges, 978 virtual types, 598 observers, 1,288 generated |
| Entry points derived | 424 REST, 369 SOAP, 1,732 HTTP, 312 GraphQL, 88 cron, 19 consumers |
| Derivation time | **2.1 s** |
| Warm rebuild | 4–6 s, 0 parsed |
| Index size | 491 MB |
| `index:verify` with vendor | Equals a clean rebuild: 1,111,874 dump lines, including every derived fact, in 243 s |
| Issues | 12: 8 `module_not_found` (stale), 1 `module_unlisted`, 3 `consumer_handler_unresolved`. Plus 5 parse errors in one vendor file. |

## Bugs found by the real repository, all fixed with regression tests

1. **Derivation took 211 s.**
   - Cause: SQLite joined the per-class symbol lookups from `snapshot_file`, walking all 374k symbols each time (176 ms per lookup, about 1,200 lookups).
   - Fix: `CROSS JOIN` keeps the key-range scan on `symbol` first, which takes 0.1 ms per lookup.
   - Result: derivation now takes 2.1 s.
2. **Plugin methods inherited from a parent class were missed** for 3 plugins, including core `Magento\Weee\Plugin\Checkout\CustomerData\Cart`. The lookup now follows `extends`.
3. **False `duplicate_registration` warning.** `vendor/magento/magento2-base/` holds copies of root files (`setup/`, `app/etc/di.xml`). It is now excluded by default.

## Deviations from the original plan

- **Plugin edge direction.** Edges are `Type::method() → Plugin::aroundMethod()` ("calling it runs the plugin"), consistent with call edges, so a reverse traversal from a changed plugin reaches the callers of the intercepted method. The plan wrote the reverse arrow.
- **Class-level edges.** Preferences and virtual types are class-level edges; Stage 6 lifts them to methods. Plugins have both a class-level binding and method-level edges.
- **`config.php` from disk.** It is read from the working tree when the project git-ignores it, as the internal project does. Open decision D14 covers CI.
- **Unlisted modules** are treated as enabled and reported.
- **Extra commands:** `magento:modules`, `magento:entry-points` and `index:issues`, plus `magento:bindings` for the planned query.
- **New default exclusions:** `vendor/magento/magento2-base/` and `vendor/magento/magento2-ee-base/`.
- **Generated classes:** extension attributes (`*ExtensionInterface`) are not mapped, because that needs `extension_attributes.xml`. Factory, Proxy and Interceptor are mapped.
- **Licensing:** no Magento code or XSD is copied. Magector is not a dependency (offline, deterministic core). Its license was not checked, because no integration is planned.

## Files

```
src/Adapter/{FrameworkAdapter,AdapterRegistry}.php
src/Adapter/Magento/{MagentoAdapter,Area}.php
src/Adapter/Magento/Extractor/{XmlConfigExtractor,DiXmlExtractor,WebapiXmlExtractor,EventsXmlExtractor,
    CrontabXmlExtractor,RoutesXmlExtractor,QueueConsumerXmlExtractor,ModuleXmlExtractor,
    RegistrationExtractor,ModuleConfigExtractor,GraphqlSchemaExtractor}.php
src/Adapter/Magento/Derivation/{ModuleDiscovery,ModuleMap,Declaration,AreaCompressor,DiDerivation,
    EventDerivation,EntryPointDerivation,GeneratedClassMapper}.php
src/Index/Extraction/{FileExtractor,FileFacts,ConfigFact,PhpExtractor}.php
src/Index/Derived/{DerivedFacts,DerivedEdge,EntryPoint,Component,Issue}.php
src/Index/{SnapshotView,AdapterSummary}.php, schema/002_adapters.sql
src/Cli/Command/{SnapshotCommand,MagentoModulesCommand,MagentoBindingsCommand,MagentoEntryPointsCommand,IndexIssuesCommand}.php
tests/Support/AcmeGreetingFixture.php
tests/Integration/Magento/MagentoAdapterTest.php, tests/Integration/Cli/MagentoCommandsTest.php
tests/Unit/Magento/{XmlConfigExtractorsTest,PhpConfigExtractorsTest}.php
docs/support-matrix.md
```

## Notes for Stage 6

- **Seeds from configuration changes.** Diff the base and head snapshots' derived edges and entry points: a preference added, removed or retargeted, a plugin enabled or disabled, a route changed. Keys are stable; `(kind, src_key, dst_key, area)` identifies a relationship.
- **Method lifting.** A changed `C::m()` reaches `I::m()` through `di_preference I → C` (class level) and `implements`. Changed plugin methods reach intercepted methods through `plugin` edges, then their callers.
- **Areas.** Area `*` is compatible with every area. A path through an area-specific edge is limited to that area, which is what keeps the frontend controller out of the `DefaultGreeter` result in the Stage 6 fixture.
- **Module-level files.** Use `ModuleMap::ownerOf()` (built from `IndexReader::components()`) for non-PHP files, and report paths with no owner as `unowned_path`.
