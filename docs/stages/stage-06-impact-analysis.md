# Stage 6: Change impact analysis

**Status:** Done (2026-11-25)  
[← Stage 5](stage-05-magento-adapter.md) · [Plan overview](README.md) · [Stage 7 →](stage-07-qa-scenarios-reports.md)

**Objective.** Trace backwards from changed symbols and changed XML bindings to callers, modules and entry points, with evidence on every hop.

**Dependencies.** S3–S5.

**Owner.** Eng A, with Eng B as reviewer. **Estimate:** 5–8 days.

## Command

```
qa-impact analyze --repo=<path> --base=<rev> --head=<rev>      [--out=<dir>] [--format=markdown|json] [--lock-timeout=<s>]
qa-impact analyze --repo=<path> --mr --target=<rev> [--head=<rev>] …
```

- With `--out`, it writes `<dir>/qa-impact.json` and `<dir>/qa-impact.md` and prints a one-line summary:
  ```
  QA Impact a143b82..97d4a2e: complete, 6 entry point(s), 1 changed symbol(s)
  ```
- Without `--out`, it prints the Markdown report, or the JSON with `--format=json`.
- It builds or reuses the index snapshots of both revisions, so no separate `index:build` is needed. A warm index makes it fast.
- Exit code **3** means the result is partial (see `partial_reasons`). The files are still written.
- Limits come from configuration: `analysis.max_depth` (default 8) and `analysis.max_fanout` (default 200).

No scenario catalog is needed. Scenarios arrive in Stage 7.

## How a change becomes a list of entry points

1. **Seeds** (`SeedBuilder`).
   - **PHP symbols** (from Stage 3). The side traced depends on the change:

     | Change | Traced in |
     |---|---|
     | `removed` | base (who called it before) |
     | `signature_changed` | base and head |
     | `added`, `body_changed`, `class_level` | head |
     | `formatting_only`, moved | listed, not traced |

     A changed property seeds its whole class.
   - **Code moved to another namespace** (0.2.2, `ModuleMoves`). When classes removed at base come back at head under another namespace prefix, at least two of them sharing their last two name segments (`Acme\Looks\Model\Look` → `Vendorco\Looks\Model\Look`), each moved file is translated into the head's namespaces and compared with its counterpart. Unchanged symbols are `moved`. A symbol only at base keeps its base name, so it is traced in the base snapshot. The base side's configuration and entry points are matched under their head names, and a removed view file whose counterpart in the moved directory is added is not a seed. Strings that name the module (`Acme_Looks::look`) are not translated: renaming the module changes them.
   - **Configuration.** Derived relationships of kinds `di_preference`, `plugin`, `virtual_type` and `observer` are compared **per area** between the two snapshots. Each difference (added, removed, changed) seeds the bound type, the intercepted method or the event, in the areas where it differs.
     - The "inherited from global configuration" note is ignored when comparing, so the same declaration stored once as `*` or once per area is not a change.
     - A plugin change with method-level edges seeds the intercepted methods, not the whole class.
     - **Vendor on one side only.** When only one revision has vendor code indexed (usually `composer.lock` changed and the installed `vendor/` matches one side), that side is compared through a snapshot built without `vendor/`. Its facts are reused from the index. Otherwise every vendor declaration would look added or removed. `coverage.configuration_compared` records `with_vendor` or `without_vendor`.
   - **Entry points.** Entry points that were added, removed, or whose target, area, strength or module changed are reported directly.
2. **Graph** (`ImpactGraph`). This is the reverse view of one snapshot. For a node it lists the hops whose `from` may run it.
   - It follows stored edges: calls, `new`, static calls, plugins, observers, dispatches and generated classes.
   - It also applies polymorphism rules:

     | Rule | When |
     |---|---|
     | `C::m → I::m` through a `di.xml` preference `I → C` | Per area, and through virtual-type aliases. Never for constructors: `new T()` runs `T`'s constructor, never a subclass's. |
     | `C::m → T::m` through `extends`/`implements` | Only when `T` has no preference at all. Otherwise its preferences decide, which keeps one area's preference from leaking into the others. A note `implementation_not_preferred` is added instead. |
     | `P::m → D::m` | For subclasses `D` that inherit `m` without overriding it |
     | `C → C::m` | A changed class or binding reaches every method of the class |

     A plugin's class-level binding (`Type → Plugin`) is followed only when the plugin has no method-level edges. Otherwise it would reach every method of `Type`, not just the intercepted ones.
