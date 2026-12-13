<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Exception\InvalidInputException;

/**
 * The statically read routes against `php artisan route:list --json` of the same code (D19):
 * which baseline routes were found (recall), which were missed and whether their code is outside
 * the project (a package's), which were derived but are not in the baseline, and how the matched
 * ones differ in action, name or middleware.
 *
 * Routes match on domain, URI and methods (as a set). Middleware matches when the baseline lists
 * the route's middleware as written (`auth`, the classic Kernel) or with aliases resolved to classes
 * (Laravel 11+); groups stay by name in both, as `route:list` shows them, and an entry the baseline
 * repeats from one of the route's groups is not a difference.
 */
final readonly class RouteListComparison implements \JsonSerializable
{
    /**
     * @param list<array{route: Route, baseline: BaselineRoute}>                                              $matched
     * @param list<array{baseline: BaselineRoute, outside: bool}>                                              $missed
     * @param list<Route>                                                                                       $extra
     * @param list<Route>                                                                                       $unreadable routes whose URI can't be read, not compared
     * @param list<array{route: Route, field: string, baseline: string|list<string>|null, derived: string|list<string>|null}> $differences
     */
    public function __construct(
        public int $baselineCount,
        public array $matched,
        public array $missed,
        public array $extra,
        public array $unreadable,
        public array $differences,
    ) {}

    /**
     * @param list<Route>                    $routes
     * @param list<BaselineRoute>            $baseline
     * @param \Closure(list<string>): array<string, true> $declared which of these classes the project declares
     */
    public static function compare(array $routes, array $baseline, \Closure $declared): self
    {
        $byKey = [];
        $unreadable = [];
        foreach ($routes as $route) {
            if ($route->has('uri_dynamic')) {
                $unreadable[] = $route;
                continue;
            }
            $byKey[self::key($route->domain, $route->methods, $route->uri)][] = $route;
        }

        $matched = [];
        $missedRoutes = [];
        foreach ($baseline as $entry) {
            $key = self::key($entry->domain, $entry->methods, $entry->uri);
            if (isset($byKey[$key]) && [] !== $byKey[$key]) {
                $matched[] = ['route' => array_shift($byKey[$key]), 'baseline' => $entry];
            } else {
                $missedRoutes[] = $entry;
            }
        }
        $extra = array_merge(...array_values($byKey));
        usort($extra, static fn(Route $a, Route $b): int => [$a->uri, $a->methodList()] <=> [$b->uri, $b->methodList()]);

        $classes = array_values(array_unique(array_filter(array_map(static fn(BaselineRoute $e): ?string => $e->actionClass(), $missedRoutes))));
        $known = [] === $classes ? [] : $declared($classes);
        $missed = array_map(static fn(BaselineRoute $e): array => ['baseline' => $e, 'outside' => self::outside($e, $known)], $missedRoutes);

        $differences = [];
        foreach ($matched as ['route' => $route, 'baseline' => $entry]) {
            if ($entry->action !== $route->action->display()) {
                $differences[] = ['route' => $route, 'field' => 'action', 'baseline' => $entry->action, 'derived' => $route->action->display()];
            }
            if ($entry->name !== $route->name) {
                $differences[] = ['route' => $route, 'field' => 'name', 'baseline' => $entry->name, 'derived' => $route->name];
            }
            if (!self::sameMiddleware($entry->middleware, $route)) {
                $differences[] = ['route' => $route, 'field' => 'middleware', 'baseline' => $entry->middleware, 'derived' => self::middleware($route, false)];
            }
        }

        return new self(\count($baseline), $matched, $missed, $extra, $unreadable, $differences);
    }

    /**
     * Reads a `route:list --json` file.
     *
     * @return list<BaselineRoute>
     */
    public static function readBaseline(string $path): array
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if (false === $contents) {
            throw new InvalidInputException(\sprintf('Cannot read the route list "%s".', $path));
        }
        try {
            $data = json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidInputException(\sprintf('The route list "%s" is not JSON: %s.', $path, $e->getMessage()));
        }
        if (!\is_array($data) || !array_is_list($data)) {
            throw new InvalidInputException(\sprintf('The route list "%s" is not the output of `php artisan route:list --json` (a JSON list of routes).', $path));
        }

        $routes = [];
        foreach ($data as $i => $entry) {
            $route = \is_array($entry) ? BaselineRoute::fromArray($entry) : null;
            if (null === $route) {
                throw new InvalidInputException(\sprintf('Route %d in "%s" has no string "method" and "uri"; is it `php artisan route:list --json` output?', $i, $path));
            }
            $routes[] = $route;
        }

        return $routes;
    }

    /** Baseline routes found statically, as a share of the baseline (1.0 for an empty baseline). */
    public function recall(): float
    {
        return 0 === $this->baselineCount ? 1.0 : \count($this->matched) / $this->baselineCount;
    }

    /**
     * Middleware as `route:list` shows it: a group by name, otherwise as written or resolved to its class.
     *
     * @return list<string>
     */
    public static function middleware(Route $route, bool $resolved): array
    {
        return array_values(array_unique(array_map(
            static fn(RouteMiddleware $m): string => $m->group ?? ($resolved ? $m->resolved() : $m->name),
            $route->middleware,
        )));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $summary = static fn(Route $r): array => ['method' => $r->methodList(), 'uri' => $r->uri, 'domain' => $r->domain, 'name' => $r->name, 'action' => $r->action->display(), 'path' => $r->path, 'line' => $r->line];

        return [
            'recall' => round($this->recall(), 4),
            'baseline_routes' => $this->baselineCount,
            'matched' => \count($this->matched),
            'missed' => array_map(static fn(array $m): array => [...$m['baseline']->jsonSerialize(), 'outside_project' => $m['outside']], $this->missed),
            'extra' => array_map($summary, $this->extra),
            'unreadable' => array_map($summary, $this->unreadable),
            'differences' => array_map(static fn(array $d): array => ['route' => $summary($d['route']), 'field' => $d['field'], 'baseline' => $d['baseline'], 'derived' => $d['derived']], $this->differences),
        ];
    }

    /**
     * @param list<string> $methods
     */
    private static function key(?string $domain, array $methods, string $uri): string
    {
        $methods = array_values(array_unique(array_map('strtoupper', $methods)));
        sort($methods);

        return ($domain ?? '') . ' ' . implode('|', $methods) . ' ' . $uri;
    }

    /**
     * A missed route whose code the project doesn't contain: a controller it doesn't declare, or a
     * closure under vendor/ — a package's routes, which are not read (package_routes_not_read).
     *
     * @param array<string, true> $known
     */
    private static function outside(BaselineRoute $entry, array $known): bool
    {
        $class = $entry->actionClass();
        if (null !== $class) {
            return !isset($known[$class]);
        }

        return null !== $entry->path && str_starts_with($entry->path, 'vendor/');
    }

    /**
     * The baseline lists the same middleware, as written or resolved. It may also name middleware
     * that one of the route's groups already holds (`throttle:api` on a route in the `api` group
     * after `throttleApi()`): Laravel runs it once, so the read route lists it only in the group.
     *
     * @param list<string> $baseline
     */
    private static function sameMiddleware(array $baseline, Route $route): bool
    {
        $inGroups = [];
        foreach ($route->middleware as $m) {
            if (null !== $m->group) {
                $inGroups[$m->name] = $inGroups[$m->resolved()] = true;
            }
        }
        foreach ([false, true] as $resolved) {
            $read = self::middleware($route, $resolved);
            $onlyInBaseline = array_filter(array_diff($baseline, $read), static fn(string $m): bool => !isset($inGroups[$m]));
            if ([] === array_diff($read, $baseline) && [] === $onlyInBaseline) {
                return true;
            }
        }

        return false;
    }
}
