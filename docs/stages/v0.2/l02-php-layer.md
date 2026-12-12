# Stage L2: PHP-layer features

**Status:** Not started  
[← L1](l01-adapter-api.md) · [Plan overview](README.md) · [L3 →](l03-laravel-routes.md)

**Objective.** Two PHP constructs Laravel relies on become symbols and references: closures (routes, listeners, schedule calls) and container resolution (`app(X::class)`). Both are opt-in per adapter, so Magento's extractor ids stay the same.

**Dependencies.** L1. Estimate: 5–8 days.

**Bugs this fixes.** Today, code inside a closure at file top level is attributed to `file:<path>`, and `SeedBuilder` never seeds `FileLevel`. An edit inside a `Route::get('/', function () {...})` body gives no seed and no warning.

| ID | Task |
|---|---|
| L2.1 | **Named closure symbols** ([ADR 0004](../../adr/0004-named-closures.md)): `src/Php/Internal/ClosureNamer.php`, shared by `SymbolCollector`, `ReferenceCollector` and the adapter extractors. Closure bodies are excluded from the hash of the file or the outer closure, so a change inside one closure seeds only that closure. |
| L2.2 | **Container resolution:** `app(X::class)`, `resolve(X::class)`, `app()->make(X::class)`, `App::make` and `$this->app->make` return X. A non-literal argument becomes `unresolved(container_resolution)`. |
| L2.3 | **Extractor AST API:** `src/Php/Ast/{PhpAst,ScopeTracker,Literal}.php`, so extractors parse a file once and agree on symbol names. |
| L2.4 | `PhpAnalysisFeatures`: an adapter turns features on; the extractor id gets a suffix only when a feature is on. |

**Tests.** Closure naming (anchors, nesting, duplicates `#2`); a closure-body edit seeds `body_changed` on the closure only; container resolution with literal and non-literal arguments; with features off, the extractor id and the Magento goldens are unchanged.

**Done when.** An edit inside a closure route gives a `body_changed` seed and is traced, and with the features off the extractor id is identical.
