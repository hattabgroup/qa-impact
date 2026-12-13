<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\PhpAst;

/**
 * Scheduled tasks: `Schedule::command|job|call|exec()` (the facade, routes/console.php in Laravel
 * 11+), the same on a variable typed Illuminate\Console\Scheduling\Schedule (`withSchedule()`, the
 * Console Kernel's `schedule()`, a provider's callback), and `Artisan::command(…)->schedule()`.
 * The calls after the task are its definition: frequency, constraints, overlap. See
 * LaravelFacts::SCHEDULE.
 *
 * @internal
 */
final class ScheduleCollector extends NodeVisitorAbstract
{
    private const array FACADE = ['schedule', 'illuminate\support\facades\schedule'];
    private const array ARTISAN = ['artisan', 'illuminate\support\facades\artisan'];
    private const string SCHEDULE_CLASS = 'illuminate\console\scheduling\schedule';
    private const array TYPES = ['command', 'job', 'call', 'exec'];

    /** @var list<ConfigFact> */
    public array $facts = [];

    /** @var list<list<string>> per function being visited, its parameters typed Schedule */
    private array $variables = [];

    /** @var array<int, true> calls already read as part of a chain */
    private array $consumed = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            $this->variables[] = self::scheduleParameters($node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) {
            if (!isset($this->consumed[spl_object_id($node)])) {
                $this->chain($node);
            }
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\FunctionLike) {
            array_pop($this->variables);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function scheduleParameters(Node\FunctionLike $function): array
    {
        $names = [];
        foreach ($function->getParams() as $param) {
            if ($param->type instanceof Node\Name && self::SCHEDULE_CLASS === strtolower($param->type->toString())
                && $param->var instanceof Expr\Variable && \is_string($param->var->name)) {
                $names[] = $param->var->name;
            }
        }

        return $names;
    }

    /** Reads a chain from its outermost call: the task at its base, the calls after it. */
    private function chain(Expr\MethodCall|Expr\StaticCall $top): void
    {
        $after = [];
        for ($call = $top; ; $call = $call->var) {
            $this->consumed[spl_object_id($call)] = true;
            if (!$call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
                return;
            }
            $method = $call->name->toLowerString();
            if ($call instanceof Expr\StaticCall) {
                $class = $call->class instanceof Node\Name ? strtolower($call->class->toString()) : '';
                if (\in_array($class, self::FACADE, true) && \in_array($method, self::TYPES, true)) {
                    $this->task($method, $call, $after);
                }

                return;
            }
            if ($call->var instanceof Expr\Variable && \is_string($call->var->name) && \in_array($method, self::TYPES, true)
                && \in_array($call->var->name, array_merge(...$this->variables ?: [[]]), true)) {
                $this->task($method, $call, $after);

                return;
            }
            if ('schedule' === $method) {
                // Artisan::command('name', fn)->purpose(…)->schedule(): the closure command, scheduled.
                $base = $call->var;
                while ($base instanceof Expr\MethodCall) {
                    $this->consumed[spl_object_id($base)] = true;
                    $base = $base->var;
                }
                if ($base instanceof Expr\StaticCall && $base->class instanceof Node\Name && \in_array(strtolower($base->class->toString()), self::ARTISAN, true)
                    && $base->name instanceof Node\Identifier && 'command' === $base->name->toLowerString() && !$base->isFirstClassCallable()) {
                    $this->consumed[spl_object_id($base)] = true;
                    $signature = Values::string(Values::arg(Values::args($base), 0, 'signature')?->value);
                    $name = null === $signature ? '' : CommandCollector::nameOf($signature);
                    $this->add('command', '' === $name ? null : $name, '', $after, $call->getStartLine());
                }

                return;
            }
            if (!$call->var instanceof Expr\MethodCall && !$call->var instanceof Expr\StaticCall) {
                return;
            }
            array_unshift($after, self::render($call));
        }
    }

    /**
     * @param list<string> $after
     */
    private function task(string $type, Expr\MethodCall|Expr\StaticCall $call, array $after): void
    {
        $args = Values::args($call);
        $first = $args[0]->value ?? null;
        $line = $call->getStartLine();
        switch ($type) {
            case 'command':
                // A command name with its arguments ('invoices:send --force'), or a command class.
                $text = Values::string($first);
                $class = null === $text || (str_contains($text, '\\') && !str_contains($text, ' ')) ? Values::className($first) : null;
                $parameters = isset($args[1]) ? ' ' . self::value($args[1]->value) : '';
                if (null !== $class) {
                    $this->add('command', ltrim($class, '\\'), trim($parameters), $after, $line, ['class' => true]);
                } else {
                    $name = null === $text ? null : CommandCollector::nameOf($text);
                    $this->add('command', '' === $name ? null : $name, trim(substr((string) $text, \strlen((string) $name)) . $parameters), $after, $line);
                }
                break;
            case 'job':
                // new Job(…), or the job's class.
                $class = $first instanceof Expr\New_ && $first->class instanceof Node\Name ? $first->class->toString() : Values::className($first);
                $this->add('job', null === $class ? null : ltrim($class, '\\'), '', $after, $line);
                break;
            case 'call':
                $this->add('call', self::callable($first), '', $after, $line);
                break;
            default:
                $this->add('exec', Values::string($first), '', $after, $line);
        }
    }

    /** What a scheduled call runs: a closure's name, `Class::method`, or an invokable's `Class::__invoke`. */
    private static function callable(?Node $expr): ?string
    {
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            $symbol = PhpAst::closureName($expr);

            return null === $symbol ? null : (string) $symbol;
        }
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return ltrim($expr->class->toString(), '\\') . '::__invoke';
        }
        if ($expr instanceof Expr\Array_ && 2 === \count($expr->items)) {
            $class = Values::className($expr->items[0]->value ?? null);
            $method = Values::string($expr->items[1]->value ?? null);

            return null === $class || null === $method ? null : ltrim($class, '\\') . '::' . $method;
        }
        $text = Values::string($expr);
        if (null !== $text && 1 === preg_match('/^\\\\?([A-Za-z_][\w\\\\]*)@(\w+)$/', $text, $m)) {
            return $m[1] . '::' . $m[2];
        }

