<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EdgeKind;
use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\Laravel\Derivation\BindingDerivation;
use QaImpact\Adapter\Laravel\Derivation\CommandEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\EventDerivation;
use QaImpact\Adapter\Laravel\Derivation\FacadeDerivation;
use QaImpact\Adapter\Laravel\Derivation\FilamentDerivation;
use QaImpact\Adapter\Laravel\Derivation\FrameworkCallDerivation;
use QaImpact\Adapter\Laravel\Derivation\HintDerivation;
use QaImpact\Adapter\Laravel\Derivation\InertiaDerivation;
use QaImpact\Adapter\Laravel\Derivation\JobDerivation;
use QaImpact\Adapter\Laravel\Derivation\LivewireDerivation;
use QaImpact\Adapter\Laravel\Derivation\MailDerivation;
use QaImpact\Adapter\Laravel\Derivation\ModelEventDerivation;
use QaImpact\Adapter\Laravel\Derivation\RouteEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\ScheduleEntryPoints;
use QaImpact\Adapter\Laravel\Derivation\ScopeDerivation;
use QaImpact\Adapter\Laravel\Derivation\ScriptDerivation;
use QaImpact\Adapter\Laravel\Derivation\ViewDerivation;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Php\PhpAnalysisFeatures;

/**
 * What the Laravel adapter adds (ADR 0002). Laravel has no areas, and its components are the
 * Composer packages. Stage L3 declares the HTTP entry points, L4 the console, and L5 queued jobs
 * and the edges of the container, jobs and events; L6 views, Livewire and Inertia; L7 Filament.
 */
