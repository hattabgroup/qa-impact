# Stage L5: Container, dispatch and hints

**Status:** In progress  
[← L4](l04-console.md) · [Plan overview](README.md) · [L6 →](l06-views.md)

**Objective.** The indirect calls Laravel apps use everywhere are traced: container bindings, facades, jobs, events and listeners, model observers, mail and notifications. What can't be traced is named in a hint.

**Dependencies.** L2, L3. Estimate: 8–11 days.

| ID | Task |
|---|---|
| L5.1 | **Done.** `Extractor/BindingCollector` (in `laravel-php@1`, which now also reads files that mention `bind`, `singleton`, `scoped` or `->give`) records `laravel_binding` facts:<br>- `bind`, `singleton`, `scoped` and their `…If` forms on the container (`$this->app`, `app()`, the `App` facade, `Container::getInstance()`, a variable named `$app` or `$container`);<br>- contextual bindings, `when(…)->needs(Abstract::class)->give(Concrete::class)`;<br>- a provider's `$bindings` and `$singletons`;<br>- `#[Bind]` (with its environments) and `#[BindWhen]` (13) on the abstract type, with `#[Singleton]`/`#[Scoped]` for the lifetime.<br><br>A closure's class is read from its return type, or from what it returns when that is one class (`new X`, `$app->make(X::class)`, `app(X::class)`). Only class abstracts are read: a string alias such as `'activity'` has no type for callers to be typed against, and a class bound to itself changes nothing. `Derivation/BindingDerivation`: `container_binding` edges, abstract → concrete, role `binding` with `comparedAsConfiguration` (as Magento's `di_preference`), so the tracer lifts a changed method of the bound class to the abstract type, and a changed binding reaches every caller of the type. Every binding read is an edge: which one wins depends on the order providers register in and on the environment. A contextual binding, `#[Bind]` for some environments and `#[BindWhen]` are inferred. `via` is the lifetime and the condition (`singleton`, `bind (property)`, `contextual when App\Http\Controllers\ReportController`, `bind (attribute) in production`), so `bind` → `singleton` is a changed binding. Bindings under `tests/` are left out. Issue `container_binding_unresolved` when the class is built by code (e.g. a closure that returns one of two classes). On the eval apps: laravel.io 1 binding (a closure); BookStack 4 (3 in `bootstrap/app.php`, 1 `$bindings`), its other `singleton`s bind a class to itself or a string alias. Tests: `LaravelContainerImpactTest` (a change in a bound class reaches a route through a typed parameter and a command through `app(Interface::class)`, a contextual binding through a constructor dependency, an implementation the container doesn't bind is not reached through the type, a lifetime change is a configuration seed), `LaravelPhpExtractorTest`. |
| L5.2 | `facade` edges, real-time facades included. |
| L5.3 | `job_dispatch` edges and `job` entry points, `ep:job:<FQCN>`, for `ShouldQueue` classes. |
| L5.4 | `event_dispatch` and `listener` edges, from `$listen`, `Event::listen`, subscribers, and discovery by a typed `handle()`, union types included. |
| L5.5 | `model_event` edges from `observe()` and `#[ObservedBy]`; `mail_notification`; `eloquent_scope`. |
| L5.6 | Hint notes for policies and gates, Eloquent accessors and relations, provider `boot()`, and controller methods no route reaches. |
| L5.7 | `laravel:bindings`, like `magento:bindings`. |

**Tests.** A fixture per edge kind; a changed service reached through a binding, a facade, a queued listener and an observer; each hint.

**Done when.** A change in a bound implementation, a listener or a job lists the routes, commands and jobs that reach it, and each untraceable construct gives a hint.
