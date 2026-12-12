# Stage L5: Container, dispatch and hints

**Status:** Not started  
[← L4](l04-console.md) · [Plan overview](README.md) · [L6 →](l06-views.md)

**Objective.** The indirect calls Laravel apps use everywhere are traced: container bindings, facades, jobs, events and listeners, model observers, mail and notifications. What can't be traced is named in a hint.

**Dependencies.** L2, L3. Estimate: 8–11 days.

| ID | Task |
|---|---|
| L5.1 | `container_binding` edges (role `binding`, like Magento's `di_preference`): `bind`/`singleton`/`scoped`, `$bindings`, contextual bindings, and the container attributes `#[Bind]`, `#[Singleton]`, `#[Scoped]` (Laravel 12+) and `#[BindWhen]` (13). |
| L5.2 | `facade` edges, real-time facades included. |
| L5.3 | `job_dispatch` edges and `job` entry points, `ep:job:<FQCN>`, for `ShouldQueue` classes. |
| L5.4 | `event_dispatch` and `listener` edges, from `$listen`, `Event::listen`, subscribers, and discovery by a typed `handle()`, union types included. |
| L5.5 | `model_event` edges from `observe()` and `#[ObservedBy]`; `mail_notification`; `eloquent_scope`. |
| L5.6 | Hint notes for policies and gates, Eloquent accessors and relations, provider `boot()`, and controller methods no route reaches. |
| L5.7 | `laravel:bindings`, like `magento:bindings`. |

**Tests.** A fixture per edge kind; a changed service reached through a binding, a facade, a queued listener and an observer; each hint.

**Done when.** A change in a bound implementation, a listener or a job lists the routes, commands and jobs that reach it, and each untraceable construct gives a hint.
