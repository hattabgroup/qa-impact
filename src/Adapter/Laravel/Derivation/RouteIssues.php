<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\ComposerFacts;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

/**
 * What the static reading of routes missed, so a report says so instead of listing fewer routes
 * in silence:
 *
 *   route_uri_dynamic         a route (or resource) whose URI or prefix is computed: no entry point
 *   route_middleware_dynamic  a route whose middleware is partly computed: its `via` may miss a change
 *   route_action_unresolved   a route whose action can't be read, or whose controller is not in the index
 *   route_macro               a `Route::` call that is no router method: a macro, or a package's (`Route::auth()`)
 *   route_file_not_loaded     a file of routes nothing loads, a loader whose path is computed, or a
 *                             loader of a file the snapshot lacks
 *   package_routes_not_read   a package Laravel discovers (`extra.laravel.providers`) whose providers
 *                             are not in the index (vendor/ not indexed): routes they register are unknown
 *
 * One issue per declaration: a resource's routes share theirs.
 */
final class RouteIssues
{
    /**
     * @return list<Issue>
     */
    public static function derive(SnapshotView $view, RouteTable $table): array
    {
        $issues = [];
        $controllers = [];
        foreach ($table->routes as $route) {
            $at = $route->path . ':' . $route->line;
            $what = $route->methodList() . ('' === $route->uri ? '' : ' /' . ltrim($route->uri, '/'));
            if ($route->has('uri_dynamic')) {
                $issues['uri ' . $at] ??= new Issue('route_uri_dynamic', $at, \sprintf('The URI of the %s route at %s is computed (a variable or a call in it or its group prefix), so it has no entry point.', $route->methodList(), $at), $route->path, $route->line);
            }
            if ($route->has('middleware_dynamic')) {
                $issues['middleware ' . $at] ??= new Issue('route_middleware_dynamic', $at, \sprintf('Some middleware of the route %s at %s is computed; a change to it alone may not mark the route changed.', $what, $at), $route->path, $route->line);
            }
            if (RouteAction::UNRESOLVED === $route->action->type) {
                // Without an action or middleware of its own, the route has nothing to trace to: no entry point.
                $own = array_filter($route->middleware, static fn(RouteMiddleware $m): bool => null === $m->group && null !== $m->class);
                $issues['action ' . $at] ??= new Issue('route_action_unresolved', $at, \sprintf('The action of the route %s at %s can\'t be read statically; %s', $what, $at, [] === $own ? 'it has no middleware of its own either, so it has no entry point (its groups\' middleware is traced through their route_group entry points).' : 'only its middleware is traced.'), $route->path, $route->line);
            } elseif (null !== $route->action->class) {
                $controllers[SymbolId::classLike($route->action->class)->key] ??= [$route, $what];
            }
        }
        $issues = [...$issues, ...self::controllerMiddleware($view, $table)];
        $declared = $view->declared(array_map('strval', array_keys($controllers)));
        foreach ($controllers as $key => [$route, $what]) {
            if (!isset($declared[$key])) {
                $class = (string) $route->action->class;
                $issues['controller ' . $key] = new Issue('route_action_unresolved', $class, \sprintf('%s, the controller of the route %s, is not in the index (a package\'s controller with vendor/ not indexed, or a typo); a change to it reaches no route.', $class, $what), $route->path, $route->line);
            }
        }

        $loaded = array_fill_keys($table->loaded, true);
        foreach ($view->configFacts([LaravelFacts::ROUTE_MACRO]) as ['path' => $path, 'fact' => $fact]) {
            if (isset($loaded[$path])) {
                $call = 'Route::' . $fact->subject . '()';
                $issues['macro ' . $path . ':' . $fact->line] = new Issue('route_macro', $call, \sprintf('%s at %s:%d is not a router method (a macro, or a package\'s); the routes it registers are not read.', $call, $path, $fact->line), $path, $fact->line);
            }
        }

        foreach ($table->unloaded as ['path' => $path, 'line' => $line]) {
            $issues['file ' . $path] = new Issue('route_file_not_loaded', $path, \sprintf('%s declares routes, but no withRouting(), RouteServiceProvider, loadRoutesFrom() or require that the adapter reads loads it; its routes have no entry points.', $path), $path, $line);
        }
        foreach ($table->dynamicLoaders as ['path' => $path, 'line' => $line]) {
            $issues['loader ' . $path . ':' . $line] = new Issue('route_file_not_loaded', $path . ':' . $line, \sprintf('The file of routes loaded at %s:%d has a computed path; its routes are not read.', $path, $line), $path, $line);
        }
        foreach ($table->inferredLoaders as ['path' => $path, 'line' => $line, 'pattern' => $pattern, 'files' => $files]) {
            $issues['inferred ' . $path . ':' . $line] = new Issue('route_file_inferred', $path . ':' . $line, \sprintf('The file of routes loaded at %s:%d has a computed path, read as %s: the routes of %s are read, with inferred entry points.', $path, $line, $pattern, implode(', ', $files)), $path, $line);
        }
        foreach ($table->missing as ['path' => $path, 'line' => $line, 'file' => $file]) {
            $issues['missing ' . $path . ':' . $line] = new Issue('route_file_not_loaded', $file, \sprintf('%s:%d loads %s, which is not in the index (excluded, generated, or not committed); its routes are not read.', $path, $line, $file), $path, $line);
        }

        return [...array_values($issues), ...self::packages($view)];
    }

