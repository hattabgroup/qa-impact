<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\Data\FrameworkDefaults;
use QaImpact\Adapter\Laravel\Extractor\RouteContext;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Adapter\Laravel\LaravelVersion;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;

/**
 * The routes of a snapshot, from LaravelPhpExtractor's facts, without booting the app (D19).
 *
 * Loading starts at the boot files: bootstrap/app.php, and any file whose route declarations are
 * inside a class (a RouteServiceProvider, a package's provider). A file of routes they load
 * (`withRouting`, `group(<file>)`, `loadRoutesFrom()`) is read with the loader's prefix, name
 * prefix, middleware, domain and namespace, and the files it loads in turn (`require`,
 * `group(<file>)`) with both. A route registered twice for the same methods, domain and URI keeps
 * the last one, as Laravel's RouteCollection does.
 *
 * A loader whose path is computed but has a literal shape (`base_path(sprintf('routes/%s.base.php',
 * $type))`, recorded as the glob `routes/*.base.php`) loads every file of the snapshot that matches,
 * except the files another loader names (v0.2 stage L10.1). Their routes are flagged
 * `file_inferred`, and their entry points are inferred.
 */
final class RouteDerivation
{
    /** The registrations that take every verb of Router::$verbs */
    private const array ALL_VERBS = ['any', 'redirect', 'permanentredirect'];
    private const string HEALTH_CHECK = 'Illuminate\Foundation\Http\HealthCheck';

    /** withRouting keys that load no HTTP routes */
    private const array NOT_HTTP = ['commands', 'channels', 'pages'];

    private const array FLAGS = ['uri_dynamic', 'name_dynamic', 'middleware_dynamic', 'methods_dynamic', 'action_dynamic'];

    /** @var array<string, true> the files loaders name with a literal path: a glob doesn't load them */
    private array $named = [];

    /** @var list<array{path: string, line: int, pattern: string, files: list<string>}> */
    private array $inferredLoaders = [];

    /** @var array<string, list<ConfigFact>> route, resource and route file facts by path */
    private array $byPath = [];

    /** @var array<string, list<ConfigFact>> controller middleware facts by class (lower case) */
    private array $controllerMiddleware = [];

    /** @var array<string, Route> by methods, domain and URI */
    private array $routes = [];

    /** @var array<string, true> */
    private array $loaded = [];

    /** @var list<array{path: string, line: int}> */
    private array $dynamicLoaders = [];

    /** @var list<array{path: string, line: int, file: string}> */
    private array $missing = [];

    /**
     * @param array<string, true> $paths the files of the snapshot
     */
    private function __construct(
        private readonly MiddlewareResolver $middleware,
        private readonly array $paths,
        /** FrameworkDefaults::major(): 11–13 */
        private readonly int $major,
    ) {}

    public static function derive(SnapshotView $view): RouteTable
    {
        return self::fromFacts(
            $view->configFacts([LaravelFacts::ROUTE, LaravelFacts::RESOURCE, LaravelFacts::ROUTE_FILE, LaravelFacts::MIDDLEWARE, LaravelFacts::MIDDLEWARE_ALIAS, LaravelFacts::CONTROLLER_MIDDLEWARE]),
            LaravelVersion::of($view)->major,
            array_fill_keys($view->paths(), true),
        );
    }

    /**
     * @param list<array{path: string, fact: ConfigFact}> $facts in (path, line) order
     * @param array<string, true>                          $paths the files of the snapshot
     */
    public static function fromFacts(array $facts, ?int $major, array $paths): RouteTable
    {
        $derivation = new self(MiddlewareResolver::fromFacts($facts, $major), $paths, FrameworkDefaults::major($major));
        $boot = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            if (LaravelFacts::CONTROLLER_MIDDLEWARE === $fact->type) {
                $derivation->controllerMiddleware[strtolower($fact->subject)][] = $fact;
            } elseif (\in_array($fact->type, [LaravelFacts::ROUTE, LaravelFacts::RESOURCE, LaravelFacts::ROUTE_FILE], true)) {
                $derivation->byPath[$path][] = $fact;
                if (LaravelFacts::ROUTE_FILE === $fact->type && !$fact->bool('path_dynamic')) {
                    $derivation->named[$fact->subject] = true;
                }
                if ('bootstrap/app.php' === $path || '' !== $fact->string('class')) {
                    $boot[$path] = true;
                }
            }
        }
        foreach (array_keys($boot) as $path) {
            $derivation->load((string) $path, new LoaderContext(), []);
        }
        $unloaded = [];
        foreach ($derivation->byPath as $path => $pathFacts) {
            $declares = array_values(array_filter($pathFacts, static fn(ConfigFact $f): bool => LaravelFacts::ROUTE_FILE !== $f->type));
            if (!isset($derivation->loaded[$path]) && [] !== $declares) {
                $unloaded[] = ['path' => (string) $path, 'line' => $declares[0]->line];
            }
        }
        $routes = array_values($derivation->routes);
        usort($routes, static fn(Route $a, Route $b): int => [$a->path, $a->line] <=> [$b->path, $b->line]);

