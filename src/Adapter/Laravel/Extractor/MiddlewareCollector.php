<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * Global and group middleware and aliases, from the HTTP Kernel (Laravel 10 and before) and from
 * `withMiddleware()` of bootstrap/app.php (11+); and the middleware controllers declare: the
 * `#[Middleware]` and `#[Authorize]` attributes, `HasMiddleware::middleware()`, and
 * `$this->middleware()` in a constructor. See LaravelFacts.
 *
 * @internal
 */
final class MiddlewareCollector extends NodeVisitorAbstract
{
    private const string HTTP_KERNEL = 'illuminate\foundation\http\kernel';

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
            $name = $node->namespacedName->toString();
            if (null !== $node->extends && self::HTTP_KERNEL === strtolower($node->extends->toString())) {
                $this->kernel($node);
            }
            $this->controller($node, $name);
        } elseif ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && 'withmiddleware' === $node->name->toLowerString()) {
            $this->withMiddleware($node);
        }

        return null;
    }

    /** `$middleware`, `$middlewareGroups`, `$middlewareAliases` (`$routeMiddleware` before 10). */
    private function kernel(Stmt\Class_ $class): void
    {
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                $default = $prop->default;
                if (!$default instanceof Expr\Array_) {
                    continue;
                }
                match ($prop->name->toString()) {
                    'middleware' => $this->list('', 'set', $default, 'kernel'),
                    'middlewareGroups' => $this->groups($default),
                    'middlewareAliases', 'routeMiddleware' => $this->aliases($default, 'kernel'),
                    default => null,
                };
            }
        }
    }

    private function groups(Expr\Array_ $groups): void
    {
        foreach ($groups->items as $item) {
            $group = Values::string($item->key);
            if (null !== $group && $item->value instanceof Expr\Array_) {
                $this->list($group, 'set', $item->value, 'kernel');
            }
        }
    }

    private function aliases(Expr\Array_ $aliases, string $source): void
    {
        foreach ($aliases->items as $item) {
            $alias = Values::string($item->key);
            $class = Values::className($item->value);
            if (null !== $alias && null !== $class) {
                $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE_ALIAS, '*', $alias, '', $class, ['source' => $source], $item->getStartLine());
            }
        }
    }

    private function list(string $group, string $operation, Expr $middleware, string $source): void
    {
        [$entries] = Values::middleware([new Node\Arg($middleware)]);
        foreach ($entries as $index => $entry) {
            $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', $group, $operation, $entry, ['index' => $index, 'source' => $source], $middleware->getStartLine());
        }
    }

    /**
     * `->withMiddleware(function (Middleware $middleware) { $middleware->web(append: […]); … })`:
     * the calls on the closure's parameter.
     */
    private function withMiddleware(Expr\MethodCall $call): void
    {
        $closure = Values::args($call)[0]->value ?? null;
        if (!($closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction) || !isset($closure->params[0]) || !$closure->params[0]->var instanceof Expr\Variable || !\is_string($closure->params[0]->var->name)) {
            return;
        }
        $variable = $closure->params[0]->var->name;
        $calls = (new NodeFinder())->find($closure->getStmts(), static fn(Node $n): bool => $n instanceof Expr\MethodCall
            && $n->var instanceof Expr\Variable && $variable === $n->var->name && $n->name instanceof Node\Identifier);
        foreach ($calls as $configure) {
            \assert($configure instanceof Expr\MethodCall && $configure->name instanceof Node\Identifier);
            $this->configure($configure->name->toLowerString(), Values::args($configure), $configure->getStartLine());
        }
    }

    /**
     * One call on Illuminate\Foundation\Configuration\Middleware.
     *
     * @param array<Node\Arg> $args
     */
    private function configure(string $method, array $args, int $line): void
    {
        switch ($method) {
            case 'append':
            case 'prepend':
            case 'remove':
                $this->entries('', $method, $args, $line);
                break;
            case 'use':
                $this->entries('', 'set', $args, $line);
                break;
            case 'replace':
                $this->replace('', $args[0]->value ?? null, $args[1]->value ?? null, $line);
                break;
            case 'web':
            case 'api':
                foreach (['append', 'prepend', 'remove'] as $position => $operation) {
                    $arg = Values::arg($args, $position, $operation);
                    null === $arg ? null : $this->entries($method, $operation, [$arg], $line);
                }
                $replace = Values::arg($args, 3, 'replace')?->value;
                foreach ($replace instanceof Expr\Array_ ? $replace->items : [] as $item) {
                    $this->replace($method, $item->key, $item->value, $line);
                }
                break;
            case 'group':
            case 'appendtogroup':
            case 'prependtogroup':
            case 'removefromgroup':
                $group = Values::string($args[0]->value ?? null);
                $operation = ['group' => 'set', 'appendtogroup' => 'append', 'prependtogroup' => 'prepend', 'removefromgroup' => 'remove'][$method];
                null === $group ? null : $this->entries($group, $operation, \array_slice($args, 1), $line);
                break;
            case 'replaceingroup':
                $group = Values::string($args[0]->value ?? null);
                null === $group ? null : $this->replace($group, $args[1]->value ?? null, $args[2]->value ?? null, $line);
                break;
            case 'alias':
                $aliases = $args[0]->value ?? null;
                $aliases instanceof Expr\Array_ ? $this->aliases($aliases, 'bootstrap') : null;
                break;
            case 'insertbefore':
            case 'insertafter':
                // Laravel 13: next to another global middleware; the position is not kept.
                $this->entries('', 'append', \array_slice($args, 1), $line);
                break;
            case 'insertbeforeingroup':
            case 'insertafteringroup':
                $group = Values::string($args[0]->value ?? null);
                null === $group ? null : $this->entries($group, 'append', \array_slice($args, 2), $line);
                break;
            case 'authenticatesessions':
                $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', 'web', 'append', 'auth.session', ['index' => 0, 'source' => 'bootstrap'], $line);
                break;
            case 'statefulapi':
                $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', 'api', 'prepend', 'Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful', ['index' => 0, 'source' => 'bootstrap'], $line);
                break;
            case 'throttleapi':
                $limiter = isset($args[0]) ? Values::string($args[0]->value) : 'api';
                null === $limiter ? null : $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', 'api', 'append', 'throttle:' . $limiter, ['index' => 0, 'source' => 'bootstrap'], $line);
                break;
        }
    }

    /**
     * @param array<Node\Arg> $args
     */
    private function entries(string $group, string $operation, array $args, int $line): void
    {
        [$entries] = Values::middleware($args);
        foreach ($entries as $index => $entry) {
            $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', $group, $operation, $entry, ['index' => $index, 'source' => 'bootstrap'], $line);
        }
    }

    private function replace(string $group, ?Node $old, ?Node $new, int $line): void
    {
        $old = null === $old ? null : Values::oneMiddleware($old);
        $new = null === $new ? null : Values::oneMiddleware($new);
        if (null !== $old && null !== $new) {
            $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', $group, 'replace', $old, ['index' => 0, 'source' => 'bootstrap', 'with' => $new], $line);
        }
    }

    private function controller(Stmt\Class_ $class, string $name): void
    {
        $this->attributes($class->attrGroups, $name, '');
        foreach ($class->getMethods() as $method) {
            $this->attributes($method->attrGroups, $name, $method->name->toString());
            $lower = $method->name->toLowerString();
            if ('middleware' === $lower && $method->isStatic()) {
                $this->hasMiddleware($method, $name);
            } elseif ('__construct' === $lower) {
                $this->constructor($method, $name);
            }
        }
    }

    /**
     * `#[Middleware('auth', only: ['edit'])]` and `#[Authorize('update', 'post')]` (Laravel 13).
     *
     * @param array<Node\AttributeGroup> $groups
     */
    private function attributes(array $groups, string $class, string $method): void
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if (!str_starts_with(strtolower($attribute->name->toString()), 'illuminate\\')) {
                    continue;
                }
                $kind = $attribute->name->getLast();
                $args = $attribute->args;
                if ('Middleware' === $kind) {
                    // Middleware(Closure|string $middleware, ?array $only, ?array $except)
                    $middleware = Values::arg($args, 0, 'middleware');
                    [$entries, $dynamic] = null === $middleware ? [[], true] : Values::middleware([$middleware], true);
                    $position = 1;
                } elseif ('Authorize' === $kind) {
                    // Authorize(UnitEnum|string $ability, array|string|null $models, ?array $only, ?array $except): Authorize::using($ability, ...$models)
                    $ability = Values::string(Values::arg($args, 0, 'ability')?->value);
                    $modelsArg = Values::arg($args, 1, 'models');
                    $models = null === $modelsArg ? [] : Values::strings([$modelsArg]);
                    $dynamic = null === $ability || null === $models;
                    $entries = $dynamic ? [] : ['can:' . implode(',', [$ability, ...$models])];
                    $position = 2;
                } else {
                    continue;
                }
                $this->controllerFacts($class, $method, $entries, self::methods(Values::arg($args, $position, 'only')), self::methods(Values::arg($args, $position + 1, 'except')), 'attribute', $attribute->getStartLine(), $dynamic);
            }
        }
    }

    /** `public static function middleware(): array { return ['auth', new Middleware('log', only: ['index'])]; }` */
    private function hasMiddleware(Stmt\ClassMethod $method, string $class): void
    {
        $returns = (new NodeFinder())->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);
        foreach ($returns as $return) {
            foreach ($return->expr instanceof Expr\Array_ ? $return->expr->items : [] as $item) {
                $value = $item->value;
                if ($value instanceof Expr\New_ && $value->class instanceof Node\Name && 'Middleware' === $value->class->getLast()) {
                    $args = Values::args($value);
                    $middleware = Values::arg($args, 0, 'middleware');
                    [$entries, $dynamic] = null === $middleware ? [[], true] : Values::middleware([$middleware], true);
                    $this->controllerFacts($class, '', $entries, self::methods(Values::arg($args, 1, 'only')), self::methods(Values::arg($args, 2, 'except')), 'has_middleware', $item->getStartLine(), $dynamic);
                } else {
                    [$entries, $dynamic] = Values::middleware([new Node\Arg($value)], true);
                    $this->controllerFacts($class, '', $entries, [], [], 'has_middleware', $item->getStartLine(), $dynamic);
                }
            }
        }
    }

    /**
     * `$this->middleware('auth')->only(['edit'])`, or `$this->middleware(['auth'], ['except' => ['index']])`,
     * in a constructor (Laravel 10 and before, or a base controller that keeps the method).
     */
    private function constructor(Stmt\ClassMethod $method, string $class): void
    {
        foreach ($method->stmts ?? [] as $stmt) {
            if (!$stmt instanceof Stmt\Expression) {
                continue;
            }
            $only = [];
            $except = [];
            for ($call = $stmt->expr; $call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier; $call = $call->var) {
                $name = $call->name->toLowerString();
                if ('only' === $name || 'except' === $name) {
                    $list = Values::strings(Values::args($call)) ?? [];
                    'only' === $name ? $only = $list : $except = $list;
                    continue;
                }
                if ('middleware' === $name && $call->var instanceof Expr\Variable && 'this' === $call->var->name) {
                    $args = Values::args($call);
                    [$entries, $dynamic] = Values::middleware(\array_slice($args, 0, 1), true);
                    $options = Values::arg($args, 1, 'options')?->value;
                    foreach ($options instanceof Expr\Array_ ? $options->items : [] as $item) {
                        $key = null === $item->key ? null : Values::string($item->key);
                        if ('only' === $key || 'except' === $key) {
                            $list = Values::strings([new Node\Arg($item->value)]) ?? [];
                            'only' === $key ? $only = $list : $except = $list;
                        }
                    }
                    $this->controllerFacts($class, '', $entries, $only, $except, 'constructor', $call->getStartLine(), $dynamic);
                }
                break;
            }
        }
    }

    /**
     * The methods of `only:` or `except:`; empty (every method) when absent, null, or not readable.
     *
     * @return list<string>
     */
    private static function methods(?Node\Arg $arg): array
    {
        return null === $arg ? [] : Values::strings([$arg]) ?? [];
    }

    /**
     * @param list<string> $entries
     * @param list<string> $only
     * @param list<string> $except
     */
    private function controllerFacts(string $class, string $method, array $entries, array $only, array $except, string $source, int $line, bool $dynamic = false): void
    {
        foreach ($entries as $entry) {
            $this->facts[] = new ConfigFact(LaravelFacts::CONTROLLER_MIDDLEWARE, '*', $class, $method, $entry, ['only' => $only, 'except' => $except, 'source' => $source], $line);
        }
        if ($dynamic) {
            // Middleware that can't be read: the routes to these methods are flagged middleware_dynamic.
            $this->facts[] = new ConfigFact(LaravelFacts::CONTROLLER_MIDDLEWARE, '*', $class, $method, '', ['only' => $only, 'except' => $except, 'source' => $source, 'dynamic' => true], $line);
        }
    }
}
