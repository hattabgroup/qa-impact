<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * What the files that load a file of routes give its routes, merged from the outermost loader in:
 * the prefix, name prefix, middleware, excluded middleware, domain and namespace of a
 * `laravel_route_file` fact.
 */
final readonly class LoaderContext
{
    /**
     * @param list<string> $middleware
     * @param list<string> $withoutMiddleware
     */
    public function __construct(
        public string $prefix = '',
        public string $name = '',
        public array $middleware = [],
        public array $withoutMiddleware = [],
        public ?string $domain = null,
        /** For string actions; '?' when a loader's namespace can't be read */
        public ?string $namespace = null,
        public bool $uriDynamic = false,
        public bool $nameDynamic = false,
        public bool $middlewareDynamic = false,
        /** Loaded as one of the files a computed path matches */
        public bool $fileInferred = false,
    ) {}

    /**
     * The context inside a loader, from its fact's data.
     *
     * @param array<string, mixed> $data
     */
    public function merge(array $data): self
    {
        $prefix = \is_string($data['prefix'] ?? null) ? $data['prefix'] : '';
        $namespace = \is_string($data['namespace'] ?? null) ? $data['namespace'] : null;

        return new self(
            trim(trim($this->prefix, '/') . '/' . trim($prefix, '/'), '/'),
            $this->name . (\is_string($data['name_prefix'] ?? null) ? $data['name_prefix'] : ''),
            [...$this->middleware, ...self::strings($data['middleware'] ?? [])],
            [...$this->withoutMiddleware, ...self::strings($data['without_middleware'] ?? [])],
            \is_string($data['domain'] ?? null) ? $data['domain'] : $this->domain,
            match (true) {
                null === $namespace => $this->namespace,
                '?' === $namespace || '?' === $this->namespace => '?',
                null === $this->namespace || '' === $this->namespace => $namespace,
                default => $this->namespace . '\\' . $namespace,
            },
            $this->uriDynamic || true === ($data['uri_dynamic'] ?? false),
            $this->nameDynamic || true === ($data['name_dynamic'] ?? false),
            $this->middlewareDynamic || true === ($data['middleware_dynamic'] ?? false),
            $this->fileInferred || true === ($data['file_inferred'] ?? false),
        );
    }

    /**
     * @return list<string>
     */
    public function flags(): array
    {
        return array_keys(array_filter(['uri_dynamic' => $this->uriDynamic, 'name_dynamic' => $this->nameDynamic, 'middleware_dynamic' => $this->middlewareDynamic, 'file_inferred' => $this->fileInferred]));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return \is_array($values) ? array_values(array_filter($values, 'is_string')) : [];
    }
}