        return null;
    }

    /**
     * @param list<string>          $after
     * @param array<string, mixed>  $data
     */
    private function add(string $type, ?string $target, string $parameters, array $after, int $line, array $data = []): void
    {
        $this->facts[] = new ConfigFact(LaravelFacts::SCHEDULE, '*', $type, $target ?? '', implode('->', $after), array_filter([
            'parameters' => '' === $parameters ? null : $parameters,
            'target_dynamic' => null === $target ?: null,
            ...$data,
        ], static fn(mixed $v): bool => null !== $v), $line);
    }

    /** `dailyAt('08:00')` as written, a computed argument as `…`. */
    private static function render(Expr\MethodCall $call): string
    {
        $name = $call->name instanceof Node\Identifier ? $call->name->toString() : '?';

        return $name . '(' . implode(', ', array_map(static fn(Node\Arg $a): string => self::value($a->value), Values::args($call))) . ')';
    }

    private static function value(Node $expr): string
    {
        if ($expr instanceof Expr\Array_) {
            return '[' . implode(', ', array_map(static fn(?Node\ArrayItem $i): string => null === $i ? '' : (null === $i->key ? '' : self::value($i->key) . ' => ') . self::value($i->value), $expr->items)) . ']';
        }
        $string = Values::string($expr);
        if (null !== $string) {
            return "'" . $string . "'";
        }
        if ($expr instanceof Node\Scalar\Int_ || $expr instanceof Node\Scalar\Float_) {
            return (string) $expr->value;
        }
        if ($expr instanceof Expr\ConstFetch) {
            return $expr->name->toString();
        }
        $class = Values::className($expr);

        return null === $class ? '…' : ltrim($class, '\\') . '::class';
    }
}
