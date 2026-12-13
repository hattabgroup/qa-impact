<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * One middleware a route runs (the global middleware aside), resolved as Laravel's
 * MiddlewareNameResolver does: an alias becomes its class, a group its members.
 */
final readonly class RouteMiddleware implements \JsonSerializable
{
    public function __construct(
        /** As the route, group or controller wrote it, e.g. `auth:sanctum` or a class */
        public string $name,
        /** The class that runs; null for an alias nothing defines */
        public ?string $class,
        /** After `:`, e.g. `sanctum` or `update,post`; '' for none */
        public string $parameters,
        /** The middleware group it came from (`web`, `api`), or null when the route names it */
        public ?string $group,
        /** `route` (the route or its groups) or `controller` (the controller declares it) */
        public string $source,
    ) {}

    /** The resolved form `route:list` shows: the class (or the alias), with its parameters. */
    public function resolved(): string
    {
        return ($this->class ?? $this->name) . ('' === $this->parameters ? '' : ':' . $this->parameters);
    }

    /**
     * @return array<string, string|null>
     */
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, 'class' => $this->class, 'parameters' => $this->parameters, 'group' => $this->group, 'source' => $this->source];
    }
}
