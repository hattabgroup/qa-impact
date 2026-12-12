# Stage L6: Blade, Livewire and Inertia

**Status:** Not started  
[← L5](l05-container-dispatch.md) · [Plan overview](README.md) · [L7 →](l07-filament.md)

**Objective.** A changed view lists the routes and components that render it. Blade, Livewire and Inertia pages are traced; other front-end files are reported, never dropped.

**Dependencies.** L1, L3. Estimate: 10–14 days.

**Bug this fixes.** Today `*.blade.php` files are treated as PHP, so a Blade edit is dropped.

| ID | Task |
|---|---|
| L6.1 | **Blade.** `BladeExtractor` reads `@extends`, `@include*`, `@each`, `@component`, `<x-…>`, `@livewire` and `<livewire:…>`, with literal names only; a dynamic name gives an issue. `ViewDerivation` builds `view` edges from `view()`, `View::make`, `Route::view` and mailables, resolving view namespaces and vendor overrides, and the `view_include`, `view_layout`, `view_component` and `view_class` edges. A changed Blade file seeds a `file:` node and is traced to its routes. Modelled on Magento's `LayoutDerivation` and `TemplateDerivation`. |
| L6.2 | **Livewire.** Single-file components (`⚡*.blade.php`, the `pages::` namespace): the file is the entry point target (`ep:livewire:<name>`), and its PHP block is extracted and analysed with the file node as its source, so a changed service reaches the component. Class-based components (`app/Livewire`) target the class. `Route::livewire` full pages become routes. |
| L6.3 | **Inertia.** `Inertia::render('X')` and `Route::inertia` add `inertia_page` edges to `resources/js/{Pages,pages}/X.{vue,jsx,tsx,svelte}`; a missing page gives `inertia_page_not_found`. Other script changes give `untraced_view_file`. |
| L6.4 | The `view` scenario selector (Blade dot names). Changes to `config/`, migrations and `lang/` give `untraced_file`. |

**Tests.** A layout, an include chain, an anonymous and a class component, a dynamic view name, vendor-overridden views; a Livewire single-file and class component; an Inertia page and a missing one.

**Done when.** A changed Blade layout, component, Livewire component or Inertia page lists its routes, and no view change is dropped silently.
