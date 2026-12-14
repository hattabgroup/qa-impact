<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * One route as the application registers it, read statically: its group and loader attributes
 * applied, a resource expanded, its middleware resolved.
 */
final readonly class Route implements \JsonSerializable
{
    /**
     * @param list<string>          $methods    e.g. GET, HEAD
     * @param list<RouteMiddleware> $middleware in the order Laravel gathers them, without duplicates
     * @param list<array{path: string, line: int}> $loadedBy the declarations that load the route's file, outermost first
     * @param list<string>          $flags      what could not be read: uri_dynamic, name_dynamic, middleware_dynamic, methods_dynamic, options_dynamic, controller_middleware_dynamic (the controller's); and file_inferred: its file was loaded as a match of a computed path
     */
    public function __construct(
        public array $methods,
        /** As route:list writes it: no leading slash, `/` for the root; '' when uri_dynamic */
        public string $uri,
        public ?string $name,
        public ?string $domain,
        public RouteAction $action,
        public array $middleware,
        /** The declaration: the route, or the resource it comes from */
        public string $path,
        public int $line,
        public array $loadedBy = [],
        public array $flags = [],
    ) {}

    /** `GET|HEAD` for route:list comparisons. */
    public function methodList(): string
    {
        return implode('|', $this->methods);
    }

    public function has(string $flag): bool
    {
        return \in_array($flag, $this->flags, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'methods' => $this->methods,
            'uri' => $this->uri,
            'name' => $this->name,
            'domain' => $this->domain,
            'action' => $this->action,
            'middleware' => $this->middleware,
            'path' => $this->path,
            'line' => $this->line,
            'loaded_by' => $this->loadedBy,
            'flags' => $this->flags,
        ];
    }
}