3. **Trace** (`ImpactTracer`). A reverse breadth-first search over `(symbol, area)` states.
   - Area `*` is compatible with every area. Once a path passes an area-specific hop, it stays in that area.
   - A state also records **why** the symbol is in the trace:
     - `runs`: its code runs the changed code. This covers the seed itself, its callers, plugins and observers.
     - `dispatch`: a call to it may land on the changed code. A state gets this after a lift to a parent type, an interface or a preferred type.

     Only a `runs` method is followed down to subclasses that inherit it. When `C::m()` overrides `T::m()`, another subclass `D` that inherits `T::m()` runs `T`'s code, not `C`'s.
   - A lifted state remembers the class it was lifted from. A `$this->x()` call inside the parent `T` (a call within one class) reaches `C`'s code only when the object is a `C`:
     - If `C` inherits `x()`, the call is followed as `C::x()`, with `via` "$this is a C, which inherits x() from T".
     - If `C` declares its own `x()`, the call is dropped.
   - A state is visited once, so cycles terminate.
   - Hierarchy hops (`member`, `inherited`, `implements`, `extends`) do not use up `max_depth`. Only real steps such as calls, plugins and preferences count.
   - More than `max_fanout` predecessors, reaching `max_depth`, or more than 50,000 states in one trace (`max_states`, a guard) records a `truncated` entry. That makes the result partial.
   - **Generic supertypes** (0.2.2, [ADR 0006](../adr/0006-generic-supertype-scope.md)). A type that 50 or more types extend or implement, directly or not, is generic (`DataObject`, `AbstractModel`, `Template`, UI data providers). A trace lifted from `C` into a generic supertype of another component is scoped to `C`. It follows only evidence in `C`'s component, which ends the scope, or in the components of `C`'s supertypes, which keeps it. Other callers and entry points are left out, with one `dispatch_scoped` note per method. Code outside every component (all of a Laravel application) is never scoped.
4. **Paths.** For each (seed, entry point) pair, the shortest path is kept by hop count. Ties are broken by the lexical order of the hop keys, and the number of other paths is recorded as `alternatives_count`. A path's strength is its weakest hop.
5. **Result** (`ImpactAnalyzer`). The analyzer combines the paths with:
   - the changed files, grouped by kind: `php`, `configuration`, `module_level`, `binary`, `dependencies` and `project`
   - the affected modules, each with its reasons (`changed`, `module_level_file`, `reached`, `entry_point`)
   - the unresolved references found on the traced paths
   - the possible callers
   - the partial reasons and the coverage counters

### What the report warns about

- **May also reach.** These are computed constructs inside a traced symbol: `dynamic_method_name`, `variable_class`, `call_user_func`, `dynamic_function` and `dynamic_event_name`. Each is listed with its location for a manual check.
- **Possible callers the index could not prove.** These are calls with an unknown or union receiver type (`$x->greet()` where `$x` is untyped) to a method with the same name as a traced method.
  - They are grouped by method name, and each group shows its total count and 3 sample sites, most specific first.
  - They are not followed, because a name match is not evidence.
  - The Markdown report shows the first 15 groups; the JSON has them all.
- **Configuration not traced.** A changed `<argument>` object in `di.xml` is listed but not traced, matching the Stage 5 support matrix.

### Partial reasons

A partial result exits with code 3.