        $loaded = array_map('strval', array_keys($derivation->loaded));
        sort($loaded);

        return new RouteTable($routes, $derivation->middleware, $unloaded, $derivation->dynamicLoaders, $derivation->missing, $loaded, $derivation->inferredLoaders);
    }

    /**
     * @param list<array{path: string, line: int}> $chain the loaders that led here
     */
    private function load(string $path, LoaderContext $context, array $chain): void
    {
        $this->loaded[$path] = true;
        foreach ($this->byPath[$path] ?? [] as $fact) {
            match ($fact->type) {
                LaravelFacts::ROUTE => $this->route($path, $fact, $context, $chain),
                LaravelFacts::RESOURCE => $this->resource($path, $fact, $context, $chain),
                default => $this->routeFile($path, $fact, $context, $chain),
            };
        }
    }

    /**
     * @param list<array{path: string, line: int}> $chain
     */
    private function routeFile(string $path, ConfigFact $fact, LoaderContext $context, array $chain): void
    {
        if (\in_array($fact->name, self::NOT_HTTP, true)) {
            return;
        }
        $at = ['path' => $path, 'line' => $fact->line];
        if ($fact->bool('path_dynamic')) {
            $pattern = $fact->string('path_pattern');
            $files = '' === $pattern ? [] : array_values(array_filter(
                array_map('strval', array_keys($this->paths)),
                fn(string $file): bool => fnmatch($pattern, $file, \FNM_PATHNAME) && !isset($this->named[$file]) && $file !== $path && !\in_array($file, array_column($chain, 'path'), true),
            ));
            sort($files);
            if ([] === $files) {
                $this->dynamicLoaders[] = $at;

                return;
            }
            $this->inferredLoaders[] = [...$at, 'pattern' => $pattern, 'files' => $files];
            foreach ($files as $file) {
                $this->load($file, $context->merge([...$fact->data, 'file_inferred' => true]), [...$chain, $at]);
            }
        } elseif (!isset($this->paths[$fact->subject])) {
            $this->missing[] = [...$at, 'file' => $fact->subject];
        } elseif ($fact->subject !== $path && !\in_array($fact->subject, array_column($chain, 'path'), true)) {
            $this->load($fact->subject, $context->merge($fact->data), [...$chain, $at]);
        }
    }

    /**
     * @param list<array{path: string, line: int}> $chain
     */
    private function route(string $path, ConfigFact $fact, LoaderContext $context, array $chain): void
    {
        $action = RouteAction::fromData(\is_array($fact->data['action'] ?? null) ? $fact->data['action'] : [], $context->namespace);
        $methods = self::strings($fact->data['methods'] ?? []);
        if ($this->major >= 13) {
            // Laravel 13 adds QUERY to Router::$verbs, which any() and the redirects register, and
            // registers the health route with an invokable class instead of a closure.
            if (\in_array(strtolower($fact->subject), self::ALL_VERBS, true)) {
                $methods[] = 'QUERY';
            }
            if (RouteAction::HEALTH === $action->type) {
                $action = RouteAction::health(self::HEALTH_CHECK);
            }
        }
        $this->add(new Route(
            $methods,
            $this->uri($fact, $context, $fact->value),
            self::name($context->name . $fact->name),
            self::domain($fact) ?? $context->domain,
            $action,
            $this->middleware->resolve(
                [...$context->middleware, ...self::strings($fact->data['middleware'] ?? [])],
                $this->controllerMiddleware($action),
                [...$context->withoutMiddleware, ...self::strings($fact->data['without_middleware'] ?? [])],
            ),
            $path,
            $fact->line,
            $chain,
            $this->withControllerFlags($this->flags($fact, $context), $action),
        ));
    }

    /**
     * @param list<array{path: string, line: int}> $chain
     */
    private function resource(string $path, ConfigFact $fact, LoaderContext $context, array $chain): void
    {
        [$routes, $optionsDynamic] = ResourceRoutes::expand($fact->subject, $fact->name, \is_array($fact->data['options'] ?? null) ? $fact->data['options'] : []);
        $flags = $this->flags($fact, $context);
        if ($optionsDynamic) {
            $flags[] = 'options_dynamic';
        }
        $prefix = $fact->string('prefix');
        foreach ($routes as $route) {
            $action = '' === $fact->value ? RouteAction::unresolved() : RouteAction::controller($fact->value, $route['action']);
            $this->add(new Route(
                $route['methods'],
                $this->uri($fact, $context, RouteContext::joinUri($prefix, $route['uri'])),
                self::name($context->name . $fact->string('name_prefix') . $route['name']),
                self::domain($fact) ?? $context->domain,
                $action,
                $this->middleware->resolve(
                    [...$context->middleware, ...self::strings($fact->data['middleware'] ?? [])],
                    $this->controllerMiddleware($action),
                    [...$context->withoutMiddleware, ...self::strings($fact->data['without_middleware'] ?? [])],
                ),
                $path,
                $fact->line,
                $chain,
                $this->withControllerFlags($flags, $action),
            ));
        }
    }

    private function add(Route $route): void
    {
        $key = $route->has('uri_dynamic') ? $route->path . ':' . $route->line . ':' . \count($this->routes) : $route->methodList() . ' ' . $route->domain . '/' . $route->uri;
        $this->routes[$key] = $route;
    }

    private function uri(ConfigFact $fact, LoaderContext $context, string $uri): string
    {
        return $fact->bool('uri_dynamic') || $context->uriDynamic ? '' : RouteContext::joinUri($context->prefix, $uri);
    }

    /**
     * The middleware the action's controller declares for the action's method (Laravel's
     * Route::controllerMiddleware()): the class's, and the method's own attributes.
     *
     * @return list<string>
     */
    private function controllerMiddleware(RouteAction $action): array
    {
        if (null === $action->class || null === $action->method) {
            return [];
        }
        $middleware = [];
        foreach ($this->controllerMiddleware[strtolower($action->class)] ?? [] as $fact) {
            $only = self::strings($fact->data['only'] ?? []);
            $except = self::strings($fact->data['except'] ?? []);
            if (('' === $fact->name || $fact->name === $action->method)
                && ([] === $only || \in_array($action->method, $only, true))
                && !\in_array($action->method, $except, true)
                && '' !== $fact->value) {
                $middleware[] = $fact->value;
            }
        }

        return $middleware;
    }

    /** Whether the controller declares middleware for the action that can't be read (a computed value). */
    private function controllerMiddlewareDynamic(RouteAction $action): bool
    {
        if (null === $action->class || null === $action->method) {
            return false;
        }
        foreach ($this->controllerMiddleware[strtolower($action->class)] ?? [] as $fact) {
            if ('' === $fact->value && ('' === $fact->name || $fact->name === $action->method)
                && ([] === ($only = self::strings($fact->data['only'] ?? [])) || \in_array($action->method, $only, true))
                && !\in_array($action->method, self::strings($fact->data['except'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $flags
     *
     * @return list<string>
     */
    private function withControllerFlags(array $flags, RouteAction $action): array
    {
        return $this->controllerMiddlewareDynamic($action) ? [...$flags, 'controller_middleware_dynamic'] : $flags;
    }

    /**
     * @return list<string>
     */
    private function flags(ConfigFact $fact, LoaderContext $context): array
    {
        $flags = array_values(array_filter(self::FLAGS, static fn(string $flag): bool => $fact->bool($flag)));
        foreach ($context->flags() as $flag) {
            if (!\in_array($flag, $flags, true)) {
                $flags[] = $flag;
            }
        }

        return $flags;
    }

    private static function name(string $name): ?string
    {
        return '' === $name ? null : $name;
    }

    private static function domain(ConfigFact $fact): ?string
    {
        $domain = $fact->data['domain'] ?? null;

        return \is_string($domain) ? $domain : null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return \is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
