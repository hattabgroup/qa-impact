# Adapter API v1

A framework adapter teaches QA Impact one framework: where its entry points are, which links between code the framework makes at runtime, and which files it reads. The core (the index, the trace, the reports) names no framework. It reads what each adapter declares. Magento and Laravel are the two adapters that ship. This page is the contract a new adapter implements.

**Stability.** The contract is version 1, decided in [ADR 0002](adr/0002-adapter-api-v1.md), and stable from 0.2.0. It covers the interfaces and value objects on this page. Changing them needs an ADR. Adapters live in this repository, under `src/Adapter/<Name>/`, at least until 0.3. The API is versioned so contributors can rely on it, not so adapters can load from elsewhere. Before you write one, open a discussion ([CONTRIBUTING.md](../CONTRIBUTING.md)).

**Ground rules** for every adapter:
- **Static only.** An adapter never runs the analysed application, its Composer scripts or its framework. It reads files.
- **Nothing dropped silently.** A construct the adapter can't read becomes an issue, a hint or a partial reason, never nothing (see [Issues and hints](#issues-and-hints)).
- **Deterministic.** The same commit gives the same facts. Sort what you return.
- **Other adapters' output stays the same.** `MagentoParityTest` compares Magento's output with goldens from `v0.1.4`. A new adapter turns on what it needs through its own descriptor, so it changes nothing for projects that don't use it.

## How an adapter takes part

1. **Selection.** With `adapters: [auto]`, the default, each adapter's `detect()` looks at the head commit's files ([ADR 0003](adr/0003-adapter-selection.md)). An explicit `adapters` list skips detection.
2. **Per-file extraction.** The adapter's extractors read each file they support. Their facts are stored once per file content, so an unchanged file is never read again.
3. **Derivation.** Once per snapshot, `derive()` reads the stored facts of every file and returns what depends on several files: entry points, edges between symbols, components and issues.
4. **Trace.** The tracer walks from the changed code back to entry points. It knows edges only by their **role** (`call`, `binding` …), so it traces a new adapter's edges without a change.
5. **Reports.** Labels, the report order, scenario selectors and the dashboard read the adapter's descriptor.

## `FrameworkAdapter`

`src/Adapter/FrameworkAdapter.php`. One class per adapter, registered in `AdapterRegistry`.

| Method | Returns |
|---|---|
| `id()` | The adapter's name in `adapters:` and in the index, e.g. `laravel`. Lower case, `^[a-z][a-z0-9_]*$`. |
| `version()` | The version of `derive()`. Bump it when derived facts change: every snapshot derives again. |
| `detect(RepositoryTree $tree)` | Whether the head commit is a project of this framework. Read a few files (`$tree->has()`, `$tree->read()`), not the whole tree (`$tree->paths()`) when you can avoid it. Laravel checks that `composer.json` requires `laravel/framework`. |
| `descriptor()` | The `AdapterDescriptor`: entry point kinds, edge kinds, areas, components, hints. See below. |
| `files()` | The `AdapterFiles`: the framework's file rules. See below. |
| `fileExtractors()` | `list<FileExtractor>`, the per-file extractors. |
| `environmentFiles()` | Files the adapter needs even when Git doesn't track them, read from the working tree, e.g. Magento's `app/etc/config.php`. Usually `[]`. |
| `derive(SnapshotView $view)` | The `DerivedFacts` of a snapshot. |
| `frameworkDispatchedMethods()` | Interface methods only the framework's own machinery calls (Magento's `ObserverInterface::execute()`), for implementations the adapter already links to their real callers. The tracer doesn't lift an implementation to such a method; from there it would reach every dispatch site. Lower-case method keys, `vendor\pkg\observerinterface::execute()`. Usually `[]`. |

## The descriptor

`AdapterDescriptor` (`src/Adapter/AdapterDescriptor.php`):