| Code | When |
|---|---|
| `parse_error` | A changed file could not be parsed on the side it is traced |
| `vendor_side_unavailable` | The installed `vendor/` was built from another `composer.lock` than that revision |
| `vendor_not_indexed` | `composer.lock` changed, but vendor is not indexed (`index.vendor`, or no `vendor/` installed) |
| `truncated` | A trace hit `max_depth`, `max_fanout` or the 50,000-state guard. Also (0.2.2) when the result is too large to list in full: past 2,000 paths, each entry point lists its 3 shortest; past 2,000 stopped traces, `truncated` lists each place once. |
| `module_config_unreadable` | `app/etc/config.php` could not be read at that revision |
| `unowned_path` | A changed file under `app/code/`, `app/design/`, `app/i18n/` or `lib/internal/` that no registered component owns |
| `untraced_view_file` | A changed view file (template, layout, JavaScript, style sheet, UI component) that reaches no entry point. Added after Stage 7; see the Stage 7 follow-ups. |

Unresolved references and module-level files are reported, but do not make a result partial (D8). The exception, added after Stage 7, is a view file that reaches no entry point.

## Result document (draft v1)

The JSON schema is [resources/schema/qa-impact-result.v1.json](../../resources/schema/qa-impact-result.v1.json), with `schema_version` `1.0-draft`. Stage 7 adds scenarios and freezes it.

Top-level keys, in this order:

```
schema_version, tool, input, status, partial_reasons, coverage, changes, changed_symbols,
config_changes, seeds, entry_points, affected_modules, unresolved, possible_callers, truncated, run
```

- `input` records the mode, both refs and commits, the target, `max_depth`, `max_fanout`, and a hash of the index settings.
- Every hop carries `from, to, kind, strength, area, via, rev, path, line`.
- Arrays are sorted and keys are in a fixed order, so the same input gives byte-identical JSON. `run.generated_at` honours `SOURCE_DATE_EPOCH`.
- The Markdown is rendered **only** from the decoded JSON (`MarkdownRenderer`). Every entry point and changed symbol has an `<a id="…">` anchor that equals its JSON `id`.

One entry point, shortened:

```json
{
  "id": "ep:rest:GET:/V1/acme/greeting", "kind": "rest", "area": "webapi_rest",
  "target": "Acme\\Greeting\\Api\\GreeterInterface::greet()", "module": "Acme_Greeting",
  "declared_at": {"rev": "97d4a2e…", "path": "app/code/Acme/Greeting/etc/webapi.xml", "start_line": 4, "end_line": 4},
  "strength": "inferred", "hops": 2, "sides": ["head"],
  "paths": [{
    "seed": "sym:Acme\\Greeting\\Model\\DefaultGreeter::greet()@head", "change": "body_changed", "side": "head",
    "strength": "inferred", "hops": 2, "alternatives_count": 0,
    "steps": [
      {"from": "ep:rest:GET:/V1/acme/greeting", "to": "Acme\\Greeting\\Api\\GreeterInterface::greet()",
       "kind": "entry_point", "strength": "proven", "area": "webapi_rest", "via": null,
       "rev": "97d4a2e…", "path": "app/code/Acme/Greeting/etc/webapi.xml", "line": 4},
      {"from": "Acme\\Greeting\\Api\\GreeterInterface::greet()", "to": "Acme\\Greeting\\Model\\DefaultGreeter::greet()",
       "kind": "di_preference", "strength": "inferred", "area": "webapi_rest",
       "via": "preference Acme\\Greeting\\Api\\GreeterInterface → Acme\\Greeting\\Model\\DefaultGreeter",
       "rev": "97d4a2e…", "path": "app/code/Acme/Greeting/etc/di.xml", "line": 4}
    ]
  }]
}
```

## Runnable at end

The fixture is [AcmeShopFixture](../../tests/Support/AcmeShopFixture.php). It contains the Stage 5 greeting modules plus three more:

| Module | Contents |
|---|---|
| `Acme_Cart` | `Adder::add()` calls `GreeterInterface::greet()` through a typed property and contains `$this->$handler()`. `Notifier::notify()` calls `->greet()` on an untyped parameter. REST `POST /V1/acme/cart/items` and the frontend controller `acme_cart/index/add` reach `Adder::add()`. `Loop::ping()` and `pong()` form a cycle. |
| `Acme_Checkout` | The cron job `acme_checkout_reminder` runs `Reminder::execute()`, which calls `Adder::add()` (indirect). |
| `Acme_Reports` | The cron job `acme_reports_daily` runs `Daily::execute()`, which calls `Report::build()` (unrelated). |

