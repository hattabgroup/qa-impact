<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * What runs on a model's events (v0.2 stage L5.5). See LaravelFacts::MODEL_EVENT.
 *
 * - observers: `User::observe(UserObserver::class)` (a class, a list, `new UserObserver`) and
 *   `#[ObservedBy([UserObserver::class])]` on the model;
 * - closures: `static::created(function (User $user) {…})` in a model's `booted()`, or
 *   `User::created(…)` anywhere, `queueable()` included;
 * - a model's `$dispatchesEvents = ['created' => UserCreated::class]`.
 *
 * @internal
 */
final class ModelEventCollector extends NodeVisitorAbstract
{
    /** The events Eloquent fires on a model (Model::getObservableEvents()) */
    public const array EVENTS = ['retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved', 'restoring', 'restored', 'replicating', 'trashed', 'deleting', 'deleted', 'forceDeleting', 'forceDeleted'];
    private const string OBSERVED_BY = 'illuminate\database\eloquent\attributes\observedby';

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
            $model = $node->namespacedName->toString();
            foreach ($node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if (self::OBSERVED_BY === strtolower($attribute->name->toString())) {
                        $this->observers($model, $attribute->args[0]->value ?? null, 'attribute', $attribute->getStartLine());
                    }
                }
            }
            $this->dispatchesEvents($node, $model);
        } elseif ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable()) {
            $model = $this->className($node->class);
            $method = $node->name->toString();
            $args = Values::args($node);
            if (null === $model) {
                return null;
            }
            if ('observe' === strtolower($method)) {
                $this->observers($model, $args[0]->value ?? null, 'observe', $node->getStartLine());
            } elseif (null !== ($event = self::event($method))) {
                $this->closure($model, $event, $args[0]->value ?? null, $node->getStartLine());
            }
        }

        return null;
    }

    /** `X::class`, `[X::class, …]`, `new X` */
    private function observers(string $model, ?Node $observers, string $source, int $line): void
    {
        foreach ($observers instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $observers->items) : [$observers] as $observer) {
            $class = $observer instanceof Expr\New_ && $observer->class instanceof Node\Name ? $this->className($observer->class) : Values::className($observer);
            $this->facts[] = new ConfigFact(LaravelFacts::MODEL_EVENT, '*', $model, '', $class ?? '', ['source' => $source, ...(null === $class ? ['dynamic' => true] : [])], $line);
        }
    }

    private function closure(string $model, string $event, ?Node $callback, int $line): void
    {
        $queued = $callback instanceof Expr\FuncCall && $callback->name instanceof Node\Name && 'queueable' === strtolower($callback->name->getLast());
        $closure = $queued ? (Values::args($callback)[0]->value ?? null) : $callback;
        if (!$closure instanceof Expr\Closure && !$closure instanceof Expr\ArrowFunction) {
            return; // `User::saved()` with no closure is something else
        }
        $name = PhpAst::closureName($closure);
        if (null !== $name) {
            $this->facts[] = new ConfigFact(LaravelFacts::MODEL_EVENT, '*', $model, $event, $name->display, ['source' => 'closure', ...($queued ? ['queued' => true] : [])], $line);
        }
    }

    /** `protected $dispatchesEvents = ['created' => UserCreated::class]` */
    private function dispatchesEvents(Stmt\Class_ $class, string $model): void
    {
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ('dispatchesevents' !== $prop->name->toLowerString() || !$prop->default instanceof Expr\Array_) {
                    continue;
                }
                foreach ($prop->default->items as $item) {
                    $event = self::event((string) Values::string($item->key));
                    $target = Values::className($item->value);
                    if (null !== $event && null !== $target) {
                        $this->facts[] = new ConfigFact(LaravelFacts::MODEL_EVENT, '*', $model, $event, $target, ['source' => 'dispatches_events'], $item->getStartLine());
                    }
                }
            }
        }
    }

    /** The event a method is named after, as Eloquent spells it (`forceDeleted`). */
    private static function event(string $method): ?string
    {
        foreach (self::EVENTS as $event) {
            if (0 === strcasecmp($event, $method)) {
                return $event;
            }
        }

        return null;
    }

    private function className(Node\Name $name): ?string
    {
        return match (strtolower($name->toString())) {
            'self', 'static' => $this->scope->className(),
            'parent' => null,
            default => ltrim($name->toString(), '\\'),
        };
    }
}
