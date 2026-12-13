# Stage L2: PHP-layer features

**Status:** In progress: L2.1, L2.2 and L2.4 are done  
[← L1](l01-adapter-api.md) · [Plan overview](README.md) · [L3 →](l03-laravel-routes.md)

**Objective.** Two PHP constructs Laravel relies on become symbols and references: closures (routes, listeners, schedule calls) and container resolution (`app(X::class)`). Both are opt-in per adapter, so Magento's extractor ids stay the same.

**Dependencies.** L1. Estimate: 5–8 days.

**Bugs this fixes.** Today, code inside a closure at file top level is attributed to `file:<path>`, and `SeedBuilder` never seeds `FileLevel`. An edit inside a `Route::get('/', function () {...})` body gives no seed and no warning.

| ID | Task |
|---|---|
| L2.1 | **Done.** **Named closure symbols** ([ADR 0004](../../adr/0004-named-closures.md)): `src/Php/Internal/ClosureNamer.php` is a visitor that runs after `NameResolver` and stores each closure's and arrow function's `SymbolId::closure()` on the node, so `SymbolCollector`, `ReferenceCollector` and (from L2.3) the adapter extractors read the same name. Closures are symbols of kind `closure` (key = display), with a signature hash (parameters, `use`, return type) and a token hash; their tokens are left out of the hash of the file, method, function or closure around them, so a change inside one closure is a `body_changed` of that closure only. Code inside a closure is attributed to it, and the code around it gets a `closure` reference to it, so a change the closure calls reaches the callers of the code around it (and a route that targets the closure). `SymbolId::fromDisplay()` reads `closure:…`, for `index:callers`. Tests: `NamedClosuresTest` (anchors, nesting, `#2`, hashes, references, feature off), `NamedClosureTraceTest` (a route closure edit is `body_changed` and reaches the route through `FakeAdapter`; without the feature it seeds nothing). |
| L2.2 | **Done.** **Container resolution** (`PhpAnalysisFeatures::$containerResolution`, extractor suffix `+container`): `app(X::class)`, `resolve(X::class)`, `app()->make(X::class)`, `App::make(X::class)` (`App` or `Illuminate\Support\Facades\App`) and `$this->app->make(X::class)` evaluate to X, inferred with the via "container resolution", so a call on the result or on a variable assigned from it is a `call` reference. A fully qualified class name in a string counts as `X::class`. Any other argument (a variable, an alias such as `'cache'`) is `unresolved(container_resolution)`, once: with the method called on the result when there is one, else at the resolution. With the feature on, the `make()` call itself is no longer an `unknown_receiver_type` call. In `ReferenceCollector` (`containerArgument()`, `containerClass()`, `containerSite()`). Tests: `ContainerResolutionTest` (each form, a variable, computed ids, feature off, extractor id) and `NamedClosureTraceTest` (a route closure that resolves a service is reached by a change of that service, and not without the feature). |
| L2.3 | **Extractor AST API:** `src/Php/Ast/{PhpAst,ScopeTracker,Literal}.php`, so extractors parse a file once and agree on symbol names. |
| L2.4 | **Done with L2.1**, which needs it. `src/Php/PhpAnalysisFeatures.php` (`namedClosures`; L2.2 adds container resolution) is `AdapterDescriptor::$phpFeatures`. `IndexSettings::$phpFeatures` merges the adapters' features and `IndexSettings::phpAnalyzer()` builds the analyzer for the index, `ChangedSymbolMapper` (`analyze`, `symbols:changed`) and `symbols:file`/`symbols:scan` alike. The PHP extractor id is `php@3` plus a suffix only when a feature is on (`php@3+closures`), so Magento's id, input hash and goldens don't change. |

**Tests.** Closure naming (anchors, nesting, duplicates `#2`); a closure-body edit seeds `body_changed` on the closure only; container resolution with literal and non-literal arguments; with features off, the extractor id and the Magento goldens are unchanged.

**Done when.** An edit inside a closure route gives a `body_changed` seed and is traced, and with the features off the extractor id is identical.