`v2` changes the body of `DefaultGreeter::greet()`.

```
$ bin/qa-impact analyze --repo=<fixture> --base=v1 --head=v2 --out=out
QA Impact a143b82..97d4a2e: complete, 6 entry point(s), 1 changed symbol(s)
Wrote out/qa-impact.json
Wrote out/qa-impact.md
```

`qa-impact.md` (excerpt):

```markdown
# QA Impact — a143b82..97d4a2e (explicit)

**Status: COMPLETE** · 6 entry point(s) · 1 changed symbol(s) · qa-impact 0.1.0-dev

## Entry points to check (6)

| Entry point | Area | Evidence | Hops | Reached from |
|---|---|---|---|---|
| `ep:consumer:acme.greeting.send` | global | inferred | 3 | Acme\Greeting\Model\DefaultGreeter::greet() (body_changed, head) |
| `ep:cron:acme_checkout_reminder` | crontab | inferred | 4 | … |
| `ep:rest:GET:/V1/acme/greeting` | webapi_rest | inferred | 2 | … |
| `ep:rest:POST:/V1/acme/cart/items` | webapi_rest | inferred | 4 | … |
| `ep:soap:Acme\Cart\Api\CartItemManagementInterface::add` | webapi_soap | inferred | 4 | … |
| `ep:soap:Acme\Greeting\Api\GreeterInterface::greet` | webapi_soap | inferred | 2 | … |

### `ep:cron:acme_checkout_reminder`

Handler `Acme\Checkout\Cron\Reminder::execute()` in Acme_Checkout. Shortest evidence path:

1. `ep:cron:acme_checkout_reminder` → `Acme\Checkout\Cron\Reminder::execute()` — entry_point [crontab], proven — `app/code/Acme/Checkout/etc/crontab.xml:4`
2. `Acme\Checkout\Cron\Reminder::execute()` → `Acme\Cart\Model\Adder::add()` — call, inferred — `app/code/Acme/Checkout/Cron/Reminder.php:15` (property $adder)
3. `Acme\Cart\Model\Adder::add()` → `Acme\Greeting\Api\GreeterInterface::greet()` — call, inferred — `app/code/Acme/Cart/Model/Adder.php:19` (property $greeter)
4. `Acme\Greeting\Api\GreeterInterface::greet()` → `Acme\Greeting\Model\DefaultGreeter::greet()` — di_preference [crontab], inferred — `app/code/Acme/Greeting/etc/di.xml:4` (preference …)
…
## Affected modules (3)

- Acme_Cart — reached, entry point
- Acme_Checkout — reached, entry point
- Acme_Greeting — changed, reached, entry point

## May also reach (2)

- `Acme\Cart\Model\Adder::add()` `$this->$handler()` — dynamic_method_name — `app/code/Acme/Cart/Model/Adder.php:17`
- `Acme\Greeting\Model\DefaultGreeter::greet()` `$this->eventManager->dispatch($this->eventPrefix . '_after', …)` — dynamic_event_name — `…/DefaultGreeter.php:19`

## Possible callers the index could not prove (1 method name(s))

- `greet`() — 1 site(s), e.g. `$greeter->greet($name)` in `Acme\Cart\Model\Notifier::notify()` `app/code/Acme/Cart/Model/Notifier.php:9`

## Coverage

Changed files 1 (1 php) · seeds 1 · unresolved on traced paths 2 · possible caller sites 1 · vendor: base tracked, head tracked
```

What the result shows:
- **Areas are respected.** The frontend controller `ep:http:frontend:acme_cart/index/add` is **not** reported. In `frontend`, `GreeterInterface` is bound to `FriendlyGreeter`, so that controller never runs `DefaultGreeter`.
- **The unrelated module stays out.** `Acme_Reports` is absent.
- **Factory typing works.** The consumer is reached through `$this->greeterFactory->create()->greet()`.

