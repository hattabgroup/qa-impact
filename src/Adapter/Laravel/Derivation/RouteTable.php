<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * The routes of a snapshot, and what kept other routes from being read.
 */
final readonly class RouteTable
{
    /**
     * @param list<Route>                                      $routes   by declaration (path, line)
     * @param list<string>                                     $unloaded files that declare routes no loader reaches
     * @param list<array{path: string, line: int}>             $dynamicLoaders loaders whose file can't be read statically
     * @param list<array{path: string, line: int, file: string}> $missing loaders of a file the snapshot doesn't have
     */
    public function __construct(
        public array $routes,
        public MiddlewareResolver $middleware,
        public array $unloaded = [],
        public array $dynamicLoaders = [],
        public array $missing = [],
    ) {}
}
