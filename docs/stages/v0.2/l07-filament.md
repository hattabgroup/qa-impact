# Stage L7: Filament, detected level

**Status:** In progress  
[← L6](l06-views.md) · [Plan overview](README.md) · [L8 →](l08-example-fixtures.md)

**Objective.** Filament admin panels show up in reports at the "Detected" level: their resources and pages are entry points, without deeper tracing of forms and tables. This stage may move to 0.3.

**Dependencies.** L3, L5. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L7.1 | **Done.** `Extractor/FilamentCollector` (in `laravel-php@1`) reads each `panel(Panel $panel)` method. It records a `laravel_filament_panel` fact: the id and path, `default()`, the discovery calls `discoverResources()`, `discoverPages()`, `discoverWidgets()` and `discoverClusters()` (directory through `app_path()` and the other path helpers, namespace; positional or named arguments), the classes `->resources()`, `->pages()` and `->widgets()` list, the pages a method registers (`->login()`, `->registration()`, `->passwordReset()`, `->emailVerification()`, `->profile()`, `->tenantRegistration()`, `->tenantProfile()`, with the app's class or Filament's), and the `middleware()` and `authMiddleware()` classes. It follows any chain of calls on the method's parameter, across statements; calls on other variables don't count. `Derivation/FilamentPanels` keeps the panels whose class extends `Filament\PanelProvider`. Each serves the classes it lists (Filament's own, such as `Filament\Pages\Dashboard`, included) and the classes it discovers. A discovered class must be declared under the directory, in the namespace, not abstract, and extend Filament's base of that kind. Filament is in vendor/, so the base is recognised by name: `Filament\Resources\Resource`, `Filament\Clusters\Cluster`, a class under `Filament\Pages\` (not a simple page such as `Tenancy\RegisterTenant`, which discovery skips; a method registers those) or `Filament\Widgets\`. A resource page under the resources directory is therefore not a resource. A discovery with a computed directory or namespace gives the issue `filament_discovery_dynamic`. The new command `laravel:filament` lists each panel (id, path, provider) and what it serves, with how it was found and where it is declared (`--format=json` too). On laravel.io: the `admin` panel at `/admin`, with 4 discovered resources, `Filament\Pages\Dashboard`, and 6 listed widgets. On filament-demo (Filament 5, pinned cd23521): the default `admin` panel with 15 resources, its 3 dashboards, its own `Login` page and 14 widgets, and the tenant `app` panel with `Settings` and `RegisterTeam` (from `->tenantRegistration()`), each matching its provider and the files. BookStack has none. Tests: `LaravelPhpExtractorTest` (a chain split across statements, positional and named arguments, `default(false)`, computed items, other variables), `LaravelCommandsTest` (two panels, discovered and listed classes, a tenant registration page, an abstract resource, a resource page and a helper class left out, a `panel()` outside a PanelProvider, a computed discovery). |
| L7.2 | Resources, pages, widgets and relation managers become `ep:filament:<panel>:<FQCN>`, with `creates` edges from pages to their resource. |

**Tests.** A panel with a discovered resource, its pages and a widget.

**Done when.** A change in a resource or a service it calls lists the resource's pages, and the support matrix marks Filament as "Detected".