The plan expected 3 entry points. The tool reports 6 for two reasons:
- SOAP exposes the same two services as REST, which adds 2.
- The Stage 5 fixture already had a queue consumer, which adds 1.

## Tests and negative tests

| Case | Test | Result |
|---|---|---|
| Direct, indirect, area subtlety | `testDirectIndirectAndAreaSubtlety` | The 6 entry points above, with exact hop counts. The frontend controller is absent. Affected modules are Greeting, Cart and Checkout. |
| Second variant: `FriendlyGreeter` changes | `testFrontendOnlyImplementationReachesOnlyTheFrontendController` | Only `ep:http:frontend:acme_cart/index/add` |
| Unrelated change in `Acme_Reports` | `testChangeInAnUnrelatedModuleStaysThere` | Only `ep:cron:acme_reports_daily`, and only Acme_Reports is affected |
| Cycle `ping` ↔ `pong` | `testCycleTerminates` | Terminates. Each state is visited once. |
| Removed preference (the frontend-only `FriendlyGreeter` preference is deleted) | `testRemovedPreferenceIsTracedInTheBaseSnapshot` | Two configuration changes in `frontend`: `FriendlyGreeter` removed (seeded on the base side) and `DefaultGreeter` added (head). Only the frontend controller is reached, 4 hops, with sides `base` and `head`. |
| Removed method | `testRemovedMethodIsTracedInTheBaseSnapshot` | Callers that no longer exist at head are still reported |
| Plugin change (`LoggingPlugin::aroundGreet()`) | `testPluginChangeFollowsThePluginAreas` | 7 entry points in every area where the plugin is enabled, including the frontend controller. Nothing in `adminhtml`, where it is disabled. |
| Observer change | `testObserverChangeReachesTheDispatchers` | Path `entry_point → di_preference → dispatch → observer`, through `event:acme_greeting_sent`. Acme_Audit is affected. |
| Partial results | `testPartialResults` | A broken file gives `parse_error`, and a file in an unregistered `app/code/Acme/Orphan/` gives `unowned_path`. With `max_depth=1`, `truncated`, and only the two 1-step entry points remain. |
| Determinism and evidence | `testDocumentIsDeterministicAndEveryHopHasEvidence` | Two runs give byte-identical JSON. Every hop has rev, path, line, kind and strength. No `observed` value. The top-level, entry-point and step keys match the draft schema, in order. A full schema validator comes with the frozen v1 in Stage 7. |
| Hierarchy precision (`Shape`, with `Square` overriding `area()` and the constructor, and `Circle` overriding nothing) | `ImpactPrecisionTest::testHierarchyLiftsReachOnlyCodeThatCanRunTheChange` | Reaches `square_area`, `shape_area`, `square_describe` (through `$this->area()` on a `Square`) and `new_square`. Does not reach `circle_area`, `circle_describe` or `new_shape`. |
| Plugin class change | `testPluginClassChangeFollowsOnlyTheInterceptedMethods` | A plugin on `Report::build()` reaches `report_build` only, not `report_title` |
| Vendor indexed at head only | `testConfigurationIsComparedWithoutVendorWhenOnlyOneSideHasIt` | Configuration is compared without vendor. The only configuration change is the one made in `app/code`. The result is partial with `vendor_side_unavailable`. |
| Command | `AnalyzeCommandTest` (4 tests) | Writes both files with `--out`, prints a reproducible report, exits 3 on a partial result and still writes the files, exits 2 on invalid input |
| Factory typing (unit) | `PhpFileAnalyzerTest::testGeneratedFactoryCreateIsTypedAsItsProduct` | `$this->fooFactory->create()->bar()` gives an inferred call to `Foo::bar()` |

## Definition of done

