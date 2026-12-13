<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * The attributes a route group (or a registrar chain such as `Route::prefix('admin')->middleware('auth')`)
 * gives the routes inside it, merged as Laravel merges nested groups.
 *
 * @internal
 */
final readonly class RouteContext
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
        public ?string $controller = null,
        public ?string $namespace = null,
        public bool $uriDynamic = false,
        public bool $nameDynamic = false,
        public bool $middlewareDynamic = false,
    ) {}

    /** `trim(prefix)/trim(uri)`, as Laravel joins a prefix and a URI; `/` for the root. */
    public static function joinUri(string $prefix, string $uri): string
    {
        $joined = trim(trim($prefix, '/') . '/' . trim($uri, '/'), '/');

        return '' === $joined ? '/' : $joined;
    }

    /**
     * The context after a registrar method (`prefix`, `middleware`, `name`/`as`, `domain`,
     * `controller`, `namespace`, `withoutMiddleware`, and those that change no fact); null for any
     * other method.
     *
     * @param array<Node\Arg> $args
     */
    public function apply(string $method, array $args): ?self
    {
        $first = $args[0]->value ?? null;

        return match ($method) {
            'prefix' => $this->withPrefix(Values::string($first)),
            'name', 'as' => $this->withName(Values::string($first)),
            'middleware' => $this->withMiddleware(...Values::middleware($args)),
            'withoutmiddleware' => $this->withoutMiddleware(...Values::middleware($args)),
            'domain' => $this->with(domain: Values::string($first), uriDynamic: $this->uriDynamic || null === Values::string($first)),
            'controller' => $this->with(controller: Values::className($first)),
            'namespace' => $this->withNamespace(Values::string($first)),
            'where', 'scopebindings', 'withoutscopedbindings', 'missing' => $this,
            default => null,
        };
    }

    /** The context of `Route::group(['prefix' => …, 'middleware' => …], …)`; other keys change nothing. */
    public function applyArray(Expr\Array_ $attributes): self
    {
        $context = $this;
        foreach ($attributes->items as $item) {
            $key = Values::string($item->key);
            $method = match ($key) {
                'excluded_middleware', 'without_middleware' => 'withoutmiddleware',
                null => null,
                default => strtolower($key),
            };
            $context = (null === $method ? null : $context->apply($method, [new Node\Arg($item->value)])) ?? $context;
        }

        return $context;
    }

    /**
     * @param list<string> $middleware
     */
    public function withMiddleware(array $middleware, bool $dynamic = false): self
    {
        return $this->with(middleware: [...$this->middleware, ...$middleware], middlewareDynamic: $this->middlewareDynamic || $dynamic);
    }

    /**
     * @param list<string> $middleware
     */
    public function withoutMiddleware(array $middleware, bool $dynamic = false): self
    {
        return $this->with(withoutMiddleware: [...$this->withoutMiddleware, ...$middleware], middlewareDynamic: $this->middlewareDynamic || $dynamic);
    }

    public function withPrefix(?string $prefix): self
    {
        if (null === $prefix) {
            return $this->with(uriDynamic: true);
        }
        $joined = trim(trim($this->prefix, '/') . '/' . trim($prefix, '/'), '/');

        return $this->with(prefix: $joined);
    }

    public function withName(?string $name): self
    {
        return null === $name ? $this->with(nameDynamic: true) : $this->with(name: $this->name . $name);
    }

    /**
     * The fields every fact built in this context carries.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = ['prefix' => $this->prefix, 'name_prefix' => $this->name, 'middleware' => $this->middleware, 'without_middleware' => $this->withoutMiddleware, 'domain' => $this->domain];
        if (null !== $this->namespace) {
            $data['namespace'] = $this->namespace;
        }

        return [...$data, ...$this->flags()];
    }

    /**
     * @return array<string, true>
     */
    public function flags(): array
    {
        return array_filter(['uri_dynamic' => $this->uriDynamic, 'name_dynamic' => $this->nameDynamic, 'middleware_dynamic' => $this->middlewareDynamic]);
    }

    /**
     * A copy with some fields changed. A null domain, controller or namespace keeps the current one.
     *
     * @param list<string>|null $middleware
     * @param list<string>|null $withoutMiddleware
     */
    public function with(
        ?string $prefix = null,
        ?string $name = null,
        ?array $middleware = null,
        ?array $withoutMiddleware = null,
        ?string $domain = null,
        ?string $controller = null,
        ?string $namespace = null,
        ?bool $uriDynamic = null,
        ?bool $nameDynamic = null,
        ?bool $middlewareDynamic = null,
    ): self {
        return new self(
            $prefix ?? $this->prefix,
            $name ?? $this->name,
            $middleware ?? $this->middleware,
            $withoutMiddleware ?? $this->withoutMiddleware,
            $domain ?? $this->domain,
            $controller ?? $this->controller,
            $namespace ?? $this->namespace,
            $uriDynamic ?? $this->uriDynamic,
            $nameDynamic ?? $this->nameDynamic,
            $middlewareDynamic ?? $this->middlewareDynamic,
        );
    }

    private function withNamespace(?string $namespace): self
    {
        if (null === $namespace) {
            // `namespace($this->namespace)` (RouteServiceProvider before Laravel 8): 'C@m' actions can't be resolved.
            return $this->with(namespace: '?');
        }
        if (str_starts_with($namespace, '\\') || null === $this->namespace || '' === $this->namespace) {
            return $this->with(namespace: trim($namespace, '\\'));
        }

        return $this->with(namespace: rtrim($this->namespace, '\\') . '\\' . trim($namespace, '\\'));
    }
}
