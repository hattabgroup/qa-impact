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
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Events and their listeners (v0.2 stage L5.4). See LaravelFacts::LISTENER, EVENT,
 * EVENT_SUBSCRIBER and EVENT_DISCOVERY.
 *
 * Listeners: a provider's `$listen`; `Event::listen()` (an event class or name, a list of them, or
 * a closure typed with its events) with a class, `Class@method`, `[Class::class, 'method']`, a
 * closure or `queueable(closure)`; what a subscriber's `subscribe()` registers or returns; and,
 * for discovery, every public `handle*()` or `__invoke()` method with a class-typed first
 * parameter (each class of a union). Dispatches: `event()`, `broadcast()`, `Event::dispatch()`,
 * `Event::until()`, and `dispatch()`/`until()` on the events dispatcher (`$events`,
 * `$this->events`, `$dispatcher`, `app('events')`). Discovery: `Application::configure()` (on by
 * default), `withEvents(discover: …)`, and a provider's `shouldDiscoverEvents()` returning true.
 *
 * @internal
 */
final class EventCollector extends NodeVisitorAbstract
{
    private const array EVENT = ['illuminate\support\facades\event', 'event'];
    private const array RECEIVERS = ['events', 'dispatcher'];

    /** @var list<ConfigFact> */
    public array $facts = [];

    /** @var list<array{class: string, events: ?string}> the subscribe() methods being visited: the subscriber, and its dispatcher parameter */
    private array $subscribers = [];

