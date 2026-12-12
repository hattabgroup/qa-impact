# Stage L1: Adapter API v1, Magento unchanged

**Status:** In progress: L1.0–L1.2 are done  
[← L0](l00-decisions-baselines.md) · [Plan overview](README.md) · [L2 →](l02-php-layer.md)

**Objective.** The core stops naming Magento. Entry point kinds, edge kinds, areas, file rules and labels come from the adapter, so a second adapter fits without core changes. Magento's output stays byte-identical. This is the biggest risk of v0.2, so it goes first.

**Dependencies.** L0. Estimate: 9–13 days.

**Where Magento is hard-coded today.**
- `src/Impact/SeedBuilder.php` imports `Area`; `src/Impact/ImpactAnalyzer.php` imports `ModuleMap` (`src/Adapter/Magento/Derivation/`) and holds Magento directories, file classes and view rules.
- `ImpactGraph` and `ImpactTracer` name the edge kinds `di_preference`, `virtual_type`, `plugin`, `creates_block` and `layout`.
- Closed lists: `Labels::KINDS` (`src/Report/Labels.php`), `Selector::ENTRY_POINT_KINDS` (`src/Scenario/Selector.php`), and the `ep:` id pattern and kind enum in `resources/schema/qa-impact-result.v1.json`.
- The `adapters` setting only accepts `magento`, and nothing detects the framework.
- Since 0.1.2, the front-end rules (`FrontendDerivation`, `RequireJsResolver`, `WidgetDerivation`) and the `untraced_view_file` partial reason; since 0.1.4, `Labels` is also read by the test cases and the dashboard.

| ID | Task |
|---|---|
| L1.0 | **Parity goldens** from `v0.1.4` (done): `tests/Integration/Parity/MagentoParityTest.php` runs `qa-impact analyze` on 30 changes to the Magento fixtures (every entry point kind; plugins, observers, preferences, routes, cron, modules, themes, layouts, templates, front-end files, a parse error, a moved file, a lock file, scenario catalogs). It compares the JSON, the Markdown, the exit code, the index settings hash and the canonical index dump of both revisions with `tests/Fixtures/parity/`, generated in a `v0.1.4` worktree. `examples/acme-shop` keeps its own golden test. The fixtures of the layout, front-end and precision tests moved to `tests/Support/` so both tests share them. |
| L1.1 | **Done.** Value objects in `src/Adapter/`: `AdapterDescriptor` (entry point kinds, edge kinds, areas, and what a component is called and looks like); `EntryPointKind` (label, rank, two-part name, special names, selector syntax and hint, `targetsClass`, `compareDefinition`); `EdgeKind` with an `EdgeRole` (`call`, `binding`, `alias`, `interception`, `subscription`, `creates`) and whether it is compared as configuration; `SelectorSyntax`; `KindRegistry`, which merges adapters and rejects two adapters declaring one entry point kind. `FrameworkAdapter::descriptor()`; `MagentoDescriptor` lists Magento's 7 entry point kinds and 19 derived edge kinds. `MagentoDescriptorTest` checks it against what the core still hard-codes and against the parity goldens. File rules, `detect()` and `files()` join the descriptor with the stages that use them (L1.4–L1.6), so no field exists before something reads it. |
| L1.2 | **Done.** `Labels` is built from a `KindRegistry`: entry point labels, two-part names, special names and the report order come from the descriptors, and a kind no adapter declares keeps its id and sorts last. `MarkdownRenderer` and `QuestionBuilder` take an optional registry (every built-in adapter by default); the test case `Renderer` uses the built-in one, since a stored report may come from any shipped adapter. The dashboard shows that Markdown, and `ReportDigest` names no kind, so neither needed a change; the prompt's "Magento 2 store" waits for L3. `Selector` parses each entry point kind by its `SelectorSyntax` and hint; `entry_point`, `event`, `symbol` and `module` stay core selectors, and `AdapterDescriptor` rejects them as entry point kind ids. One visible change: the catalog error that lists the selectors now lists the entry point kinds in report order. |
| L1.3 | `ImpactGraph`, `ImpactTracer` and `SeedBuilder` use edge roles instead of kind names; areas come from the descriptor. |
| L1.4 | A generic `src/Index/Derived/ComponentMap.php`. Magento's file rules, front-end rules included, move to `src/Adapter/Magento/MagentoFiles.php` behind `AdapterFiles`. |
| L1.5 | `IndexSettings` takes extensions, excludes and the vendor predicate from the adapters. `src/Php/PhpFiles.php` replaces the static `isPhp` checks. `ConfigSchema` gets the adapter choices and `auto`. |
| L1.6 | `AdapterDetector` (read-only, on the head tree, [ADR 0003](../../adr/0003-adapter-selection.md)); `config:dump` shows `auto → magento (detected)`. |
| L1.7 | Generic additions Magento never triggers: entry points compared by definition (a middleware change makes a route `changed`), file nodes as entry point targets, issue-anchored hint notes, unresolved reasons `dynamic_view_name` and `container_resolution`. |
| L1.8 | Result schema 1.2 ([ADR 0005](../../adr/0005-result-schema-1-2.md)): open kinds, file kind `view`, partial code `untraced_file` (configuration, migrations, `lang/`); `untraced_view_file` stays for views. The scenario schema stays version 1 and only becomes more lenient. |
| L1.9 | A generic `entry-points` command; the `magento:*` commands stay. |
| L1.10 | `tests/Support/FakeAdapter.php` and `AdapterContractTestCase`, a suite every adapter must pass. |

**Tests.** `MagentoParityTest`; `AdapterContractTestCase` for Magento and FakeAdapter; a FakeAdapter end-to-end trace (a seed through a `binding` edge to an entry point of an unknown kind, rendered with the descriptor's label); `AdapterDetectorTest`.

**Done when.** The full suite, Magento parity, acme-shop and the FakeAdapter trace pass with no expected-file edits, apart from the `adapters` default in `tests/Unit/Config/ConfigLoaderTest.php` (D15), and PHPStan level 8 is clean.
