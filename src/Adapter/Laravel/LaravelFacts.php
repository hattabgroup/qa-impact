<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

/**
 * The config fact types LaravelPhpExtractor records, read statically from PHP (the app is never
 * booted). Area is always `*`. A group's prefix, name prefix, middleware and domain are already
 * applied to the routes inside it, within one file; what a loader adds (withRouting's `web`
 * middleware, a RouteServiceProvider's prefix) is in the ROUTE_FILE fact, and the derivation (L3.3)
 * applies it.
 *
 * A URI is written as `route:list` writes it: no leading or trailing slash, `/` for the root.
 * Middleware is written as in the source: an alias (`auth`, `throttle:api`) or a class, with
 * parameters after `:`.
 */
final class LaravelFacts
{
    /**
     * A route: subject the registration (`get`, `post`, `match`, `any`, `view`, `redirect`,
     * `permanentRedirect`, `fallback`, `health`), name the route name ('' for none), value the URI ('' when
     * uri_dynamic).
     * Data: methods (list, HEAD added to GET), action, middleware, without_middleware, domain
     * (null for none), and when set: uri_dynamic, name_dynamic, middleware_dynamic, methods_dynamic
     * (`match()` with computed methods), class (the class the code is in, e.g. a service provider).
     *
     * action: {type: controller, class, method} | {type: invokable, class} | {type: closure, symbol, parameters}
     * (`relative: "true"` on a controller or invokable class written as a string without a leading `\`)
     * | {type: view, view} | {type: redirect, to} | {type: health} | {type: unresolved}
     */
    public const string ROUTE = 'laravel_route';

    /**
     * A resource registration, expanded by the derivation: subject `resource`, `apiResource`,
     * `singleton` or `apiSingleton`, name the resource name (`photos.comments`), value the
     * controller class ('' when it can't be read). Data: prefix, name_prefix, middleware,
     * without_middleware, domain, options (only, except, names, parameters, shallow, creatable,
     * destroyable, scoped; only what the source sets), and when set: uri_dynamic, name_dynamic,
     * middleware_dynamic, action_dynamic (the controller can't be read), class.
     */
    public const string RESOURCE = 'laravel_route_resource';

    /**
     * A file of routes loaded from here: subject its path in the repository ('' when it can't be
     * read), name the withRouting key (`web`, `api`, `commands`, `channels`, `pages`) or '', value
     * how (`with_routing`, `group`, `require`, `load_routes_from`). Data: prefix, name_prefix,
     * middleware, without_middleware, domain, and when set: path_dynamic, uri_dynamic,
     * middleware_dynamic, class.
     */
    public const string ROUTE_FILE = 'laravel_route_file';

    /** A `Route::` call that is neither a route nor known router API, e.g. a macro: subject the method. Data: class when set. */
    public const string ROUTE_MACRO = 'laravel_route_macro';

    /**
     * Global or group middleware: subject the group ('' for global), name the operation (`set`:
     * the Kernel or a `group()` call defines the whole list; `append`, `prepend`, `remove`,
     * `replace`), value the middleware. Data: index (position in its list), source (`kernel`,
     * `bootstrap`, `router`), and `with` for replace.
     */
    public const string MIDDLEWARE = 'laravel_middleware';

    /** A middleware alias: subject the alias, value the class. Data: source. */
    public const string MIDDLEWARE_ALIAS = 'laravel_middleware_alias';

    /**
     * Middleware a controller declares: subject the class, name the method ('' for the whole
     * class), value the middleware. Data: only, except (lists, empty for all), source (`attribute`,
     * `has_middleware`, `constructor`).
     */
    public const string CONTROLLER_MIDDLEWARE = 'laravel_controller_middleware';

    /**
     * The class-typed parameters of a controller's public method: subject the class, name the
     * method. Data: parameters, a list of [name, class]. (A closure route's are in its action.)
     */
    public const string PARAMETERS = 'laravel_parameters';

    /**
     * An Artisan command: subject the class (or the closure's name for `Artisan::command`, '' when
     * the callback is not a closure), name the command name ('' when it can't be read), value the
     * signature (or the name). Data: source (`signature`, `name`, `attribute`, `closure`); for a
     * class, extends (the direct parent) and abstract; name_dynamic when the name can't be read.
     */
    public const string COMMAND = 'laravel_command';

    /**
     * A scheduled task: subject its type (`command`, `job`, `call`, `exec`), name what it runs (the
     * command name, or its class with data.class; the job class; the closure's name or
     * `Class::method`; the shell command), '' when that can't be read. Value: the calls after it
     * (`dailyAt('08:00')->withoutOverlapping()`). Data: parameters (a command's arguments),
     * class, target_dynamic.
     */
    public const string SCHEDULE = 'laravel_schedule';

