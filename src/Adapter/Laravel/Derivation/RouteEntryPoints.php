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
 *   rate_limit     rate_limit:<limiter> → the route (its id), for each route whose own throttle
 *                  middleware counts requests with others' (compared as configuration)
 *
 * A route also targets, inferred, the pages that send it a request that changes something
 * (`form.post(route('users.store'))`, `<form action="{{ route(…) }}">`, LaravelFacts::REQUEST): a
 * change in the page may change what it sends. And the counters of its own throttle middleware,
 * `rate_limit:<limiter>`: `throttle:10,1` and `throttle:60,1` count together per user or IP in
 * `rate_limit:throttle` (Laravel keys them by the prefix, here none), `throttle:60,1,embeds` in
 * `rate_limit:throttle:embeds`, and `throttle:login` in the named limiter's `rate_limit:login`. A route that joins or leaves a limiter changes how
 * often the others are throttled: the `rate_limit` edges seed the limiter, which reaches them. A
 * throttle from a middleware group (`throttle:api` in `api`) is left out: every route of the group
 * shares it, so each new route would reach them all.
 *
 * A middleware class the snapshot declares without a `handle()` (it overrides only what the
 * framework's handle() calls) is reached through each of its methods instead, as inferred.
 * Routes whose URI can't be read have no entry point (an issue says so, L3.5).
 */
final class RouteEntryPoints
{
    public const string FORM_REQUEST = 'form_request';
    public const string ROUTE_BINDING = 'route_binding';
    public const string RATE_LIMIT = 'rate_limit';

    private const array THROTTLES = ['illuminate\routing\middleware\throttlerequests' => true, 'illuminate\routing\middleware\throttlerequestswithredis' => true];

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

    /** @var array<string, array<string, true>> route name, or "METHOD uri" for a literal URL → the pages that send it a request */
    private array $requests = [];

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

    /**
     * The counters a route's own throttle middleware uses, as Laravel's ThrottleRequests keys them:
     * `rate_limit:<name>` for a named limiter (`throttle:login`), `rate_limit:throttle` for a number
     * of attempts (`throttle:60,1`), `rate_limit:throttle:<prefix>` with a prefix
     * (`throttle:60,1,embeds`); and the middleware as written.
     *
     * @return array{SymbolId, string}|null
     */
    public static function rateLimiter(Route $route): ?array
    {
        foreach ($route->middleware as $m) {
            if (null !== $m->group || null === $m->class || !isset(self::THROTTLES[strtolower(ltrim($m->class, '\\'))])) {
                continue;
            }
            $parameters = array_map('trim', explode(',', $m->parameters));
            $named = 1 === \count($parameters) && '' !== $parameters[0] && !is_numeric($parameters[0]);
            $key = 'rate_limit:' . ($named ? $parameters[0] : 'throttle' . ('' === ($parameters[2] ?? '') ? '' : ':' . $parameters[2]));

            return [SymbolId::fromStored($key, $key), $m->name];
        }

        return null;
    }

    /**
     * The pages that send the route a request: by its name, or by a literal URL equal to its URI.
     *
     * @return list<string>
     */
    private function pages(Route $route): array
    {
        $pages = null === $route->name ? [] : $this->requests[$route->name] ?? [];
        foreach (array_diff($route->methods, ['HEAD', 'GET']) as $method) {
            $pages += $this->requests[$method . ' ' . trim($route->uri, '/')] ?? [];
        }
        $pages = array_map('strval', array_keys($pages));
        sort($pages, \SORT_STRING);

        return $pages;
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

        foreach ($this->view->configFacts([LaravelFacts::REQUEST]) as ['path' => $path, 'fact' => $fact]) {
            $verb = strtoupper($fact->name);
            $key = true === ($fact->data['url'] ?? null) ? $verb . ' ' . trim($fact->value, '/') : $fact->value;
            $this->requests[$key][$path] = true;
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
            foreach ($this->pages($route) as $page) {
                $targets[] = [SymbolId::file($page), Strength::Inferred];
            }
            $limiter = self::rateLimiter($route);
            if (null !== $limiter) {
                $targets[] = [$limiter[0], Strength::Inferred];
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
        foreach ($table->routes as $route) {
            $id = self::id($route);
            $limiter = self::rateLimiter($route);
            if (null !== $id && null !== $limiter) {
                $edges[$limiter[0]->key . "\0" . $id . "\0" . self::RATE_LIMIT] ??= new DerivedEdge($limiter[0], SymbolId::fromStored($id, $id), self::RATE_LIMIT, Strength::Inferred, $limiter[1], '*', $route->path, $route->line);
            }
        }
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