final class LaravelDescriptor
{
    public static function create(): AdapterDescriptor
    {
        return new AdapterDescriptor(
            adapter: 'laravel',
            entryPointKinds: [
                // ep:route:<METHOD>:<uri>. The definition (middleware, name, domain) is its `via`, so a
                // change of the middleware alone makes the route `changed`.
                new EntryPointKind('route', 'route', 10, true, SelectorSyntax::MethodPath, '"METHOD /uri" or "/uri", e.g. "GET /users/{user}"', compareDefinition: true),
                // ep:route_group:global|web|api|…: every route of a middleware group (D18). Its
                // definition is the group's middleware, so adding or removing one makes it `changed`.
                new EntryPointKind('route_group', 'route group', 20, false, SelectorSyntax::Name, 'web', specialNames: ['global' => 'every route', 'web' => 'every web route', 'api' => 'every API route'], compareDefinition: true),
                // ep:livewire:<name>: a Livewire component, targeting a class component's __invoke() or the file
                // of a single- or multi-file one; embedded in pages, or a full page of its own.
                // ep:filament:<panel>:<class>: what a Filament panel serves (a resource, its pages, relation
                // managers and widgets, a page, a widget), targeting the class: any of its methods reaches it.
                new EntryPointKind(FilamentDerivation::KIND, 'Filament', 25, true, SelectorSyntax::Name, '"panel:class", e.g. "admin:App\\Filament\\Resources\\OrderResource"', targetsClass: true),
                new EntryPointKind(LivewireDerivation::KIND, 'Livewire component', 30, false, SelectorSyntax::Name, 'counter'),
                // ep:command:<name>: an Artisan command class or Artisan::command() closure. Its definition
                // is the signature, so a change of arguments or options alone makes it `changed`.
                new EntryPointKind(CommandEntryPoints::KIND, 'command', 60, false, SelectorSyntax::Name, 'invoices:send', compareDefinition: true),
                // ep:job:<class>: a queued job (or queued listener), run by a queue worker; it targets its handle().
                new EntryPointKind(JobDerivation::KIND, 'queued job', 65, false, SelectorSyntax::Name, 'App\\Jobs\\SendInvoice'),
                // ep:schedule:command|job|call:<target>: a scheduled task, targeting what it runs. Its
                // definition is when it runs (frequency, constraints) and a command's arguments.
                new EntryPointKind(ScheduleEntryPoints::KIND, 'schedule', 70, true, SelectorSyntax::Name, 'command:invoices:send', compareDefinition: true),
            ],
            edgeKinds: [
                // A controller method → the hooks of the FormRequest Laravel validates before calling it.
                new EdgeKind(RouteEntryPoints::FORM_REQUEST, EdgeRole::Call),
                // A controller method → the route binding methods of a model its URI binds.
                new EdgeKind(RouteEntryPoints::ROUTE_BINDING, EdgeRole::Call),
                // rate_limit:<limiter> → a route whose own throttle middleware counts with it: a route that
                // joins or leaves the limiter seeds it, which reaches the routes that share its counters.
                new EdgeKind(RouteEntryPoints::RATE_LIMIT, EdgeRole::Subscription, comparedAsConfiguration: true),
                // An abstract type → the class the container binds to it (`bind`, `singleton`, `scoped`,
                // contextual, `$bindings`, `#[Bind]`), like Magento's di_preference.
                new EdgeKind(BindingDerivation::KIND, EdgeRole::Binding, comparedAsConfiguration: true),
                // A facade → the class it stands for (its accessor, or a real-time facade's class): a call
                // `Facade::m()` runs that class's m(). Not compared: a changed accessor is a change in the facade's file.
                new EdgeKind(FacadeDerivation::KIND, EdgeRole::Binding),
                // Code that dispatches a job (`Job::dispatch()`, `new Job`) → the method the job runs.
                new EdgeKind(JobDerivation::DISPATCH, EdgeRole::Call),
                // Code that dispatches an event → event:<class or name>.
                new EdgeKind(EventDerivation::DISPATCH, EdgeRole::Call),
                // event:<class or name> → a listener's method, like Magento's observer.
                new EdgeKind(EventDerivation::LISTENER, EdgeRole::Subscription, comparedAsConfiguration: true),
                // event:eloquent.created: <Model> → an observer's method or a model event closure.
                new EdgeKind(ModelEventDerivation::KIND, EdgeRole::Subscription, comparedAsConfiguration: true),
                // Code that creates a mailable or notification → the methods that build it.
                new EdgeKind(MailDerivation::KIND, EdgeRole::Call),
                // A method Laravel calls on the app's object: code that creates an API resource, a
                // rule, a Responsable or an exception → its toArray(), validate(), toResponse(),
                // render() …; a queued job's handle() → its failed(), backoff() …; a model's casts →
                // each cast class's get() and set().
                new EdgeKind(FrameworkCallDerivation::KIND, EdgeRole::Call),
                // Model::active() → Model::scopeActive(), the local scope that runs.
                new EdgeKind(ScopeDerivation::KIND, EdgeRole::Call),
                // Code that renders a view → file:<its Blade template>.
                new EdgeKind(ViewDerivation::VIEW, EdgeRole::Call),
                // A template → the layout it @extends.
                new EdgeKind(ViewDerivation::LAYOUT, EdgeRole::Call),
                // A template → a template it @includes.
                new EdgeKind(ViewDerivation::INCLUDE, EdgeRole::Call),
                // A template → an anonymous component's template (<x-alert>, @component).
                new EdgeKind(ViewDerivation::COMPONENT, EdgeRole::Call),
                // A template → a class component's render() and constructor.
                new EdgeKind(ViewDerivation::COMPONENT_CLASS, EdgeRole::Call),
                // A template → the Livewire component it embeds (<livewire:counter />, @livewire('counter')).
                new EdgeKind(LivewireDerivation::COMPONENT, EdgeRole::Call),
                // A class component's __invoke() → render() and its public methods, which a request may run.
                new EdgeKind(LivewireDerivation::METHOD, EdgeRole::Call),
                // Code that renders an Inertia page → file:<the page> (resources/js/Pages/X.vue).
                new EdgeKind(InertiaDerivation::KIND, EdgeRole::Call),
                // A front-end file → a file it imports; a template → a file it loads with @vite.
                new EdgeKind(ScriptDerivation::KIND, EdgeRole::Call),
                // A Filament resource page → its resource, whose form and table it shows: it may run any member.
                new EdgeKind(FilamentDerivation::RESOURCE, EdgeRole::Creates),
            ],
            areas: [],
            componentNoun: 'package',
            componentPattern: '^[a-z0-9*_.-]+\/[a-z0-9*_.-]+$',
            componentExample: 'acme/billing',
            hintIssueCodes: [...HintDerivation::CODES, ViewDerivation::DYNAMIC],
            phpFeatures: new PhpAnalysisFeatures(namedClosures: true, containerResolution: true, eloquentScopes: true),
            // view: "posts.show", "posts.*", "blog::post" (the app's override or the package's), "Users/Show" (an Inertia page)
            viewPaths: [
                'resources/views/{name}.blade.php',
                'resources/views/{name}.php',
                'resources/js/Pages/{name}.*',
                'resources/js/pages/{name}.*',
                'resources/views/vendor/{namespace}/{name}.blade.php',
                '*/{namespace}/*/{name}.blade.php',
            ],
        );
    }
}