    /**
     * A container binding: subject the abstract type (or a string alias, with data.alias), name the lifetime (`bind`, `singleton`,
     * `scoped`) or `contextual`, value the concrete class ('' when it can't be read, e.g. a closure
     * that builds its object from computed values). Data: source (`property` for a provider's
     * `$bindings`/`$singletons`, `attribute` for `#[Bind]`/`#[BindWhen]`; none for a call), when (a
     * contextual binding's consumers), environments (`#[Bind]`, `['*']` for every one) and condition
     * (`#[BindWhen]`).
     */
    public const string BINDING = 'laravel_binding';

    /**
     * A facade class (one that declares `getFacadeAccessor()`): subject the class, name its direct
     * parent, value the accessor (a class, or a container alias with data.alias; '' with
     * data.dynamic when it can't be read). Real-time facades (`Facades\App\X`) have no fact: the
     * derivation finds them among the calls.
     */
    public const string FACADE = 'laravel_facade';

    /**
     * A job handed to a dispatcher (`dispatch(new X)`, `$this->dispatchSync(X::fromRequest())`,
     * `Bus::chain([…])`, `Queue::push()`): subject the symbol that dispatches it, name the
     * dispatcher (`dispatch`, `$this->dispatchSync`, `Bus::chain`), value the job class ('' with
     * data.dynamic when it can't be read). Data: factory when the job comes from a static method of
     * its class rather than `new`. `Job::dispatch()` has no fact: the derivation reads those calls
     * from the PHP index.
     */
    public const string DISPATCH = 'laravel_dispatch';

    /**
     * A listener of an event: subject the event class or name ('' with data.event_dynamic), name
     * the listener class or closure ('' with data.dynamic), value its method ('' for `handle()`,
     * else `__invoke()`). Data: source (`$listen`, `Event::listen`, `subscriber` with data.subscriber,
     * `discovery` for a method event discovery would register, with data.abstract), closure, queued.
     */
    public const string LISTENER = 'laravel_listener';

    /**
     * An event dispatched: subject the symbol that dispatches it, name the dispatcher (`event`,
     * `broadcast`, `Event::dispatch`, `events->dispatch` …), value the event class, or its name
     * with data.name ('' with data.dynamic). Data: factory when a static method of the event class
     * builds it. `Event::dispatch()` on an event class (its Dispatchable trait) has no fact: the
     * derivation reads those calls from the PHP index.
     */
    public const string EVENT = 'laravel_event';

    /** An event subscriber registered (`$subscribe`, `Event::subscribe()`): subject the class. */
    public const string EVENT_SUBSCRIBER = 'laravel_event_subscriber';

    /**
     * Event discovery: name `default` (`Application::configure()`, which discovers app/Listeners),
     * `provider` (a provider's `shouldDiscoverEvents()` returns true), `path` from
     * `withEvents(discover: […])` with subject the directory ('' with data.dynamic), or `off`
     * (`withEvents(discover: false)`).
     */
    public const string EVENT_DISCOVERY = 'laravel_event_discovery';

    /**
     * What runs on a model's events: subject the model class, name the event (`created`; '' for an
     * observer, which handles every event it has a method for), value the observer class, the
     * closure, or with source `dispatches_events` the event class it dispatches ('' with
     * data.dynamic). Data: source (`observe`, `attribute` for `#[ObservedBy]`, `closure`,
     * `dispatches_events`), queued.
     */
    public const string MODEL_EVENT = 'laravel_model_event';

    /**
     * A policy registered for a model: subject the model class, value the policy class. Data:
     * source (`$policies`, `Gate::policy`, `attribute` for `#[UsePolicy]`). A discovered policy
     * (`App\Policies\PostPolicy` for `App\Models\Post`) has no fact.
     */
    public const string POLICY = 'laravel_policy';

    /**
     * A gate ability: subject the ability (`edit-settings`), value the method or closure that
     * decides it (`App\Policies\Settings::edit()`, `closure:…`). Data: source (`Gate::define`).
     */
    public const string GATE = 'laravel_gate';

    /**
     * A method of a class or trait Laravel calls when code reads a model property: subject the
     * class, name the method, value `accessor`, `mutator`, `attribute` (a method typed
     * `Attribute`) or `relation`. Data: attribute, the property it stands for (`full_name`,
     * `posts`).
     */
    public const string MODEL_MEMBER = 'laravel_model_member';

    /**
     * A cast class a model's casts name: subject the class, name the attribute, value the cast
     * class (`App\Casts\Money`, from `Money::class`, `Money::class . ':2'`, `'App\Casts\Money:2'`
     * or `AsEncrypted::of(…)`). Data: source, `method` (`casts()`) or `property` (`$casts`).
     */
    public const string MODEL_CAST = 'laravel_model_cast';