| Criterion | Evidence |
|---|---|
| Direct, indirect, unrelated, unresolved, area-subtlety, removed-binding and cycle tests pass | The tests above |
| Every hop in the JSON has `{rev, path, line, kind, strength}` | `testDocumentIsDeterministicAndEveryHopHasEvidence` |
| JSON contains no `observed` values | Same test |
| **Milestone M2:** `analyze` on the internal Magento project writes `qa-impact.json` and `qa-impact.md` with no scenarios | See the real-repository check below |
| Quality gates | 150 tests and 775 assertions, green on PHP 8.3, 8.4 and 8.5. PHPStan level 8 is clean, and php-cs-fixer reports nothing to fix. Disabling any one of the five precision fixes makes its test fail. |

## Real-repository check (internal Magento 2.4.7-p4, read-only, Docker PHP 8.3)

| Run | Result |
|---|---|
| A merge commit of one internal merge request (an early run, before the fixes listed in the next section) | **PARTIAL**, in about 8 s on a warm index.<br>• Changes: 14 changed files (12 PHP, 1 configuration, 1 module-level), 33 changed symbols, 6 configuration changes, 42 seeds.<br>• Result: 1 entry point, an `adminhtml` sales controller reached through preference → plugin → call. 3 affected modules.<br>• Why it was partial: `vendor_side_unavailable` on both sides, because the installed `vendor/` matches the newer `composer.lock` on the main branch, plus 42 `truncated` traces. |
| Release merge, cold rebuild of the head snapshot (PHP facts re-extracted with `php@3`) | 51,729 files, 46,104 PHP (44,365 parsed, 1,739 reused), 374,125 symbols, 533,197 edges, 138,355 unresolved. Derivation took 2.35 s, and the build **232 s** in total. The base snapshot took 77 s. |
| Release merge (42 changed files, `composer.lock` bumped), `analyze` on a warm index | **17 s**. Two runs give byte-identical JSON.<br>• Changes: 48 changed symbols, 17 configuration changes, 65 seeds.<br>• Result: **124 entry points** (44 HTTP, 27 REST, 23 SOAP, 22 GraphQL, 8 cron), all `inferred`. 25 "may also reach" entries, and 55 possible-caller method names.<br>• Partial: the base side's vendor is unavailable, and 2,850 traces stopped at `max_depth` (plus 49 at `max_fanout`). Configuration is compared without vendor. |

## Problems found while validating, all fixed with regression tests

1. **Traces were truncated too early.** Hierarchy hops (class to member, inherited method, `implements`, `extends`) used up `max_depth`. A path through an interface and a parent class lost about four of its eight steps. These hops no longer count toward the depth limit.
2. **"May also reach" listed 215 entries** on one merge request, which is too many to check by hand. Most were calls on a receiver whose type is unknown. The section is now limited to computed constructs, such as dynamic method names and computed event names. Unknown-receiver calls became **possible callers**: grouped by method name, shown only when the name matches a traced method, and listed with a total and samples.
3. **False configuration changes.** The same global declaration is stored once for all areas (`*`) or once per area, depending on overrides elsewhere. Comparing its "inherited from global configuration" note made unchanged declarations look changed. The note is now ignored when comparing.
4. **`unowned_path` was checked for one file kind only.** It now applies to every changed file under a code directory.

The first run on the release merge, with vendor indexed at head only, **did not finish in 30 minutes**. Five causes were found and fixed. Each has a test in `ImpactPrecisionTest`; disabling any one fix makes its test fail.

5. **18,211 fake configuration seeds.** Every vendor declaration looked added because the base side had no vendor index. Some `app/etc/di.xml` preferences looked removed, because vendor modules override them. Configuration is now compared without vendor when only one side has it, which leaves 17 real changes.
6. **A slow query.** `unresolvedIn` took 30 ms per traced method, because SQLite walked the whole snapshot. This is the same planner problem as in Stage 5, with the same fix: a `CROSS JOIN` keeps the `src_key` index first, and the query now takes under 1 ms.
7. **Zigzag through the class hierarchy.** After lifting `C::m()` to `T::m()`, the tracer walked down to every other subclass inheriting `T::m()`. One trace visited 239,309 states and ran out of 4 GB of memory. The `runs`/`dispatch` mode fixes this.
8. **Constructors were lifted.** A changed constructor reached all 744 `new DataObject(…)` sites through `extends`. Constructors are now never lifted.
9. **`$this` calls in a parent class.** A changed `Creditmemo::newPage()` reached invoice PDFs through `AbstractPdf`'s own `$this->newPage()`. Those calls now follow only the subclass the trace came from.
10. **Class-level plugin bindings were followed.** A plugin class change reached every method of the intercepted type, not just the intercepted methods. One merge request went from 385 entry points to 124 after this fix.