| Field | Meaning |
|---|---|
| `adapter` | Same as `id()`. |
| `entryPointKinds` | `list<EntryPointKind>`. At least one: an adapter without entry points reaches nothing a tester can run. |
| `edgeKinds` | `list<EdgeKind>`, the kinds of edge `derive()` returns. |
| `areas` | Where code and configuration apply, e.g. Magento's `frontend`, `adminhtml`. `*` (every area) is implied and must not be listed. Most frameworks have none: `[]`. |
| `componentNoun` | What a component is called in reports and catalogs, e.g. `module`. |
| `componentPattern` | A component name as a catalog's `module:` selector accepts it (`*` allowed), a regular expression used between `/` delimiters. |
| `componentExample` | A name that matches the pattern, used in error messages. |
| `hintIssueCodes` | Issue codes that are notes for testers, not analysis problems. See [Issues and hints](#issues-and-hints). |
| `phpFeatures` | The PHP-layer features the framework needs (`PhpAnalysisFeatures`). All are off unless an adapter in use turns them on. |
| `viewPaths` | How a catalog's `view:` selector turns a view name into a file, e.g. `resources/views/{name}.blade.php`. Without any, `view:` takes a path. |

Entry point kind names must not be `entry_point`, `event`, `symbol`, `view` or `module`: scenario catalogs use those as selectors. Kind names must not clash with another shipped adapter's (the contract test checks). Laravel took `job`, so the test adapter's queue kind is `task`.

### Entry point kinds

`EntryPointKind`:

| Field | Meaning |
|---|---|
| `id` | `^[a-z][a-z0-9_]*$`, the second part of an entry point id: `ep:<kind>:<name>`. |
| `label` | Shown in reports, e.g. `REST`, `queued job`. |
| `rank` | Report order, lower first: APIs, then pages, then background work. Magento uses 10 to 70; Laravel's routes are 10, commands 60, the schedule 70. |
| `twoPartName` | The name has two parts split at its first `:` (`GET:/V1/x`), shown with a space (`GET /V1/x`). |
| `selector`, `selectorExample` | How a scenario catalog names entry points of this kind (below), with an example for error messages. |
| `specialNames` | Names that need a word of explanation, e.g. Magento's layout handle `default` → "every page". |
| `targetsClass` | The entry point targets a class and is reached through any of its methods (a Magento page that creates a block). Otherwise it targets the symbol that handles it. |
| `compareDefinition` | A change to the entry point's definition (`via`) alone makes it "changed", e.g. a Laravel route's middleware. |

Selector syntaxes (`SelectorSyntax`), each turning a catalog value into a glob over ids:

| Syntax | Catalog value | Matches |
|---|---|---|
| `MethodPath` | `"GET /V1/carts/mine"`, or `"/V1/carts/*"` for any method | `ep:<kind>:GET:/V1/carts/mine` |
| `Operation` | `'Acme\Api\CartInterface::save'` | `ep:<kind>:Acme\Api\CartInterface::save` |
| `AreaPath` | `"frontend:checkout/cart/add"`, or `"checkout/cart/*"` for any area | `ep:<kind>:frontend:checkout/cart/add` |
| `AreaHandle` | `"frontend:catalog_product_view"`, or `"default"` for any area | `ep:<kind>:frontend:catalog_product_view` |
| `Name` | a name without spaces, `"sales_clean_quotes"` | `ep:<kind>:sales_clean_quotes` |

A kind no adapter in use declares is still reported, labelled with the kind itself and listed last. Readers of the JSON result must accept kinds they don't know ([ADR 0005](adr/0005-result-schema-1-2.md)).

### Edge kinds and roles

`EdgeKind(id, role, comparedAsConfiguration)`. The id (`^[a-z][a-z0-9_]*$`) is stored in the index and shown in the evidence. The **role** tells the tracer what to do:

| Role | Meaning | The tracer | Examples |
|---|---|---|---|
| `Call` | The source runs or renders the target. | Follows it from target to source, like a call. | Laravel's `view`, `form_request`, `job_dispatch` |
| `Binding` | The implementation chosen for a type. | Doesn't follow it as a caller. A changed implementation is lifted to the type; a changed binding reaches every method of the implementation. | Magento's `di_preference`, Laravel's `container_binding` |
| `Alias` | Another name for a type. | Doesn't follow it as a caller; resolves it like a binding. | Magento's `virtual_type` |
| `Interception` | Code that wraps a method of another class. | Follows it. A class-level edge stands for the method-level ones and is used only when those are unknown. | Magento's `plugin` |
| `Subscription` | A handler subscribed to an event. | Follows it. | Magento's `observer`, Laravel's `listener` |
| `Creates` | A view creates an object of a class. | Follows it only in "runs" mode: the view may run any member of the class. | Magento's `creates_block`, `ui_data_provider` |

The tracer follows every edge in the index except those whose role says not to: `Binding`, `Alias` and the PHP structure edges (`extends`, `implements`, `uses_trait`).

With `comparedAsConfiguration: true`, the edges of the kind are compared between the two revisions. Each edge added, removed or changed (its `via`) is listed in the report's `config_changes` and seeds the trace:
- a `Subscription` at its source (the event);
- an `Interception` at the intercepted method;
- any other role at the class of its source.

Turn it on for edges that come from configuration, where a change to the declaration is a change in behaviour: a listener registered or removed, a binding moved, a route that joins a rate limiter.

## File rules

`AdapterFiles` (`src/Adapter/AdapterFiles.php`), returned by `files()`. The adapter class often implements it too.

| Method | Meaning |
|---|---|
| `indexedExtensions()` | Extensions the index records besides `php`, lower case without the dot, e.g. `xml`, `vue`. Files without an extractor are listed with their content hash only. An extractor never sees a file whose extension isn't listed. |
| `defaultExcludes()` | Paths left out unless `index.exclude` is set: build output, caches, uploads. `fnmatch` patterns (`*` matches `/` too); a trailing `/` is a directory. |
| `isVendorConfiguration($path)` | What `index.vendor: xml-only` keeps of `vendor/`: the files that declare configuration or components. |
| `notPhpSuffixes()` | Endings of `.php` files that aren't PHP code, e.g. `.blade.php`. |
| `codeDirectories()` | Directories whose files must belong to a component, with a trailing `/`. A changed file there without one makes the result partial (`unowned_path`). |
| `isComponentLevel($path, $owner)` | Whether a file an extractor reads stays component-level code (a Magento template, read for the blocks it creates). Other files an extractor reads are configuration. |
| `isView($path)` | Whether a changed file is a view (file kind `view` in the result). |
| `untracedFile($path)` | Why a changed file is one the trace doesn't follow, as a sentence for the `untraced_file` partial reason, e.g. Laravel's migrations. Null when it is traced. |
| `untracedViewFile($reader, $snapshot, $path, $owner)` | Why a changed view file reaches no entry point, for `untraced_view_file`. Null when the file is not a view file. |

## Extractors

`FileExtractor` (`src/Index/Extraction/FileExtractor.php`):

| Method | Meaning |
|---|---|
| `id()` | Identity and version, e.g. `magento-di@1`. Bumping the version extracts every matching file again. Ids are unique across extractors. |
| `supports($path)` | Whether it reads this file. |
| `extract($content, $commit, $path)` | The file's `FileFacts`. |

An extractor is **pure**: the same content and path always give the same facts, so the index stores them once per content, path and extractor. It must not read other files or the clock. What depends on several files belongs in `derive()`.

Adapter extractors usually return `ConfigFact`s: one raw declaration each, before any merging. Its fields are `type`, `area`, `subject`, `name`, `value`, a `data` array and a `line`. The meaning depends on the `type`, which the adapter names (`laravel_route`, `magento_plugin`). `FileFacts` can also carry symbols, references and unresolved references, as the PHP extractor's do, and parse errors.

The PHP extractor is the core's. To make it read more of a framework's PHP, an adapter turns on a `PhpAnalysisFeatures` flag rather than writing a second PHP extractor:
- `namedClosures` makes each closure a symbol ([ADR 0004](adr/0004-named-closures.md)).
- `containerResolution` reads `app(X::class)` as an X.
- `eloquentScopes` reads `->scopes([...])`.

A feature is added to the extractor's id (`php@3+closures`), so turning it on re-extracts PHP only for projects of that adapter.

## `derive()`

`derive(SnapshotView $view): DerivedFacts` runs once per snapshot content. It may read only the view (`src/Index/SnapshotView.php`):

| Method | Returns |
|---|---|
| `paths()`, `hasPath($path)` | The snapshot's files. |
| `configFacts($types)` | The `ConfigFact`s of these types, with their path, in path and line order. |
| `symbolsWithPrefix($keyPrefix, $kinds)` | Symbols whose lower-case key starts with the prefix, e.g. every class under `app\jobs\`. |
| `declared($keys)` | Which of these symbol keys exist. |
| `edgesOfKinds($kinds)`, `edgesTo($kinds, $targetKeys)`, `firstEdgePerTargetLike($patterns)` | The edges the PHP extractor read in each file: `extends`, `implements`, calls and other references, e.g. every class that extends a framework base class. |

`DerivedFacts` has four lists. **Entry points** (`EntryPoint`):
- `id`: `ep:<kind>:<name>`, stable across commits. The id is how two revisions are compared and how catalogs select.
- `kind`: one the descriptor declares.
- `area`: `*` or a declared area.
- `target`: the symbol that handles it (`SymbolId::method(…)`), a class when the kind `targetsClass`, or a file (`SymbolId::file($path)`) for a page or template. An entry point may have several targets; return one `EntryPoint` per target with the same id.
- `strength`: `Proven` when read exactly, `Inferred` when by convention or guess. A path is as strong as its weakest hop.
- `via`: the definition, shown as evidence and compared when the kind has `compareDefinition`.
- `module`: the owning component, `''` without one.
- `location`: the file and line that declare it.

**Edges** (`DerivedEdge`): `source` and `target` symbols, a declared `kind`, `strength`, `via` (shown in the evidence step), `area`, and the `path` and `line` of the declaration that decided it. A `Call` edge goes from what runs to what is run: `source` the controller method, `target` the template it renders.

**Components** (`Component`): a unit of code and the directory it owns (Magento's modules, themes). Frameworks without components return none.

**Issues** (`Issue`): `code`, `subject`, `message`, `path`, `line`. See the next section.

Nodes are `SymbolId`s:
- `classLike`, `method`, `function`, `property`, `constant`, `closure`: PHP symbols.
- `file($path)`: a template, page or script.
- `event($name)`: an event name.
- `fromStored($key, $display)`: a node of the adapter's own, like Laravel's `rate_limit:throttle`.

A pseudo-node takes part in the trace like any other: an edge to it, or an entry point targeting it, links what shares it.

## Issues and hints

An issue says what the adapter could not resolve, or ignored on purpose, and where. `qa-impact index:issues` lists them. Codes are `^[a-z][a-z0-9_]*$`, like kinds.

A code listed in `hintIssueCodes` is a **hint**: its `subject` is a symbol key, and when the trace visits that symbol, the issue becomes a note on it in the report. A hint without a path is not shown, since it can't cite its evidence. Laravel's hints:
- `policy_ability`: a policy method that `can()` runs.
- `eloquent_accessor`: an accessor that `$post->slug` runs.
- `config_callable`: a method a configuration file names.

Use a hint when the framework runs code through a convention the trace can't follow, so a tester learns about it from the report.

For a changed file the trace can't follow at all, use `untracedFile()` or `untracedViewFile()`: the report is then partial, with the reason.

## Versions and the cache

- `version()` versions `derive()`, and each extractor id versions its extractor. Bump them when the facts they produce change, or caches keep the old facts.
- The index settings hash includes each adapter's `id@version` and the extractor ids. A project whose adapters or versions change builds its index again.

## Adding an adapter

1. **Discuss it first** in an issue or discussion.
2. **Write it** under `src/Adapter/<Name>/`: the adapter class, its descriptor, extractors and derivations. Nothing in `src/Impact/`, `src/Report/` or `src/Index/` should need to change. If something does, that is a gap in this API: raise it in the discussion.
3. **Register it** in `AdapterRegistry` (`NAMES` and `create()`), so `adapters:` accepts it and detection runs it. Optionally, also:
   - describe the application for AI test cases (`TestCases\Generator::APPLICATIONS`);
   - add a project template to `qa-impact repro:init`.
4. **Pass the contract.** Subclass `tests/Support/AdapterContractTestCase.php` with your adapter and a small committed project of the framework (see `LaravelAdapterContractTest`). It checks:
   - names, labels and selector examples;
   - the component pattern;
   - no clash with the shipped adapters;
   - well-formed file rules;
   - detection of the project and not of an empty repository;
   - that the index holds only declared kinds and areas;
   - that every file an extractor reads is indexed;
   - that `derive()` is deterministic.
5. **Test the trace** end to end. Integration tests build a repository with `TempGitRepo`, commit two revisions and assert the entry points `ImpactAnalyzer` reports (`tests/Integration/Adapter/Laravel*ImpactTest.php`).
6. **Keep the rest green.** `make check-all` runs the suite, including `MagentoParityTest`, and PHPStan on PHP 8.3 to 8.6.
7. **Document it.** Add a section to the [support matrix](support-matrix.md) that says what each feature supports (resolved, partial, detected, not supported), and a CHANGELOG entry.

`tests/Support/FakeAdapter.php` has the smallest complete example in `reference()`. It is a queue framework where `app/Jobs/<Name>.php` is an entry point of the kind `task`, and the container binds `App\Mailer` to `App\SmtpMailer` (a `fake_binding` edge of role `Binding`). `FakeAdapterTraceTest` shows the core tracing a change through it, with no change to the core:

```php
new AdapterDescriptor(
    'fake',
    [new EntryPointKind('task', 'queued task', 10, false, SelectorSyntax::Name, 'SendWelcome')],
    [new EdgeKind('fake_binding', EdgeRole::Binding, comparedAsConfiguration: true)],
    [],          // no areas
    'package',   // component noun
    '^[a-z*]+$', // component pattern
    'shop',      // component example
);
```
