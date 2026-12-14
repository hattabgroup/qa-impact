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
     * @param list<array{path: string, line: int}>             $unloaded files that declare routes no loader reaches, at their first declaration
     * @param list<array{path: string, line: int}>             $dynamicLoaders loaders whose file can't be read statically
     * @param list<array{path: string, line: int, file: string}> $missing loaders of a file the snapshot doesn't have
     * @param list<string>                                     $loaded   the files whose routes were read (the boot files among them)
     * @param list<array{path: string, line: int, pattern: string, files: list<string>}> $inferredLoaders loaders whose computed path was read as a glob, and the files it matched
     */
    public function __construct(
        public array $routes,
        public MiddlewareResolver $middleware,
        public array $unloaded = [],
        public array $dynamicLoaders = [],
        public array $missing = [],
        public array $loaded = [],
        public array $inferredLoaders = [],
    ) {}
}