    /**
     * A view a PHP symbol renders: subject the symbol around the call (display), name how
     * (`view()`, `View::make`, `->view()`, `->markdown()`, `new Content`), value the view name
     * (`posts.show`, `blog::post`; '' with data.dynamic and data.expression). Data: loose, for a
     * method call on any receiver (`->view('x')`), which counts only when the view exists.
     */
    public const string VIEW = 'laravel_view';

    /**
     * A view namespace: subject the namespace (`blog`), value its directory, repository-relative
     * (from `loadViewsFrom()` and `View::addNamespace()`); '' when computed.
     */
    public const string VIEW_NAMESPACE = 'laravel_view_namespace';

    /**
     * How a Blade component tag resolves: subject the alias or prefix, value the class, class
     * namespace or directory. Name: `alias` (`Blade::component()`), `namespace`
     * (`Blade::componentNamespace()`), `anonymous_path` (`Blade::anonymousComponentPath()`, the
     * value a repository-relative directory, the subject the prefix or '').
     */
    public const string BLADE_COMPONENT = 'laravel_blade_component';

    /**
     * A Livewire component alias, `Livewire::component('counter', Counter::class)`: subject the
     * alias, name `alias`, value the class.
     */
    public const string LIVEWIRE_COMPONENT = 'laravel_livewire_component';

    /**
     * An Inertia page a PHP symbol renders: subject the symbol around the call (display), name how
     * (`Inertia::render`, `inertia()`, `inertia()->render`), value the page (`Users/Show`; '' with
     * data.dynamic, data.expression and data.prefix, as for VIEW).
     */
    public const string INERTIA = 'laravel_inertia';

    /**
     * What a front-end file under resources/ imports (ScriptExtractor; the fact's path is the
     * importing file): name how (`import`, `export`, `import()`, `require()`, `@import`), value the
     * specifier as written (`./Button.vue`, `@/Layouts/App.vue`, `vue`).
     */
    public const string SCRIPT_IMPORT = 'laravel_script_import';

    /**
     * A Filament panel (`panel(Panel $panel)` of a PanelProvider): subject the method (display),
     * name the panel id, value its path ('' when not set). Data: `default` (bool), `discover`
     * (list of {kind: resources|pages|widgets|clusters, in: directory, for: namespace}), the
     * classes it lists (`resources`, `pages`, `widgets`), the pages registered by a method
     * (`page_methods`: {method: login|registration|…|tenantRegistration|tenantProfile, class: the
     * app's class or '' for Filament's}), and its `middleware` and `auth_middleware` classes.
     */
    public const string FILAMENT_PANEL = 'laravel_filament_panel';

    /**
     * What a static `getPages()`, `getRelations()` or `getWidgets()` returns (a Filament resource's;
     * the derivation checks the class): subject the method (display), name `pages`, `relations` or
     * `widgets`, value ''. Data `items`: for pages a list of {name: the array key, class, path: the
     * `route()` path, line}; otherwise {class, line} for each class the array names.
     */
    public const string FILAMENT_RESOURCE = 'laravel_filament_resource';

    /**
     * What a Blade template uses (BladeExtractor; the fact's path is the template): subject
     * `layout` (`@extends`), `include` (`@include*`, `@each`), `component_view` (`@component`),
     * `component` (`<x-alert>`) or `livewire` (`@livewire`, `<livewire:counter>`); name the
     * directive or tag as written; value the view or component name ('' with data.dynamic and
     * data.expression). Subject `vite` (`@vite('resources/js/app.js')`): value the file it loads,
     * one fact per file. Subject `livewire_sfc` (name and value '') marks a Livewire single-file
     * component: the template's PHP block declares `new class extends Component` (or uses Volt).
     */
    public const string BLADE = 'laravel_blade';

    /**
     * The app's configuration directory when the code sets one (ConfigPathCollector): subject the
     * application class that overrides `configPath()` ('' for `useConfigPath()`), name `configPath`
     * or `useConfigPath`, value the directory relative to the repository root (`app/Config`).
     */
    public const string CONFIG_PATH = 'laravel_config_path';

    /**
     * A request a page sends to a route, which changes something (PageRequests; the fact's path is
     * the script, component or template): name the verb (`post`, `put`, `patch`, `delete`, or
     * `form` for a template's `<form action>`), value the route's name, or with data.url a literal
     * URL (`/users`).
     */
    public const string REQUEST = 'laravel_request';

    /**
     * A method the array a file returns names as a callable, `[Thread::class, 'getFeedItems']`
     * (ConfigCallableCollector): subject the class, name the method, value the keys around it
     * (`feeds.main.items`). It is configuration when the file is in the configuration directory.
     */
    public const string CONFIG_CALLABLE = 'laravel_config_callable';
}
