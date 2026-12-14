<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * The entry points and edges of a RouteTable:
 *
 *   ep:route:<METHOD>:/<uri>        the action, and the `handle()` of each middleware the route (or
 *                                   its controller) names; a group's middleware is the group's entry
 *                                   point instead. METHOD is the route's first method (HEAD aside),
 *                                   or ANY for `any`. The definition (methods, name, domain, the
 *                                   route's middleware and groups) is the `via`, so a change of the
 *                                   middleware alone makes the route `changed`.
 *   ep:route_group:<group>          the middleware of a group some route uses, and `global` (D18):
 *                                   "every web route" instead of each of them
 *
 *   form_request   action → the hooks of a FormRequest parameter Laravel validates before the call
 *   route_binding  action → the route binding methods of a model parameter its URI binds
 *
 * A middleware class the snapshot declares without a `handle()` (it overrides only what the
 * framework's handle() calls) is reached through each of its methods instead, as inferred.
 * Routes whose URI can't be read have no entry point (an issue says so, L3.5).
 */
final class RouteEntryPoints
{
    public const string FORM_REQUEST = 'form_request';
    public const string ROUTE_BINDING = 'route_binding';

    private const array VERBS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private const string FORM_REQUEST_CLASS = 'illuminate\foundation\http\formrequest';

    /** The FormRequest methods Laravel calls when it resolves one (ValidatesWhenResolvedTrait, FormRequest). */
    private const array FORM_REQUEST_HOOKS = ['authorize', 'rules', 'prepareForValidation', 'validationData', 'withValidator', 'after', 'messages', 'attributes', 'passedValidation', 'failedValidation', 'failedAuthorization'];

    /** The model methods implicit binding calls (ImplicitRouteBinding, Model). */
    private const array BINDING_HOOKS = ['resolveRouteBinding', 'resolveChildRouteBinding', 'resolveRouteBindingQuery', 'resolveSoftDeletableRouteBinding', 'getRouteKeyName'];

    /** @var array<string, list<array{SymbolId, Strength}>> middleware class (lower case) → its targets */
    private array $middlewareTargets = [];

    /** @var array<string, string> class key → parent class key */
    private array $parents = [];

    /** @var array<string, string> class key → display */
    private array $classes = [];

    /** @var array<string, list<array{string, string}>> "class::method" (lower case) → class-typed parameters */
    private array $parameters = [];

    private function __construct(private readonly SnapshotView $view, private readonly ?ViewFiles $views, private readonly ?LivewireComponents $livewire, private readonly ?InertiaDerivation $pages) {}

    public static function derive(SnapshotView $view, RouteTable $table, ?ViewFiles $views = null, ?LivewireComponents $livewire = null, ?InertiaDerivation $pages = null): DerivedFacts
    {
        $derivation = new self($view, $views, $livewire, $pages);
        $derivation->load($table);
        $entryPoints = [...$derivation->routes($table), ...$derivation->groups($table)];
        usort($entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$a->id, $a->target->key] <=> [$b->id, $b->target->key]);

        return new DerivedFacts($derivation->edges($table), $entryPoints);
    }

    /** The METHOD part of a route's entry point id. */
    public static function method(Route $route): string
    {
        $methods = array_values(array_diff($route->methods, ['HEAD']));
        if ([] === array_diff(self::VERBS, $methods)) {
            return 'ANY';
        }

        return $methods[0] ?? 'GET';
    }

    /** A route's entry point id; null when its URI can't be read. */
    public static function id(Route $route): ?string
    {
        return $route->has('uri_dynamic') ? null : 'ep:route:' . self::method($route) . ':/' . ('/' === $route->uri ? '' : $route->uri);
    }

    /** What a route is defined as besides its URI and action: compared between the revisions. */
    public static function via(Route $route): string
    {
        $middleware = [];
        foreach ($route->middleware as $m) {
            $middleware[$m->group ?? $m->resolved()] = true;
        }
        $parts = ['methods ' . $route->methodList()];
        if (null !== $route->name) {
            $parts[] = 'name ' . $route->name;
        }
        if (null !== $route->domain) {
            $parts[] = 'domain ' . $route->domain;
        }
        if ([] !== $middleware) {
            $parts[] = 'middleware ' . implode(', ', array_keys($middleware));
        }

        return implode('; ', $parts);
    }

    /** The class hierarchy, the parameters, and which middleware classes declare handle(). */
    private function load(RouteTable $table): void
    {
        foreach ($this->view->edgesOfKinds(['extends']) as $edge) {
            $this->parents[$edge['src_key']] ??= $edge['dst_key'];
            $this->classes[$edge['src_key']] ??= $edge['src_display'];
            $this->classes[$edge['dst_key']] ??= $edge['dst_display'];
        }
        foreach ($this->view->configFacts([LaravelFacts::PARAMETERS]) as ['fact' => $fact]) {
            $list = [];
            foreach (\is_array($fact->data['parameters'] ?? null) ? $fact->data['parameters'] : [] as $parameter) {
                if (\is_array($parameter) && \is_string($parameter[0] ?? null) && \is_string($parameter[1] ?? null)) {
                    $list[] = [$parameter[0], $parameter[1]];
                }
            }
            $this->parameters[strtolower($fact->subject . '::' . $fact->name)] = $list;
        }

        $classes = [];
        foreach ($table->routes as $route) {
            foreach ($route->middleware as $m) {
                null === $m->class ? null : $classes[strtolower($m->class)] = $m->class;
            }
        }
        foreach ($table->middleware->globalMiddleware() as $m) {
            null === $m->class ? null : $classes[strtolower($m->class)] = $m->class;
        }
        $keys = [];
        foreach ($classes as $class) {
            array_push($keys, SymbolId::classLike($class)->key, SymbolId::method($class, 'handle')->key, SymbolId::method($class, 'terminate')->key);
        }
        $declared = $this->view->declared($keys);
        foreach ($classes as $lower => $class) {
            $handle = SymbolId::method($class, 'handle');
            $terminate = SymbolId::method($class, 'terminate');
            if (isset($declared[SymbolId::classLike($class)->key]) && !isset($declared[$handle->key])) {
                $targets = array_map(static fn(array $s): array => [SymbolId::fromStored($s['key'], $s['display']), Strength::Inferred], $this->view->symbolsWithPrefix($lower . '::', ['method']));
            } else {
                $targets = [[$handle, Strength::Proven], ...isset($declared[$terminate->key]) ? [[$terminate, Strength::Proven]] : []];
            }
            $this->middlewareTargets[$lower] = $targets;
        }
    }

    /**
     * @return list<EntryPoint>
     */
    private function routes(RouteTable $table): array
    {
        $entryPoints = [];
        $seen = [];
        foreach ($table->routes as $route) {
            $id = self::id($route);
            if (null === $id) {
                continue;
            }
            $targets = [];
            $action = $route->action->symbol();
            if (null !== $action) {
                $targets[] = [SymbolId::fromDisplay(str_starts_with($action, 'closure:') ? $action : $action . '()'), Strength::Proven];
            } elseif (RouteAction::VIEW === $route->action->type && null !== ($file = $this->views?->resolve((string) $route->action->target))) {
                // Route::view('/about', 'pages.about') renders the template.
                $targets[] = [SymbolId::file($file), Strength::Proven];
            } elseif (RouteAction::LIVEWIRE === $route->action->type && null !== ($component = $this->livewire?->resolve((string) $route->action->target))) {
                // Route::livewire('/posts/create', 'pages::post.create'): a full-page component.
                $targets[] = [LivewireComponents::target($component), Strength::Proven];
            } elseif (RouteAction::INERTIA === $route->action->type && null !== ($page = $this->pages?->resolve((string) $route->action->target))) {
                // Route::inertia('/about', 'About') renders the page.
                $targets[] = [SymbolId::file($page), Strength::Proven];
            }
            foreach ($route->middleware as $m) {
                if (null === $m->group && null !== $m->class) {
                    array_push($targets, ...$this->middlewareTargets[strtolower($m->class)] ?? []);
                }
            }
            $via = self::via($route);
            $location = new SourceLocation($this->view->commit, $route->path, $route->line);
            foreach ($targets as [$target, $strength]) {
                // A route from a file a computed path matches may not be registered: inferred.
                $strength = $route->has('file_inferred') ? Strength::Inferred : $strength;
                // A route registered twice for the same entry point (GET /x and GET|POST /x) keeps the first.
                if (!isset($seen[$id . "\0" . $target->key])) {
                    $seen[$id . "\0" . $target->key] = true;
                    $entryPoints[] = new EntryPoint($id, 'route', '*', $target, $strength, $via, '', $location);
                }
            }
        }

        return $entryPoints;
    }

    /**
     * @return list<EntryPoint>
     */
    private function groups(RouteTable $table): array
    {
        $used = [];
        foreach ($table->routes as $route) {
            $used['global'] ??= ['path' => $route->path, 'line' => $route->line];
            foreach ($route->middleware as $m) {
                if (null !== $m->group) {
                    $used[$m->group] ??= ['path' => $route->path, 'line' => $route->line];
                }
            }
        }
        $entryPoints = [];
        foreach ($used as $group => $firstRoute) {
            $group = (string) $group;
            $members = 'global' === $group ? $table->middleware->globalMiddleware() : $table->middleware->group($group);
            $at = $table->middleware->locations['global' === $group ? '' : $group] ?? $firstRoute;
            $via = 'middleware ' . implode(', ', array_map(static fn(RouteMiddleware $m): string => $m->resolved(), $members));
            $seen = [];
            foreach ($members as $m) {
                foreach (null === $m->class ? [] : $this->middlewareTargets[strtolower($m->class)] ?? [] as [$target, $strength]) {
                    if (!isset($seen[$target->key])) {
                        $seen[$target->key] = true;
                        $entryPoints[] = new EntryPoint('ep:route_group:' . $group, 'route_group', '*', $target, $strength, $via, '', new SourceLocation($this->view->commit, $at['path'], $at['line']));
                    }
                }
            }
        }

        return $entryPoints;
    }

    /**
     * @return list<DerivedEdge>
     */
    private function edges(RouteTable $table): array
    {
        $candidates = [];
        foreach ($table->routes as $route) {
            $action = $route->action;
            $symbol = $action->symbol();
            if (null === $symbol) {
                continue;
            }
            $source = SymbolId::fromDisplay(str_starts_with($symbol, 'closure:') ? $symbol : $symbol . '()');
            $parameters = null !== $action->closure ? $action->parameters : $this->parameters[strtolower((string) $action->class . '::' . $action->method)] ?? [];
            foreach ($parameters as [$name, $class]) {
                $ancestors = $this->ancestors($class);
                if (isset($ancestors[self::FORM_REQUEST_CLASS])) {
                    foreach ($this->hooks($ancestors, self::FORM_REQUEST_HOOKS) as $hook) {
                        $candidates[] = [$source, $hook, self::FORM_REQUEST, 'validates ' . $class, $route];
                    }
                }
                if ([] !== array_intersect_key($ancestors, ClassChain::MODELS) && 1 === preg_match('/\{' . preg_quote($name, '/') . '(?::[^}]*)?\??\}/', $route->uri)) {
                    foreach ($this->hooks($ancestors, self::BINDING_HOOKS) as $hook) {
                        $candidates[] = [$source, $hook, self::ROUTE_BINDING, 'binds {' . $name . '} to ' . $class, $route];
                    }
                }
            }
        }
        $declared = $this->view->declared(array_map(static fn(array $c): string => $c[1]->key, $candidates));
        $edges = [];
        foreach ($candidates as [$source, $target, $kind, $via, $route]) {
            $key = $source->key . "\0" . $target->key . "\0" . $kind;
            if (isset($declared[$target->key]) && !isset($edges[$key])) {
                $edges[$key] = new DerivedEdge($source, $target, $kind, Strength::Inferred, $via, '*', $route->path, $route->line);
            }
        }

        return array_values($edges);
    }

    /**
     * A class and its ancestors, by key → display.
     *
     * @return array<string, string>
     */
    private function ancestors(string $class): array
    {
        $key = SymbolId::classLike($class)->key;
        $ancestors = [$key => ltrim($class, '\\')];
        for ($depth = 0; isset($this->parents[$key]) && $depth < 20 && !isset($ancestors[$this->parents[$key]]); ++$depth) {
            $key = $this->parents[$key];
            $ancestors[$key] = $this->classes[$key] ?? $key;
        }

        return $ancestors;
    }

    /**
     * The hook methods of a class and its ancestors (which are declared is checked later).
     *
     * @param array<string, string> $ancestors
     * @param list<string>          $hooks
     *
     * @return list<SymbolId>
     */
    private function hooks(array $ancestors, array $hooks): array
    {
        $methods = [];
        foreach ($ancestors as $display) {
            foreach ($hooks as $hook) {
                $methods[] = SymbolId::method($display, $hook);
            }
        }

        return $methods;
    }
}