    public function __construct(
        private readonly string $path,
        private readonly ScopeTracker $scope,
    ) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
            $class = $node->namespacedName->toString();
            $this->properties($node, $class);
            $this->candidates($node, $class);
        } elseif ($node instanceof Stmt\ClassMethod && 'subscribe' === $node->name->toLowerString() && null !== $this->scope->className()) {
            $param = $node->getParams()[0]->var ?? null;
            $this->subscribers[] = ['class' => $this->scope->className(), 'events' => $param instanceof Expr\Variable && \is_string($param->name) ? $param->name : null];
        } elseif ($node instanceof Stmt\ClassMethod && 'shoulddiscoverevents' === $node->name->toLowerString()) {
            $returns = (new NodeFinder())->findInstanceOf($node->stmts ?? [], Stmt\Return_::class);
            if (1 === \count($returns) && true === Values::bool($returns[0]->expr)) {
                $this->facts[] = new ConfigFact(LaravelFacts::EVENT_DISCOVERY, '*', '', 'provider', '', [], $node->getStartLine());
            }
        } elseif ($node instanceof Stmt\Return_ && $node->expr instanceof Expr\Array_ && $this->inSubscribe()) {
            $this->returned($node->expr);
        } elseif ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
            $this->call($node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassMethod && 'subscribe' === $node->name->toLowerString() && null !== $this->scope->className()) {
            array_pop($this->subscribers);
        }

        return null;
    }

    private function call(Expr\CallLike $call): void
    {
        $method = match (true) {
            $call instanceof Expr\StaticCall && $call->class instanceof Node\Name && \in_array(strtolower($call->class->toString()), self::EVENT, true) && $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            $call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier && $this->isDispatcher($call->var) => $call->name->toLowerString(),
            default => null,
        };
        $args = Values::args($call);
        if ('listen' === $method) {
            $this->listen($args, $call->getStartLine());
        } elseif ('subscribe' === $method) {
            $class = Values::className($args[0]->value ?? null);
            if (null !== $class) {
                $this->facts[] = new ConfigFact(LaravelFacts::EVENT_SUBSCRIBER, '*', $class, '', '', [], $call->getStartLine());
            }
        } elseif ('dispatch' === $method || 'until' === $method) {
            $this->dispatched($call instanceof Expr\StaticCall ? 'Event::' . $method : 'events->' . $method, $args[0]->value ?? null, $call->getStartLine());
        } elseif ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name && \in_array(strtolower($call->name->getLast()), ['event', 'broadcast'], true)) {
            $this->dispatched(strtolower($call->name->getLast()), $args[0]->value ?? null, $call->getStartLine());
        } elseif ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && 'illuminate\foundation\application' === strtolower($call->class->toString())
            && $call->name instanceof Node\Identifier && 'configure' === $call->name->toLowerString()) {
            $this->facts[] = new ConfigFact(LaravelFacts::EVENT_DISCOVERY, '*', '', 'default', '', [], $call->getStartLine());
        } elseif ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier && 'withevents' === $call->name->toLowerString()) {
            $this->discovery(Values::arg($args, 0, 'discover')?->value, $call->getStartLine());
        }
    }

    /**
     * `listen(events, listener)`, or `listen(closure)` typed with its events.
     *
     * @param list<Node\Arg> $args
     */
    private function listen(array $args, int $line): void
    {
        $first = $args[0]->value ?? null;
        if ($first instanceof Expr\Closure || $first instanceof Expr\ArrowFunction || self::queued($first) !== $first) {
            $listener = $this->listener($first);
            $closure = self::queued($first);
            $events = $closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction ? self::firstParameterClasses($closure) : [];
        } else {
            $listener = $this->listener($args[1]->value ?? null);
            $events = $first instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $first->items) : [$first];
            $events = array_values(array_map(static fn(?Node $e): ?string => Values::className($e), $events));
        }
        $this->listeners($events, $listener, ['source' => 'Event::listen'], $line);
    }

    /**
     * A provider's `$listen = [Event::class => [Listener::class, …]]` and `$subscribe = [Subscriber::class]`.
     */
    private function properties(Stmt\Class_ $class, string $name): void
    {
        if (null === $class->extends) {
            return;
        }
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if (!$prop->default instanceof Expr\Array_) {
                    continue;
                }
                $kind = $prop->name->toLowerString();
                foreach ('listen' === $kind || 'subscribe' === $kind ? $prop->default->items : [] as $item) {
                    if ('subscribe' === $kind) {
                        $subscriber = Values::className($item->value);
                        if (null !== $subscriber) {
                            $this->facts[] = new ConfigFact(LaravelFacts::EVENT_SUBSCRIBER, '*', $subscriber, '', '', ['provider' => $name], $item->getStartLine());
                        }
                        continue;
                    }
                    $listeners = $item->value instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $item->value->items) : [$item->value];
                    foreach ($listeners as $listener) {
                        $this->listeners([Values::className($item->key)], $this->listener($listener), ['source' => '$listen'], $listener->getStartLine());
                    }
                }
            }
        }
    }

    /**
     * Methods event discovery would register: public `handle*()` and `__invoke()` with a class-typed
     * first parameter, one fact per class of its type.
     */
    private function candidates(Stmt\Class_ $class, string $name): void
    {
        foreach ($class->getMethods() as $method) {
            $lower = $method->name->toLowerString();
            if (!$method->isPublic() || (!str_starts_with($method->name->toString(), 'handle') && '__invoke' !== $lower)) {
                continue;
            }
            foreach (self::firstParameterClasses($method) as $event) {
                $this->facts[] = new ConfigFact(LaravelFacts::LISTENER, '*', $event, $name, $method->name->toString(), ['source' => 'discovery', 'abstract' => $class->isAbstract()], $method->getStartLine());
            }
        }
    }

    /** What a subscriber's `subscribe()` returns: `[Event::class => 'method' | ['m1', 'm2'] | 'Listener@method']`. */
    private function returned(Expr\Array_ $map): void
    {
        $subscriber = $this->subscribers[\count($this->subscribers) - 1]['class'];
        foreach ($map->items as $item) {
            $values = $item->value instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $item->value->items) : [$item->value];
            foreach ($values as $value) {
                $method = Values::string($value);
                $listener = null !== $method && !str_contains($method, '\\') && !str_contains($method, '@') ? [$subscriber, $method, []] : $this->listener($value);
                $this->listeners([Values::className($item->key)], $listener, ['source' => 'subscriber', 'subscriber' => $subscriber], $value->getStartLine());
            }
        }
    }

    /**
     * @param list<?string>                              $events  null for an event that can't be read
     * @param ?array{string, string, array<string, bool>} $listener
     * @param array<string, mixed>                       $data
     */
    private function listeners(array $events, ?array $listener, array $data, int $line): void
    {
        if ($this->inSubscribe() && 'Event::listen' === $data['source']) {
            $data = ['source' => 'subscriber', 'subscriber' => $this->subscribers[\count($this->subscribers) - 1]['class']];
        }
        [$name, $method, $flags] = $listener ?? ['', '', ['dynamic' => true]];
        foreach ([] === $events ? [null] : $events as $event) {
            $this->facts[] = new ConfigFact(LaravelFacts::LISTENER, '*', $event ?? '', $name, $method, [...$data, ...$flags, ...(null === $event ? ['event_dynamic' => true] : [])], $line);
        }
    }

    /**
     * A listener: a class (`handle()` or `__invoke()`), `Class@method`, `[Class::class, 'method']`
     * (`self`, `static`, `$this`), or a closure (queued with `queueable()`).
     *
     * @return ?array{string, string, array<string, bool>} [class or closure, method ('' for the default), flags]
     */
    private function listener(?Node $expr): ?array
    {
        $closure = self::queued($expr);
        if ($closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction) {
            $name = PhpAst::closureName($closure);

            return null === $name ? null : [$name->display, '', ['closure' => true, ...($closure !== $expr ? ['queued' => true] : [])]];
        }
        if ($expr instanceof Expr\Array_ && 2 === \count($expr->items)) {
            $target = $expr->items[0]->value;
            $class = $target instanceof Expr\Variable && 'this' === $target->name ? $this->scope->className() : $this->className($target);
            $method = Values::string($expr->items[1]->value);

            return null === $class || null === $method ? null : [$class, $method, []];
        }
        $class = $expr instanceof Expr\BinaryOp\Concat && null !== ($left = $this->className($expr->left)) && null !== ($right = Values::string($expr->right))
            ? $left . $right // Listener::class . '@handle'
            : $this->className($expr);
        if (null === $class) {
            return null;
        }
        [$class, $method] = explode('@', $class, 2) + [1 => ''];

        return [$class, $method, []];
    }

    /** `X::class`, a class name in a string, `self::class`, `static::class`. */
    private function className(?Node $expr): ?string
    {
        if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name && \in_array($expr->class->toLowerString(), ['self', 'static'], true)) {
            return $this->scope->className();
        }

        return Values::className($expr);
    }

    /** `event(new X)`: the event class; `event('name')`: the name; anything else is dynamic. */
    private function dispatched(string $dispatcher, ?Node $event, int $line): void
    {
        $data = [];
        if ($event instanceof Expr\New_ && $event->class instanceof Node\Name && !$event->class->isSpecialClassName()) {
            $value = $event->class->toString();
        } elseif ($event instanceof Expr\StaticCall && $event->class instanceof Node\Name && !$event->class->isSpecialClassName()) {
            [$value, $data] = [$event->class->toString(), ['factory' => true]];
        } elseif (null !== ($name = Values::className($event))) {
            [$value, $data] = [$name, str_contains($name, '\\') ? [] : ['name' => true]];
        } else {
            [$value, $data] = ['', ['dynamic' => true]];
        }
        $this->facts[] = new ConfigFact(LaravelFacts::EVENT, '*', $this->scope->symbol()->display, $dispatcher, ltrim($value, '\\'), $data, $line);
    }

    /** `withEvents(discover: [paths])`, `withEvents(discover: false)` or `withEvents()` (the default). */
    private function discovery(?Node $discover, int $line): void
    {
        if (null === $discover) {
            return; // the default: app/Listeners
        }
        if (false === Values::bool($discover)) {
            $this->facts[] = new ConfigFact(LaravelFacts::EVENT_DISCOVERY, '*', '', 'off', '', [], $line);

            return;
        }
        $paths = $discover instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $discover->items) : [$discover];
        foreach ($paths as $path) {
            $read = Values::path($path, $this->path);
            $this->facts[] = new ConfigFact(LaravelFacts::EVENT_DISCOVERY, '*', $read ?? '', 'path', '', null === $read ? ['dynamic' => true] : [], $line);
        }
    }

    private function isDispatcher(Expr $expr): bool
    {
        return match (true) {
            $expr instanceof Expr\Variable => \is_string($expr->name) && (\in_array($expr->name, self::RECEIVERS, true) || ($this->inSubscribe() && $expr->name === $this->subscribers[\count($this->subscribers) - 1]['events'])),
            $expr instanceof Expr\PropertyFetch => $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Node\Identifier && \in_array($expr->name->toString(), self::RECEIVERS, true),
            $expr instanceof Expr\FuncCall => $expr->name instanceof Node\Name && 'app' === strtolower($expr->name->toString()) && 'events' === Values::string(Values::args($expr)[0]->value ?? null),
            default => false,
        };
    }

    /** Inside a subscriber's own `subscribe()`, not a closure in it. */
    private function inSubscribe(): bool
    {
        return [] !== $this->subscribers && str_ends_with(strtolower($this->scope->symbol()->display), '::subscribe()');
    }

    /** The closure in `queueable(closure)`; the expression itself otherwise. */
    private static function queued(?Node $expr): ?Node
    {
        return $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && 'queueable' === strtolower($expr->name->getLast())
            ? (Values::args($expr)[0]->value ?? $expr) : $expr;
    }

    /**
     * The classes of a function's first parameter's type (each class of a union).
     *
     * @return list<string>
     */
    private static function firstParameterClasses(Node\FunctionLike $function): array
    {
        $first = $function->getParams()[0] ?? null;
        if (null === $first) {
            return [];
        }
        $type = $first->type instanceof Node\NullableType ? $first->type->type : $first->type;
        $classes = [];
        foreach ($type instanceof Node\UnionType ? $type->types : [$type] as $one) {
            if ($one instanceof Node\Name && !$one->isSpecialClassName()) {
                $classes[] = $one->toString();
            }
        }

        return $classes;
    }
}