    /**
     * @return list<Issue>
     */
    private static function packages(SnapshotView $view): array
    {
        $facts = $view->configFacts([ComposerFacts::PACKAGE, ComposerFacts::DONT_DISCOVER]);
        $skipped = [];
        foreach ($facts as ['fact' => $fact]) {
            if (ComposerFacts::DONT_DISCOVER === $fact->type) {
                $skipped[$fact->subject] = true;
            }
        }
        if (isset($skipped['*'])) {
            return [];
        }
        $packages = [];
        $keys = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            $providers = \is_array($fact->data['providers'] ?? null) ? array_values(array_filter($fact->data['providers'], 'is_string')) : [];
            if (ComposerFacts::PACKAGE === $fact->type && [] !== $providers && !isset($skipped[$fact->subject])) {
                $packages[] = [$fact, $path, $providers];
                foreach ($providers as $provider) {
                    $keys[] = SymbolId::classLike($provider)->key;
                }
            }
        }
        $declared = $view->declared($keys);
        $issues = [];
        foreach ($packages as [$fact, $path, $providers]) {
            $indexed = array_filter($providers, static fn(string $p): bool => isset($declared[SymbolId::classLike($p)->key]));
            if ([] === $indexed) {
                $issues[] = new Issue('package_routes_not_read', $fact->subject, \sprintf('%s has service providers Laravel discovers (%s) that are not in the index; routes they register have no entry points. Index vendor/ to read them.', $fact->subject, implode(', ', $providers)), $path, $fact->line);
            }
        }

        return $issues;
    }

    /**
     * Middleware a controller declares that can't be read, once per declaration (not per route).
     *
     * @return array<string, Issue>
     */
    private static function controllerMiddleware(SnapshotView $view, RouteTable $table): array
    {
        $controllers = [];
        foreach ($table->routes as $route) {
            if ($route->has('controller_middleware_dynamic') && null !== $route->action->class) {
                $controllers[strtolower($route->action->class)] = true;
            }
        }
        $issues = [];
        foreach ([] === $controllers ? [] : $view->configFacts([LaravelFacts::CONTROLLER_MIDDLEWARE]) as ['path' => $path, 'fact' => $fact]) {
            if ($fact->bool('dynamic') && isset($controllers[strtolower($fact->subject)])) {
                $at = $path . ':' . $fact->line;
                $issues['controller middleware ' . $at] = new Issue('route_middleware_dynamic', $at, \sprintf('Middleware that %s declares at %s is computed; a change to it alone may not mark the controller\'s routes changed.', $fact->subject, $at), $path, $fact->line);
            }
        }

        return $issues;
    }
}
