# Stage L7: Filament, detected level

**Status:** Not started  
[← L6](l06-views.md) · [Plan overview](README.md) · [L8 →](l08-example-fixtures.md)

**Objective.** Filament admin panels show up in reports at the "Detected" level: their resources and pages are entry points, without deeper tracing of forms and tables. This stage may move to 0.3.

**Dependencies.** L3, L5. Estimate: 3–5 days.

| ID | Task |
|---|---|
| L7.1 | Read `PanelProvider::panel()` and its discovery calls (resources, pages, widgets). |
| L7.2 | Resources, pages, widgets and relation managers become `ep:filament:<panel>:<FQCN>`, with `creates` edges from pages to their resource. |

**Tests.** A panel with a discovered resource, its pages and a widget.

**Done when.** A change in a resource or a service it calls lists the resource's pages, and the support matrix marks Filament as "Detected".
