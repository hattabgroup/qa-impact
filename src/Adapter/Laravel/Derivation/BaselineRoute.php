<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * One route of `php artisan route:list --json`.
 */
final readonly class BaselineRoute implements \JsonSerializable
{
    /** Actions that name the framework's own controller, not the project's code */
    private const array FRAMEWORK_ACTIONS = ['Illuminate\Routing\ViewController', 'Illuminate\Routing\RedirectController'];

    /**
     * @param list<string> $methods
     * @param list<string> $middleware
     */
    public function __construct(
        public array $methods,
        public string $uri,
        public ?string $domain,
        public ?string $name,
        /** `App\…\UserController@show`, an invokable class, or `Closure` */
        public string $action,
        public array $middleware,
        /** Where a closure is declared (Laravel 12+), e.g. `vendor/…/Provider.php:16` */
        public ?string $path,
    ) {}

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        if (!\is_string($data['method'] ?? null) || !\is_string($data['uri'] ?? null)) {
            return null;
        }
        $string = static fn(mixed $v): ?string => \is_string($v) && '' !== $v ? $v : null;

        return new self(
            explode('|', $data['method']),
            $data['uri'],
            $string($data['domain'] ?? null),
            $string($data['name'] ?? null),
            \is_string($data['action'] ?? null) ? $data['action'] : '',
            array_values(array_filter(\is_array($data['middleware'] ?? null) ? $data['middleware'] : [], 'is_string')),
            $string($data['path'] ?? null),
        );
    }

    /** The controller class the action names; null for a closure or the framework's controllers. */
    public function actionClass(): ?string
    {
        $class = explode('@', $this->action)[0];

        return '' === $class || 'Closure' === $class || \in_array($class, self::FRAMEWORK_ACTIONS, true) ? null : ltrim($class, '\\');
    }

    public function methodList(): string
    {
        return implode('|', $this->methods);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['method' => $this->methodList(), 'uri' => $this->uri, 'domain' => $this->domain, 'name' => $this->name, 'action' => $this->action, 'middleware' => $this->middleware, 'path' => $this->path];
    }
}
