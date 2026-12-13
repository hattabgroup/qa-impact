<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

/**
 * What a route runs: a controller method, an invokable controller, a closure, a view, a redirect,
 * the framework's health check, or something that can't be read statically.
 */
final readonly class RouteAction implements \JsonSerializable
{
    public const string CONTROLLER = 'controller';
    public const string INVOKABLE = 'invokable';
    public const string CLOSURE = 'closure';
    public const string VIEW = 'view';
    /** Livewire 4's Route::livewire(): a full-page component, by name or class */
    public const string LIVEWIRE = 'livewire';
    /** Route::inertia(): an Inertia page, by name */
    public const string INERTIA = 'inertia';
    public const string REDIRECT = 'redirect';
    public const string HEALTH = 'health';
    public const string UNRESOLVED = 'unresolved';

    /**
     * @param list<array{string, string}> $parameters a closure's class-typed parameters: [name, class]
     */
    private function __construct(
        public string $type,
        /** The controller class (controller, invokable) */
        public ?string $class = null,
        /** The method (controller), `__invoke` (invokable) */
        public ?string $method = null,
        /** The closure's name, ADR 0004 (closure) */
        public ?string $closure = null,
        /** The view (view), the destination (redirect), or the framework's class (health, Laravel 13) */
        public ?string $target = null,
        public array $parameters = [],
    ) {}

    /**
     * From an extractor fact's `action`.
     *
     * @param array<mixed> $data
     */
    public static function fromData(array $data, ?string $namespace = null): self
    {
        $type = \is_string($data['type'] ?? null) ? $data['type'] : self::UNRESOLVED;
        $class = \is_string($data['class'] ?? null) ? $data['class'] : null;
        if (null !== $class && null !== $namespace && '' !== $namespace && 'true' === ($data['relative'] ?? null)) {
            // The namespace of a group around the file (RouteServiceProvider before Laravel 8); '?' when it can't be read.
            $class = '?' === $namespace ? null : trim($namespace, '\\') . '\\' . $class;
        }

        return match (true) {
            self::CONTROLLER === $type && null !== $class && \is_string($data['method'] ?? null) => new self($type, $class, $data['method']),
            self::INVOKABLE === $type && null !== $class => new self($type, $class, '__invoke'),
            self::CLOSURE === $type && \is_string($data['symbol'] ?? null) => new self($type, closure: $data['symbol'], parameters: self::parameters($data['parameters'] ?? [])),
            self::VIEW === $type => new self($type, target: \is_string($data['view'] ?? null) ? $data['view'] : ''),
            self::LIVEWIRE === $type, self::INERTIA === $type => new self($type, target: \is_string($data['component'] ?? null) ? $data['component'] : ''),
            self::REDIRECT === $type => new self($type, target: \is_string($data['to'] ?? null) ? $data['to'] : ''),
            self::HEALTH === $type => new self($type),
            default => self::unresolved(),
        };
    }

    /**
     * @return list<array{string, string}>
     */
    private static function parameters(mixed $data): array
    {
        $parameters = [];
        foreach (\is_array($data) ? $data : [] as $parameter) {
            if (\is_array($parameter) && \is_string($parameter[0] ?? null) && \is_string($parameter[1] ?? null)) {
                $parameters[] = [$parameter[0], $parameter[1]];
            }
        }

        return $parameters;
    }

    public static function controller(string $class, string $method): self
    {
        return new self(self::CONTROLLER, $class, $method);
    }

    /** The framework's health check: a closure up to Laravel 12, the invokable $class from 13 */
    public static function health(?string $class = null): self
    {
        return new self(self::HEALTH, target: $class);
    }

    public static function unresolved(): self
    {
        return new self(self::UNRESOLVED);
    }

    /** The code the route runs, as a symbol display (`App\Http\Controllers\UserController::show`, a closure name); null when none. */
    public function symbol(): ?string
    {
        return null !== $this->class && null !== $this->method ? $this->class . '::' . $this->method : $this->closure;
    }

    /** As `route:list` shows it: `App\…\UserController@show`, `Closure`, … */
    public function display(): string
    {
        return match ($this->type) {
            self::CONTROLLER => $this->class . '@' . $this->method,
            self::INVOKABLE => (string) $this->class,
            self::CLOSURE => 'Closure',
            self::HEALTH => $this->target ?? 'Closure',
            self::VIEW => 'Illuminate\Routing\ViewController',
            self::LIVEWIRE => 'Livewire ' . $this->target,
            self::INERTIA => 'Inertia\Controller',
            self::REDIRECT => 'Illuminate\Routing\RedirectController',
            default => '',
        };
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return array_filter(['type' => $this->type, 'class' => $this->class, 'method' => $this->method, 'closure' => $this->closure, 'target' => $this->target], static fn(?string $v): bool => null !== $v);
    }
}
