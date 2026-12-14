<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Routes, resources and the files of routes a PHP file declares through the `Route` facade (or
 * `$router` in a route file), with the attributes of the groups around them; `withRouting()` of
 * bootstrap/app.php; `loadRoutesFrom()` of a provider; `require` in a route file. See LaravelFacts.
 *
 * A route in a `foreach` over a literal array (`$endpoints = ['ping' => PingController::class, …]`
 * earlier in the file, or the array itself) is read once per entry, with the loop's key and value
 * put in its arguments (v0.2 stage L10.1). A file loaded from a computed path records the path as a
 * glob (`path_pattern`, Values::pathPattern()).
 *
 * Runs after a ScopeTracker in the same traversal.
 *
 * @internal
 */
final class RouteCollector extends NodeVisitorAbstract
{
    private const array ANY = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private const array VERBS = [
        'get' => ['GET', 'HEAD'],
        'post' => ['POST'],
        'put' => ['PUT'],
        'patch' => ['PATCH'],
        'delete' => ['DELETE'],
        'options' => ['OPTIONS'],
        'query' => ['QUERY'], // Laravel 13
        'any' => self::ANY,
        'match' => [],
        'view' => ['GET', 'HEAD'],
        'livewire' => ['GET', 'HEAD'], // Livewire 4: Route::livewire('/posts/create', 'pages::post.create')
        'inertia' => ['GET', 'HEAD'], // Route::inertia('/about', 'About')
        'redirect' => self::ANY,
        'permanentredirect' => self::ANY,
        'fallback' => ['GET', 'HEAD'],
    ];

    /** Registrations of one resource, by the lower-case method; and of several, to the one they repeat. */
    private const array RESOURCES = ['resource' => 'resource', 'apiresource' => 'apiResource', 'singleton' => 'singleton', 'apisingleton' => 'apiSingleton'];
    private const array RESOURCE_LISTS = ['resources' => 'resource', 'apiresources' => 'apiResource', 'singletons' => 'singleton', 'apisingletons' => 'apiSingleton'];

    /** Router methods that register no route. Any other unknown method is recorded as a macro. */
    private const array ROUTER_API = [
        'bind', 'model', 'pattern', 'patterns', 'macro', 'mixin', 'hasmacro', 'flushmacros', 'current', 'currentroutename',
        'currentroutenamed', 'currentrouteaction', 'currentrouteuses', 'is', 'has', 'getroutes', 'getcurrentroute',
        'getcurrentrequest', 'input', 'substitutebindings', 'substituteimplicitbindings', 'getmiddleware',
        'getmiddlewaregroups', 'hasmiddlewaregroup', 'flushmiddlewaregroups', 'removemiddlewarefromgroup', 'dispatch',
        'dispatchtoroute', 'respondwithroute', 'toresponse', 'setroutes', 'setcompiledroutes', 'resourceparameters',
        'resourceverbs', 'singularresourceparameters', 'uses', 'gatherroutemiddleware', 'resolvemiddleware',
        'getlastgroupprefix', 'hasgroupstack', 'getgroupstack', 'mergewithlastgroup', 'getpatterns', 'matched', 'before',
        'after', 'middlewarepriority', 'getfacaderoot', 'swap', 'shouldreceive', 'spy', 'partialmock', 'fake',
    ];

    /** @var list<ConfigFact> */
    private array $facts = [];

    /** @var list<array{ConfigFact, bool}> `require`d files, and whether inside a group: kept if the file declares routes */
    private array $requires = [];

    /** Whether the file declares routes, groups or files of routes. */
    private bool $routed = false;

    /** @var array<int, RouteContext> closures of route groups (object id) → their context */
    private array $groups = [];

    /** @var list<array{RouteContext, bool}> the context of each closure being visited, and whether it is a group's */
    private array $stack = [];

    /** @var array<int, true> calls already read as part of a chain (object id) */
    private array $consumed = [];

    /** At most this many routes come from one route call in loops; beyond it, the call is read once, as computed. */
    private const int MAX_UNROLLED = 1000;

    /** @var array<string, Expr\Array_> variables last assigned a literal array, by name */
    private array $arrays = [];

    /** @var array<string, Expr\Closure|Expr\ArrowFunction> variables last assigned a closure, by name: `$show = fn () => …; Route::get('/', $show)` */
    private array $closures = [];

