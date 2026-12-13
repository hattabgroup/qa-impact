<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Jobs handed to Laravel's dispatchers (v0.2 stage L5.3), with the symbol that hands them over
 * (ScopeTracker). A job class needs no marker to be dispatched like this: laravel.io's command-bus
 * jobs are plain classes. See LaravelFacts::DISPATCH.
 *
 * - `dispatch()`, `dispatch_sync()`, `dispatch_now()`;
 * - `$this->dispatch()`, `dispatchSync()`, `dispatchNow()` (a controller's DispatchesJobs);
 * - `Bus::dispatch()`, `dispatchSync()`, `dispatchNow()`, `dispatchAfterResponse()`,
 *   `dispatchToQueue()`, and `Bus::chain([…])`, `Bus::batch([…])`;
 * - `Queue::push()`, `pushOn()`, `later()`.
 *
 * The job is `new Job(…)`, or `Job::factory(…)` (a static method of the job class, e.g. laravel.io's
 * `CreateThread::fromRequest()`, with data.factory); anything else is dynamic. A string is not a
 * job (Livewire's `$this->dispatch('event')` sends a browser event) and is not recorded.
 *
 * @internal
 */
final class DispatchCollector extends NodeVisitorAbstract
{
    private const array FUNCTIONS = ['dispatch', 'dispatch_sync', 'dispatch_now'];
    private const array OWN_METHODS = ['dispatch', 'dispatchsync', 'dispatchnow'];
    private const array BUS = ['illuminate\support\facades\bus', 'bus'];
    private const array BUS_METHODS = ['dispatch', 'dispatchsync', 'dispatchnow', 'dispatchafterresponse', 'dispatchtoqueue', 'chain', 'batch'];
    private const array QUEUE = ['illuminate\support\facades\queue', 'queue'];
    /** Queue methods → the position of the job argument */
    private const array QUEUE_METHODS = ['push' => 0, 'pushon' => 1, 'later' => 1];

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        if (!$node instanceof Expr\CallLike || $node->isFirstClassCallable()) {
            return null;
        }
        $dispatcher = match (true) {
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && \in_array(strtolower($node->name->getLast()), self::FUNCTIONS, true) => [$node->name->getLast(), 0],
            $node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable && 'this' === $node->var->name
                && $node->name instanceof Node\Identifier && \in_array($node->name->toLowerString(), self::OWN_METHODS, true) => ['$this->' . $node->name->toString(), 0],
            $node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier => self::facade($node->class, $node->name),
            default => null,
        };
        if (null === $dispatcher) {
            return null;
        }
        [$name, $position] = $dispatcher;
        $job = Values::args($node)[$position]->value ?? null;
        if (null === $job || $job instanceof Node\Scalar\String_) {
            return null;
        }
        foreach ($job instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Expr => $i->value, $job->items) : [$job] as $item) {
            $this->record($name, $item, $node->getStartLine());
        }

        return null;
    }

    /**
     * @return ?array{string, int} the dispatcher's name and the position of the job argument
     */
    private static function facade(Node\Name $class, Node\Identifier $method): ?array
    {
        $facade = strtolower($class->toString());
        $name = $class->getLast() . '::' . $method->toString();

        return match (true) {
            \in_array($facade, self::BUS, true) && \in_array($method->toLowerString(), self::BUS_METHODS, true) => [$name, 0],
            \in_array($facade, self::QUEUE, true) && isset(self::QUEUE_METHODS[$method->toLowerString()]) => [$name, self::QUEUE_METHODS[$method->toLowerString()]],
            default => null,
        };
    }

    private function record(string $dispatcher, Expr $job, int $line): void
    {
        if ($job instanceof Expr\Closure || $job instanceof Expr\ArrowFunction) {
            return; // a queued closure: the closure is its own code, linked where it is written
        }
        $class = null;
        $data = [];
        if ($job instanceof Expr\New_ && $job->class instanceof Node\Name) {
            $class = $this->className($job->class);
        } elseif ($job instanceof Expr\StaticCall && $job->class instanceof Node\Name) {
            $class = $this->className($job->class);
            $data = ['factory' => true];
        }
        if (null === $class) {
            $data = ['dynamic' => true];
        }
        $this->facts[] = new ConfigFact(LaravelFacts::DISPATCH, '*', $this->scope->symbol()->display, $dispatcher, $class ?? '', $data, $line);
    }

    /** The class a name stands for; `self` and `static` are the class around the code. */
    private function className(Node\Name $name): ?string
    {
        return match (strtolower($name->toString())) {
            'self', 'static' => $this->scope->className(),
            'parent' => null,
            default => ltrim($name->toString(), '\\'),
        };
    }
}
