<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Adapter\Laravel\Data\FrameworkDefaults;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * The global middleware, the middleware groups and the aliases of an application, and the
 * middleware of a route resolved against them as Laravel's MiddlewareNameResolver does.
 *
 * Laravel 10 and before: the HTTP Kernel lists everything. Laravel 11+: the framework's defaults
 * (FrameworkDefaults) changed by `withMiddleware()`, in the order
 * Illuminate\Foundation\Configuration\Middleware applies the changes. Either way, what a
 * package's provider registers on the router comes on top.
 */
final readonly class MiddlewareResolver
{
    private const int MAX_DEPTH = 10;

    /**
     * @param list<string>                $global
     * @param array<string, list<string>> $groups
     * @param array<string, string>       $aliases
     * @param array<string, array{path: string, line: int}> $locations the first declaration of each group's middleware ('' for the global middleware)
     */
    public function __construct(
        public array $global,
        public array $groups,
        public array $aliases,
        public array $locations = [],
    ) {}

    /**
     * @param list<array{path: string, fact: ConfigFact}> $facts MIDDLEWARE and MIDDLEWARE_ALIAS facts, in (path, line) order
     */
    public static function fromFacts(array $facts, ?int $major): self
    {
        $bySource = ['kernel' => [], 'bootstrap' => [], 'router' => []];
        $locations = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            if (LaravelFacts::MIDDLEWARE === $fact->type || LaravelFacts::MIDDLEWARE_ALIAS === $fact->type) {
                $bySource[$fact->string('source', 'bootstrap')][] = $fact;
            }
            if (LaravelFacts::MIDDLEWARE === $fact->type) {
                $locations[$fact->subject] ??= ['path' => $path, 'line' => $fact->line];
            }
        }
        $resolver = [] !== $bySource['kernel'] ? self::kernel($bySource['kernel']) : self::configured($bySource['bootstrap'], FrameworkDefaults::major($major));
        $resolver = $resolver->withRouter($bySource['router']);

        return new self($resolver->global, $resolver->groups, $resolver->aliases, $locations);
    }

    /**
     * The middleware of a route: what it (and its groups) declare, then what its controller
     * declares, without duplicates; groups expanded, aliases resolved, `withoutMiddleware` removed.
     *
     * @param list<string> $route      as written
     * @param list<string> $controller as written
     * @param list<string> $without    as written
     *
     * @return list<RouteMiddleware>
     */
    public function resolve(array $route, array $controller = [], array $without = []): array
    {
        $declared = [];
        foreach ([['route', $route], ['controller', $controller]] as [$source, $names]) {
            foreach ($names as $name) {
                $declared[$name] ??= $source;
            }
        }
        $excluded = [];
        foreach ($without as $name) {
            foreach ($this->expand($name, null, 'route', 0) as $middleware) {
                $excluded[$middleware->resolved()] = true;
            }
        }
        $resolved = [];
        foreach ($declared as $name => $source) {
            foreach ($this->expand((string) $name, null, $source, 0) as $middleware) {
                if (!isset($excluded[$middleware->resolved()])) {
                    $resolved[$middleware->resolved()] ??= $middleware;
                }
            }
        }

        return array_values($resolved);
    }

    /**
     * The members of a group, resolved; empty for an unknown group.
     *
     * @return list<RouteMiddleware>
     */
    public function group(string $group): array
    {
        return isset($this->groups[$group]) ? $this->expand($group, null, 'route', 0) : [];
    }

    /**
     * @return list<RouteMiddleware>
     */
    public function globalMiddleware(): array
    {
        $resolved = [];
        foreach ($this->global as $name) {
            array_push($resolved, ...$this->expand($name, null, 'global', 0));
        }

        return $resolved;
    }

    /**
     * @return list<RouteMiddleware>
     */
    private function expand(string $name, ?string $group, string $source, int $depth): array
    {
        if (isset($this->groups[$name]) && $depth < self::MAX_DEPTH) {
            $members = [];
            foreach ($this->groups[$name] as $member) {
                array_push($members, ...$this->expand($member, $group ?? $name, $source, $depth + 1));
            }

            return $members;
        }
        $parts = explode(':', $name, 2);
        $class = $this->aliases[$parts[0]] ?? (str_contains($parts[0], '\\') ? ltrim($parts[0], '\\') : null);

        return [new RouteMiddleware($name, $class, $parts[1] ?? '', $group, $source)];
    }

    /**
     * @param list<ConfigFact> $facts
     */
    private static function kernel(array $facts): self
    {
        $global = [];
        $groups = [];
        $aliases = [];
        foreach ($facts as $fact) {
            if (LaravelFacts::MIDDLEWARE_ALIAS === $fact->type) {
                $aliases[$fact->subject] = $fact->value;
            } elseif ('' === $fact->subject) {
                $global[] = $fact->value;
            } else {
                $groups[$fact->subject][] = $fact->value;
            }
        }

        return new self(array_values(array_unique($global)), $groups, $aliases);
    }

    /**
     * Laravel 11+: the defaults, changed by the calls in `withMiddleware()`.
     *
     * @param list<ConfigFact> $facts
     */
    private static function configured(array $facts, int $major): self
    {
        $use = [];
        $sets = [];
        $replace = [];
        $prepend = [];
        $append = [];
        $remove = [];
        $aliases = FrameworkDefaults::aliases();
        foreach (self::calls($facts) as [$group, $operation, $entries, $with]) {
            if (null === $group) {
                $aliases = [...$aliases, ...$entries];
                continue;
            }
            match ($operation) {
                'set' => '' === $group ? $use = [...$use, ...array_values($entries)] : $sets[$group] = [...$sets[$group] ?? [], ...array_values($entries)],
                'replace' => $replace[$group] = [...$replace[$group] ?? [], ...array_fill_keys(array_values($entries), $with)],
                // Each prepend() goes in front of the earlier ones; removeFromGroup() too.
                'prepend' => $prepend[$group] = [...array_values($entries), ...$prepend[$group] ?? []],
                'append' => $append[$group] = [...$append[$group] ?? [], ...array_values($entries)],
                'remove' => $remove[$group] = [...array_values($entries), ...$remove[$group] ?? []],
                default => null,
            };
        }

        // getGlobalMiddleware(): the list, replacements, prepends + list + appends, removals.
        $base = array_map(static fn(string $m): string => $replace[''][$m] ?? $m, [] !== $use ? $use : FrameworkDefaults::global($major));
        $global = array_values(array_diff(array_unique([...$prepend[''] ?? [], ...$base, ...$append[''] ?? []]), $remove[''] ?? []));

        // getMiddlewareGroups(): defaults, defined groups, then replacements, removals, prepends, appends.
        $groups = [...FrameworkDefaults::groups($major), ...$sets];
        foreach (array_unique([...array_keys($replace), ...array_keys($remove), ...array_keys($prepend), ...array_keys($append)]) as $group) {
            if ('' === $group) {
                continue;
            }
            $members = array_map(static fn(string $m): string => $replace[$group][$m] ?? $m, $groups[$group] ?? []);
            $members = array_values(array_diff($members, $remove[$group] ?? []));
            $members = array_values(array_unique([...$prepend[$group] ?? [], ...$members]));
            $groups[$group] = array_values(array_unique([...$members, ...$append[$group] ?? []]));
        }

        return new self($global, $groups, $aliases);
    }

    /**
     * What a package's provider registers: `aliasMiddleware()`, `middlewareGroup()`,
     * `pushMiddlewareToGroup()`, `prependMiddlewareToGroup()`.
     *
     * @param list<ConfigFact> $facts
     */
    private function withRouter(array $facts): self
    {
        $groups = $this->groups;
        $aliases = $this->aliases;
        foreach (self::calls($facts) as [$group, $operation, $entries]) {
            if (null === $group) {
                $aliases = [...$aliases, ...$entries];
                continue;
            }
            $groups[$group] = match ($operation) {
                'set' => array_values($entries),
                'prepend' => array_values(array_unique([...array_values($entries), ...$groups[$group] ?? []])),
                default => array_values(array_unique([...$groups[$group] ?? [], ...array_values($entries)])),
            };
        }

        return new self($this->global, $groups, $aliases);
    }

    /**
     * Facts grouped back into the calls that declared them (same line, group and operation).
     * An alias call has a null group and entries keyed by alias.
     *
     * @param list<ConfigFact> $facts
     *
     * @return list<array{?string, string, array<string>, string}> group, operation, entries, the replacement
     */
    private static function calls(array $facts): array
    {
        $calls = [];
        $last = null;
        foreach ($facts as $fact) {
            $alias = LaravelFacts::MIDDLEWARE_ALIAS === $fact->type;
            $key = $fact->line . "\0" . ($alias ? "\0alias" : $fact->subject . "\0" . $fact->name);
            if ($key !== $last || 'replace' === $fact->name) {
                $calls[] = [$alias ? null : $fact->subject, $alias ? 'alias' : $fact->name, [], $fact->string('with')];
                $last = $key;
            }
            $index = \count($calls) - 1;
            if ($alias) {
                $calls[$index][2][$fact->subject] = $fact->value;
            } else {
                $calls[$index][2][] = $fact->value;
            }
        }

        return $calls;
    }
}