    /** @var list<array{Stmt\Foreach_, ?string, string, list<array{Expr, Expr}>}> the foreach loops being visited over a literal array: key and value variables, entries */
    private array $loops = [];

    public function __construct(private readonly string $path, private readonly ScopeTracker $scope) {}

    /**
     * @return list<ConfigFact>
     */
    public function facts(): array
    {
        $facts = $this->facts;
        foreach ($this->requires as [$fact, $inGroup]) {
            if ($this->routed || $inGroup) {
                $facts[] = $fact;
            }
        }

        return $facts;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            // A closure inherits the context it runs in: Laravel's group stack is a runtime stack.
            $group = $this->groups[spl_object_id($node)] ?? null;
            $this->stack[] = [$group ?? $this->context(), null !== $group || $this->inGroup()];
        } elseif ($node instanceof Expr\Include_) {
            $this->requireFile($node);
        } elseif ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && \is_string($node->var->name)) {
            unset($this->arrays[$node->var->name], $this->closures[$node->var->name]);
            if ($node->expr instanceof Expr\Array_) {
                $this->arrays[$node->var->name] = $node->expr;
            } elseif ($node->expr instanceof Expr\Closure || $node->expr instanceof Expr\ArrowFunction) {
                $this->closures[$node->var->name] = $node->expr;
            }
        } elseif ($node instanceof Stmt\Foreach_) {
            $this->enterLoop($node);
        } elseif (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall)
            && !$node->isFirstClassCallable() && !isset($this->consumed[spl_object_id($node)])) {
            $steps = $this->chain($node);
            if (null !== $steps) {
                $copies = $this->unrolled($node, $steps);
                foreach (null === $copies ? [$steps] : $copies as $copy) {
                    $this->route($copy);
                }
            } elseif ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier) {
                match ($node->name->toLowerString()) {
                    'withrouting' => $this->withRouting($node),
                    'loadroutesfrom' => $node->var instanceof Expr\Variable && 'this' === $node->var->name ? $this->loadRoutesFrom($node) : null,
                    default => null,
                };
            }
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            array_pop($this->stack);
        } elseif ($node instanceof Stmt\Foreach_ && [] !== $this->loops && end($this->loops)[0] === $node) {
            array_pop($this->loops);
        }

        return null;
    }

    /** A `foreach` over a literal array, or over a variable last assigned one, into plain variables. */
    private function enterLoop(Stmt\Foreach_ $loop): void
    {
        $array = $loop->expr instanceof Expr\Variable && \is_string($loop->expr->name) ? $this->arrays[$loop->expr->name] ?? null : $loop->expr;
        $key = $loop->keyVar;
        if (!$array instanceof Expr\Array_ || $loop->byRef || !$loop->valueVar instanceof Expr\Variable || !\is_string($loop->valueVar->name)
            || (null !== $key && !($key instanceof Expr\Variable && \is_string($key->name)))) {
            return;
        }
        $entries = [];
        $index = 0;
        foreach ($array->items as $item) {
            if ($item->unpack || $item->byRef) {
                return;
            }
            $entries[] = [$item->key ?? new Node\Scalar\Int_($index++), $item->value];
        }
        $this->loops[] = [$loop, $key instanceof Expr\Variable ? (string) $key->name : null, $loop->valueVar->name, $entries];
    }

    /**
     * A route call inside loops over literal arrays: one copy of its chain per entry (per
     * combination in nested loops), the loop variables replaced by the entry's key and value. Null
     * when the call uses no loop variable, registers a group (its closure is visited once), or would
     * give too many copies.
     *
     * @param list<array{string, array<Node\Arg>, int}> $steps
     *
     * @return ?list<list<array{string, array<Node\Arg>, int}>>
     */
    private function unrolled(Expr $call, array $steps): ?array
    {
        if ([] === $this->loops || \in_array('group', array_map(static fn(array $step): string => strtolower($step[0]), $steps), true)) {
            return null;
        }
        $used = [];
        foreach ((new NodeFinder())->findInstanceOf($call, Expr\Variable::class) as $variable) {
            \is_string($variable->name) ? $used[$variable->name] = true : null;
        }
        $bindings = [[]];
        foreach ($this->loops as [, $key, $value, $entries]) {
            if (!isset($used[$value]) && (null === $key || !isset($used[$key]))) {
                continue;
            }
            $next = [];
            foreach ($bindings as $binding) {
                foreach ($entries as [$entryKey, $entryValue]) {
                    $next[] = [...$binding, ...null === $key ? [] : [$key => $entryKey], $value => $entryValue];
                }
            }
            if (\count($next) > self::MAX_UNROLLED) {
                return null;
            }
            $bindings = $next;
        }
        if ([[]] === $bindings) {
            return null;
        }
        $copies = [];
        foreach ($bindings as $binding) {
            $traverser = new NodeTraverser(new CloningVisitor(), new class ($binding) extends NodeVisitorAbstract {
                /** @param array<string, Expr> $binding */
                public function __construct(private readonly array $binding) {}

                public function leaveNode(Node $node): ?Node
                {
                    return $node instanceof Expr\Variable && \is_string($node->name) && isset($this->binding[$node->name]) ? clone $this->binding[$node->name] : null;
                }
            });
            [$copy] = $traverser->traverse([new Stmt\Expression($call)]);
            $steps = $copy instanceof Stmt\Expression ? $this->chain($copy->expr) : null;
            if (null !== $steps) {
                $copies[] = $steps;
            }
        }

        return $copies;
    }

    private function context(): RouteContext
    {
        return [] === $this->stack ? new RouteContext() : $this->stack[\count($this->stack) - 1][0];
    }

    private function inGroup(): bool
    {
        return [] !== $this->stack && $this->stack[\count($this->stack) - 1][1];
    }

    /**
     * The calls of a chain that starts at `Route::` (or `$router->`), innermost first; null for any
     * other call.
     *
     * @return ?list<array{string, array<Node\Arg>, int}> method, arguments, line of the method name
     */
    private function chain(Expr $call): ?array
    {
        $steps = [];
        $calls = [];
        while (true) {
            if (!($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall) || !$call->name instanceof Node\Identifier) {
                return null;
            }
            $steps[] = [$call->name->toString(), Values::args($call), $call->name->getStartLine()];
            $calls[] = $call;
            if ($call instanceof Expr\StaticCall) {
                if (!$call->class instanceof Node\Name || !\in_array(strtolower($call->class->toString()), ['route', 'illuminate\support\facades\route'], true)) {
                    return null;
                }
                break;
            }
            if ($call->var instanceof Expr\Variable && 'router' === $call->var->name) {
                break;
            }
            $call = $call->var;
        }
        foreach ($calls as $consumed) {
            $this->consumed[spl_object_id($consumed)] = true;
        }

        return array_reverse($steps);
    }

    /**
     * @param list<array{string, array<Node\Arg>, int}> $steps
     */
    private function route(array $steps): void
    {
        $context = $this->context();
        foreach ($steps as $i => [$method, $args, $line]) {
            $lower = strtolower($method);
            $rest = \array_slice($steps, $i + 1);
            if (isset(self::VERBS[$lower])) {
                $this->verb($lower, $args, $line, $context, $rest);

                return;
            }
            if (isset(self::RESOURCES[$lower])) {
                $this->resource(self::RESOURCES[$lower], Values::string(Values::arg($args, 0, 'name')?->value), Values::arg($args, 1, 'controller')?->value, Values::arg($args, 2, 'options')?->value, $line, $context, $rest);

                return;
            }
            if (isset(self::RESOURCE_LISTS[$lower])) {
                $this->resources(self::RESOURCE_LISTS[$lower], $args, $line, $context);

                return;
            }
            if ('group' === $lower) {
                $this->group($args, $line, $context);

                return;
            }
            if ($this->routerMiddleware($lower, $args, $line)) {
                return;
            }
            $next = $context->apply($lower, $args);
            if (null !== $next) {
                $context = $next;
                continue;
            }
            if (!\in_array($lower, self::ROUTER_API, true)) {
                $this->routed = true;
                $this->facts[] = new ConfigFact(LaravelFacts::ROUTE_MACRO, '*', $method, '', '', $this->classData(), $line);
            }

            return;
        }
    }

    /**
     * @param array<Node\Arg>                             $args
     * @param list<array{string, array<Node\Arg>, int}> $rest the calls chained on the route
     */
    private function verb(string $verb, array $args, int $line, RouteContext $context, array $rest): void
    {
        $methods = self::VERBS[$verb];
        $offset = 0;
        $flags = [];
        if ('match' === $verb) {
            $offset = 1;
            $methodsArg = Values::arg($args, 0, 'methods');
            $methods = null === $methodsArg ? [] : Values::strings([$methodsArg]) ?? [];
            $methods = array_values(array_unique(array_map('strtoupper', $methods)));
            if (\in_array('GET', $methods, true) && !\in_array('HEAD', $methods, true)) {
                $methods[] = 'HEAD';
            }
            if ([] === $methods) {
                $flags['methods_dynamic'] = true;
            }
        }
        $uri = 'fallback' === $verb ? '{fallbackPlaceholder}' : Values::string(Values::arg($args, $offset, 'uri')?->value);
        [$action, $name, $middleware, $middlewareDynamic] = match ($verb) {
            'view' => [['type' => 'view', 'view' => Values::string(Values::arg($args, 1, 'view')?->value) ?? ''], '', [], false],
            'livewire' => [['type' => 'livewire', 'component' => Values::className(Values::arg($args, 1, 'component')?->value) ?? ''], '', [], false],
            'inertia' => [['type' => 'inertia', 'component' => Values::string(Values::arg($args, 1, 'component')?->value) ?? ''], '', [], false],
            'redirect', 'permanentredirect' => [['type' => 'redirect', 'to' => Values::string(Values::arg($args, 1, 'destination')?->value) ?? ''], '', [], false],
            default => $this->action(Values::arg($args, 'fallback' === $verb ? 0 : $offset + 1, 'action')?->value, $context),
        };
        if (null === $uri) {
            $context = $context->with(uriDynamic: true);
        }
        $context = $context->withName($name)->withMiddleware($middleware, $middlewareDynamic);
        foreach ($rest as [$modifier, $modifierArgs]) {
            $context = match (strtolower($modifier)) {
                'name' => $context->withName(Values::string($modifierArgs[0]->value ?? null)),
                'middleware' => $context->withMiddleware(...Values::middleware($modifierArgs)),
                'withoutmiddleware' => $context->withoutMiddleware(...Values::middleware($modifierArgs)),
                'domain' => $context->apply('domain', $modifierArgs) ?? $context,
                'can' => $this->can($context, $modifierArgs),
                default => $context,
            };
        }
        $this->routed = true;
        $this->facts[] = new ConfigFact(LaravelFacts::ROUTE, '*', 'permanentredirect' === $verb ? 'permanentRedirect' : $verb, $context->name, $context->uriDynamic ? '' : RouteContext::joinUri($context->prefix, $uri ?? ''), [
            'methods' => $methods,
            'action' => $action,
            'middleware' => $context->middleware,
            'without_middleware' => $context->withoutMiddleware,
            'domain' => $context->domain,
            ...$flags,
            ...$context->flags(),
            ...$this->classData(),
        ], $line);
    }

    /**
     * The action of a route, and the name and middleware an action array (`['uses' => …, 'as' => …]`) adds.
     *
     * @return array{array<string, mixed>, string, list<string>, bool}
     */
    private function action(?Node $expr, RouteContext $context): array
    {
        if ($expr instanceof Expr\Variable && \is_string($expr->name) && isset($this->closures[$expr->name])) {
            $expr = $this->closures[$expr->name];
        }
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            $symbol = PhpAst::closureName($expr);

            return [null === $symbol ? ['type' => 'unresolved'] : ['type' => 'closure', 'symbol' => (string) $symbol, 'parameters' => ParameterCollector::parameters($expr)], '', [], false];
        }
        if ($expr instanceof Expr\Array_) {
            return $this->arrayAction($expr, $context);
        }
        if ($expr instanceof Expr\ClassConstFetch) {
            $invokable = Values::className($expr);

            return [null === $invokable ? ['type' => 'unresolved'] : ['type' => 'invokable', 'class' => $invokable], '', [], false];
        }
        $string = Values::string($expr);
        if (null === $string || '' === $string) {
            return [['type' => 'unresolved'], '', [], false];
        }
        // A relative class in a string also takes the namespace of a group in the file that loads this one.
        $relative = str_starts_with($string, '\\') ? [] : ['relative' => 'true'];
        if (str_contains($string, '@')) {
            [$controller, $method] = explode('@', $string, 2);
            $controller = $this->qualify($controller, $context);

            return [null === $controller ? ['type' => 'unresolved'] : ['type' => 'controller', 'class' => $controller, 'method' => $method, ...$relative], '', [], false];
        }
        if (null !== $context->controller) {
            return [['type' => 'controller', 'class' => $context->controller, 'method' => $string], '', [], false];
        }
        $invokable = $this->qualify($string, $context);

        return [null === $invokable ? ['type' => 'unresolved'] : ['type' => 'invokable', 'class' => $invokable, ...$relative], '', [], false];
    }

    /**
     * `[C::class, 'method']`, `[C::class]`, or `['uses' => …, 'as' => …, 'middleware' => …]`.
     *
     * @return array{array<string, mixed>, string, list<string>, bool}
     */
    private function arrayAction(Expr\Array_ $array, RouteContext $context): array
    {
        $items = $array->items;
        if (\count($items) <= 2 && [] !== $items && null === $items[0]->key && (!isset($items[1]) || null === $items[1]->key)) {
            $class = Values::className($items[0]->value);
            $method = isset($items[1]) ? Values::string($items[1]->value) : '__invoke';
            if ($items[0]->value instanceof Expr\Closure || $items[0]->value instanceof Expr\ArrowFunction) {
                return $this->action($items[0]->value, $context);
            }
            if (null === $class || null === $method) {
                return [['type' => 'unresolved'], '', [], false];
            }

            return [isset($items[1]) ? ['type' => 'controller', 'class' => $class, 'method' => $method] : ['type' => 'invokable', 'class' => $class], '', [], false];
        }
        $action = ['type' => 'unresolved'];
        $name = '';
        $middleware = [];
        $dynamic = false;
        foreach ($items as $item) {
            $key = null === $item->key ? null : Values::string($item->key);
            if ('uses' === $key || (null === $item->key && ($item->value instanceof Expr\Closure || $item->value instanceof Expr\ArrowFunction))) {
                [$action] = $this->action($item->value, $context);
            } elseif ('as' === $key) {
                $name = Values::string($item->value) ?? '';
            } elseif ('middleware' === $key) {
                [$middleware, $dynamic] = Values::middleware([new Node\Arg($item->value)]);
            }
        }

        return [$action, $name, $middleware, $dynamic];
    }

    /** A controller of a string action, with the group's namespace (before Laravel 8); null when that namespace is not known. */
    private function qualify(string $class, RouteContext $context): ?string
    {
        if (str_starts_with($class, '\\') || null === $context->namespace || '' === $context->namespace) {
            return ltrim($class, '\\');
        }

        return '?' === $context->namespace ? null : $context->namespace . '\\' . $class;
    }

    /**
     * `->can('update', 'post')`: the `can:update,post` middleware.
     *
     * @param array<Node\Arg> $args
     */
    private function can(RouteContext $context, array $args): RouteContext
    {
        $params = [];
        foreach ($args as $arg) {
            $param = Values::string($arg->value);
            if (null === $param) {
                return $context->with(middlewareDynamic: true);
            }
            $params[] = $param;
        }

        return $context->withMiddleware([] === $params ? [] : ['can:' . implode(',', $params)]);
    }

    /**
     * @param list<array{string, array<Node\Arg>, int}> $rest
     */
    private function resource(string $kind, ?string $name, ?Node $controller, ?Node $options, int $line, RouteContext $context, array $rest): void
    {
        $settings = [];
        if ($options instanceof Expr\Array_) {
            foreach ($options->items as $item) {
                $key = Values::string($item->key);
                if (\in_array($key, ['middleware', 'excluded_middleware', 'without_middleware'], true)) {
                    $context = 'middleware' === $key ? $context->withMiddleware(...Values::middleware([new Node\Arg($item->value)])) : $context->withoutMiddleware(...Values::middleware([new Node\Arg($item->value)]));
                } elseif (null !== $key) {
                    $settings = $this->resourceOption($settings, $key, [new Node\Arg($item->value)]);
                }
            }
        }
        foreach ($rest as [$modifier, $args]) {
            $lower = strtolower($modifier);
            if ('middleware' === $lower) {
                $context = $context->withMiddleware(...Values::middleware($args));
            } elseif ('withoutmiddleware' === $lower) {
                $context = $context->withoutMiddleware(...Values::middleware($args));
            } elseif ('name' === $lower) {
                $method = Values::string($args[0]->value ?? null);
                $routeName = Values::string($args[1]->value ?? null);
                null === $method || null === $routeName ? $context = $context->with(nameDynamic: true) : $settings['names'] = [...\is_array($settings['names'] ?? null) ? $settings['names'] : [], $method => $routeName];
            } elseif ('parameter' === $lower) {
                $previous = Values::string($args[0]->value ?? null);
                $parameter = Values::string($args[1]->value ?? null);
                if (null !== $previous && null !== $parameter) {
                    $settings['parameters'] = [...\is_array($settings['parameters'] ?? null) ? $settings['parameters'] : [], $previous => $parameter];
                }
            } else {
                $settings = $this->resourceOption($settings, $lower, $args);
            }
        }
        $this->resourceFact($kind, $name, Values::className($controller), $settings, $line, $context);
    }

    /**
     * @param array<Node\Arg> $args
     */
    private function resources(string $kind, array $args, int $line, RouteContext $context): void
    {
        $list = Values::arg($args, 0, 'resources')?->value;
        $options = Values::arg($args, 1, 'options')?->value;
        if (!$list instanceof Expr\Array_) {
            $this->resourceFact($kind, null, null, [], $line, $context);

            return;
        }
        foreach ($list->items as $item) {
            $this->resource($kind, Values::string($item->key), $item->value, $options, $line, $context, []);
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<Node\Arg>       $args
     *
     * @return array<string, mixed>
     */
    private function resourceOption(array $settings, string $option, array $args): array
    {
        $first = $args[0]->value ?? null;
        switch (strtolower($option)) {
            case 'only':
            case 'except':
                $settings[strtolower($option)] = Values::strings($args) ?? ['?'];
                break;
            case 'names':
            case 'parameters':
                $settings[$option] = Values::stringMap($first) ?? Values::string($first) ?? '?';
                break;
            case 'shallow':
            case 'creatable':
            case 'destroyable':
                $settings[$option] = null === $first ? true : (Values::bool($first) ?? true);
                break;
            case 'scoped':
                $settings['scoped'] = Values::stringMap($first) ?? [];
                break;
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resourceFact(string $kind, ?string $name, ?string $controller, array $options, int $line, RouteContext $context): void
    {
        if (null === $name) {
            $context = $context->with(nameDynamic: true, uriDynamic: true);
        }
        $data = [...$context->data(), 'options' => $options, ...$this->classData()];
        if (null === $controller) {
            $data['action_dynamic'] = true;
        }
        $this->routed = true;
        $this->facts[] = new ConfigFact(LaravelFacts::RESOURCE, '*', $kind, $name ?? '', $controller ?? '', $data, $line);
    }

    /**
     * `Route::group([attributes], routes)` or `Route::prefix(…)->group(routes)`: routes are a
     * closure (visited with the group's context) or a file.
     *
     * @param array<Node\Arg> $args
     */
    private function group(array $args, int $line, RouteContext $context): void
    {
        $this->routed = true;
        $routes = Values::arg($args, 0, 'attributes')?->value;
        if (isset($args[1]) || $routes instanceof Expr\Array_) {
            if ($routes instanceof Expr\Array_) {
                $context = $context->applyArray($routes);
            }
            $routes = Values::arg($args, 1, 'routes')?->value;
        }
        if ($routes instanceof Expr\Closure || $routes instanceof Expr\ArrowFunction) {
            $this->groups[spl_object_id($routes)] = $context;
        } elseif (null !== $routes) {
            $this->routeFile($routes, '', 'group', $line, $context);
        }
    }

    /**
     * `Route::aliasMiddleware()`, `middlewareGroup()`, `pushMiddlewareToGroup()`,
     * `prependMiddlewareToGroup()`, as a package's provider calls them.
     *
     * @param array<Node\Arg> $args
     */
    private function routerMiddleware(string $method, array $args, int $line): bool
    {
        $operation = ['middlewaregroup' => 'set', 'pushmiddlewaretogroup' => 'append', 'prependmiddlewaretogroup' => 'prepend'][$method] ?? null;
        if ('aliasmiddleware' === $method) {
            $alias = Values::string($args[0]->value ?? null);
            $class = Values::className($args[1]->value ?? null);
            if (null !== $alias && null !== $class) {
                $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE_ALIAS, '*', $alias, '', $class, ['source' => 'router'], $line);
            }

            return true;
        }
        if (null === $operation) {
            return false;
        }
        $group = Values::string($args[0]->value ?? null);
        if (null === $group) {
            return true;
        }
        [$middleware] = Values::middleware(\array_slice($args, 1));
        foreach ($middleware as $index => $entry) {
            $this->facts[] = new ConfigFact(LaravelFacts::MIDDLEWARE, '*', $group, $operation, $entry, ['index' => $index, 'source' => 'router'], $line);
        }

        return true;
    }

    /**
     * bootstrap/app.php (Laravel 11+): `withRouting(web: …, api: …, commands: …, channels: …,
     * pages: …, health: '/up', apiPrefix: 'api')`. The `using` and `then` closures are read as any
     * other code. With `using` and no `then`, Laravel (11.x–13.x) ignores `web`, `api`, `pages` and
     * `health`: `using` loads the routes.
     */
    private function withRouting(Expr\MethodCall $call): void
    {
        $args = Values::args($call);
        $root = $this->context();
        $using = null !== Values::arg($args, 0, 'using') && null === Values::arg($args, 8, 'then');
        $apiPrefixArg = Values::arg($args, 7, 'apiPrefix');
        $apiPrefix = null === $apiPrefixArg ? 'api' : Values::string($apiPrefixArg->value);
        $loaders = [
            'web' => [1, $root->withMiddleware(['web'])],
            'api' => [2, $root->withMiddleware(['api'])->withPrefix($apiPrefix)],
            'commands' => [3, $root],
            'channels' => [4, $root],
            'pages' => [5, $root],
        ];
        foreach ($loaders as $key => [$position, $context]) {
            $arg = Values::arg($args, $position, $key);
            if (null === $arg || ($using && \in_array($key, ['web', 'api', 'pages'], true))) {
                continue;
            }
            $files = $arg->value instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $item): Expr => $item->value, $arg->value->items) : [$arg->value];
            foreach ($files as $file) {
                $this->routeFile($file, $key, 'with_routing', $file->getStartLine(), $context);
            }
        }
        $health = $using ? null : Values::arg($args, 6, 'health');
        if (null !== $health) {
            $uri = Values::string($health->value);
            $context = null === $uri ? $root->with(uriDynamic: true) : $root;
            $this->facts[] = new ConfigFact(LaravelFacts::ROUTE, '*', 'health', '', null === $uri ? '' : RouteContext::joinUri('', $uri), [
                'methods' => ['GET', 'HEAD'],
                'action' => ['type' => 'health'],
                'middleware' => $context->middleware,
                'without_middleware' => [],
                'domain' => null,
                ...$context->flags(),
            ], $health->getStartLine());
        }
        $this->routed = true;
    }

    private function loadRoutesFrom(Expr\MethodCall $call): void
    {
        $path = Values::args($call)[0]->value ?? null;
        if (null !== $path) {
            $this->routed = true;
            $this->routeFile($path, '', 'load_routes_from', $call->getStartLine(), $this->context());
        }
    }

    private function requireFile(Expr\Include_ $include): void
    {
        $this->requires[] = [$this->fileFact($include->expr, '', 'require', $include->getStartLine(), $this->context()), $this->inGroup()];
    }

    private function routeFile(Node $expr, string $key, string $via, int $line, RouteContext $context): void
    {
        $this->facts[] = $this->fileFact($expr, $key, $via, $line, $context);
    }

    private function fileFact(Node $expr, string $key, string $via, int $line, RouteContext $context): ConfigFact
    {
        $path = Values::path($expr, $this->path);
        $data = [...$context->data(), ...$this->classData()];
        if (null === $path) {
            $data['path_dynamic'] = true;
            $pattern = Values::pathPattern($expr, $this->path);
            if (null !== $pattern) {
                $data['path_pattern'] = $pattern;
            }
        }

        return new ConfigFact(LaravelFacts::ROUTE_FILE, '*', $path ?? '', $key, $via, $data, $line);
    }

    /**
     * @return array<string, string>
     */
    private function classData(): array
    {
        $class = $this->scope->className();

        return null === $class ? [] : ['class' => $class];
    }
}