A guard of 50,000 states per trace now makes a runaway trace partial instead of hanging.

## Deviations from the original plan

- **Factory typing (PHP analyzer `php@3`).** `$this->fooFactory->create()` is typed as `Foo`, `inferred`, with `via` set to "factory create() on property $fooFactory". Without this, much of Magento's code stops at the factory. The extractor version changed, so the first build after upgrading re-parses every PHP file.
- **Schema v3.** `003_unresolved_member.sql` indexes unresolved calls by lower-cased member name, for the possible-callers lookup. The migration runs automatically.
- **Possible callers** are a new section (see above). The plan had only "may also reach…".
- **Hierarchy hops** do not count toward `max_depth`. The `runs`/`dispatch` mode and the `$this` context keep them precise.
- **Configuration comparison without vendor** when only one side has vendor indexed (`coverage.configuration_compared`).
- **A guard of 50,000 states per trace** (`max_states` truncation), which is not configurable yet.
- **Implements and extends rule.** `C::m → T::m` is followed only when `T` has no `di.xml` preference. Otherwise the preference decides per area, which is what makes the area-subtlety test pass. The plan followed `implements` unconditionally.
- **Plugin direction.** As in Stage 5, edges run `Type::m() → Plugin::aroundM()`. A changed plugin method is therefore reached from the callers of the intercepted method.
- **`PathSet`** is not a separate class. The tracer keeps the shortest path per pair in `ReachedEntryPoint`.
- **Extra JSON sections.** `config_changes`, `seeds`, `possible_callers` and `truncated` are added to the plan's key list. Entry-point definition changes appear with the entry points.

## Files

```
src/Impact/{ImpactAnalyzer,SeedBuilder,ImpactGraph,ImpactTracer,Seed,Hop,Note,PossibleCallers,
    ReachedEntryPoint,Truncation,TraceOutcome,ConfigChange}.php
src/Result/{AnalysisResult,PartialReason,JsonWriter}.php
src/Report/MarkdownRenderer.php
src/Cli/Command/AnalyzeCommand.php
src/Index/schema/003_unresolved_member.sql, Migrator.php (schema v3)
src/Index/IndexReader.php (methodsOf, declares, configFactsAt, parseErrorsAt, unresolvedCallsTo; unresolvedIn uses CROSS JOIN)
src/Index/{IndexService::withSettings, IndexSettings::withVendorMode} (configuration comparison without vendor)
src/Php/Internal/ReferenceCollector.php (factory create() typing), PhpFileAnalyzer.php (VERSION 3)
resources/schema/qa-impact-result.v1.json (draft)
tests/Support/AcmeShopFixture.php
tests/Integration/Impact/{ImpactAnalyzerTest,ImpactPrecisionTest}.php, tests/Integration/Cli/AnalyzeCommandTest.php
```

## Notes for Stage 7

- Scenario selectors match the JSON `id`s directly: `ep:rest:GET:/V1/acme/greeting`, `sym:…`, and module names from `affected_modules`.
- Use `entry_points[].strength` and `hops` for the "Evidence" column and the questions for uncovered entry points. `paths[0].steps` is the "Why" line.
- **Report size.** On the release merge the Markdown is 687 KB and the JSON 7.4 MB. Most of that is the 2,899 stopped traces and the full paths for every seed. Group the stopped traces by symbol, and keep one path per entry point in the Markdown.
- `affected_modules` lists 150 modules on the release merge, because every module a trace passes through counts as "reached". For QA, show modules with an entry point first.
- Freeze the schema: rename `1.0-draft` to `1.0` and add `scenarios`, `uncovered_entry_points` and `questions`. Keep the parity test: the Markdown anchors equal the JSON ids.
