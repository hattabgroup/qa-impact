<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Php\SymbolId;

/**
 * Names every closure and arrow function (ADR 0004) and stores the name on the node
 * (ATTRIBUTE), so SymbolCollector, ReferenceCollector and the adapters' extractors agree:
 *
 *   closure:<parent>@<anchor>[#n]
 *
 * <parent> is the symbol around it: the file's path at top level, else a method, a function or
 * another closure. <anchor> is the call chain the closure is an argument of, with literal
 * arguments kept and the others dropped: `Route::prefix('admin')->get('/users', fn …)` gives
 * `prefix('admin')/get('/users')`. A closure that is not an argument is anchored by what holds it:
 * `$name` (assigned), `['key']` (an array item), `return`, else `closure`. The second closure with
 * the same parent and anchor gets `#2`, and so on, in source order.
 *
 * Runs after NameResolver and before the collectors, in the same traversal.
 *
 * @internal
 */
final class ClosureNamer extends NodeVisitorAbstract
{
    public const string ATTRIBUTE = 'qaImpactClosure';

    private const int MAX_LITERAL = 60;

    /** @var list<SymbolId> the symbol around the code being visited (the file at the bottom) */
    private array $parents;

    /** @var list<string|null> FQN of the enclosing class-like; null for an anonymous class */
    private array $classes = [];

    /** @var list<bool> whether each FunctionLike pushed a parent */
    private array $pushed = [];

    /** @var array<string, int> name → closures seen with it */
    private array $counts = [];

    public function __construct(string $path)
    {
        $this->parents = [SymbolId::file($path)];
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->classes[] = null === $node->name ? null : ($node->namespacedName?->toString() ?? $node->name->toString());
        } elseif ($node instanceof Expr\CallLike && !$node->isFirstClassCallable()) {
            foreach ($node->getArgs() as $arg) {
                if (self::isClosure($arg->value)) {
                    $this->name($arg->value, $this->chain($node));
                }
            }
        } elseif ($node instanceof Expr\Assign && self::isClosure($node->expr)) {
            $this->name($node->expr, $node->var instanceof Expr\Variable && \is_string($node->var->name) ? '$' . $node->var->name : 'closure');
        } elseif ($node instanceof Node\ArrayItem && self::isClosure($node->value)) {
            $key = null === $node->key ? null : self::literal($node->key);
            $this->name($node->value, null === $key ? 'closure' : '[' . $key . ']');
        } elseif ($node instanceof Stmt\Return_ && null !== $node->expr && self::isClosure($node->expr)) {
            $this->name($node->expr, 'return');
        }

        if (self::isClosure($node)) {
            \assert($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction);
            $this->name($node, 'closure');
            $id = $node->getAttribute(self::ATTRIBUTE);
            \assert($id instanceof SymbolId);
            $this->push($id);
        } elseif ($node instanceof Stmt\Function_) {
            $this->push(SymbolId::function($node->namespacedName?->toString() ?? $node->name->toString()));
        } elseif ($node instanceof Stmt\ClassMethod) {
            $class = [] === $this->classes ? null : $this->classes[array_key_last($this->classes)];
            // Methods of anonymous classes belong to the symbol around the class.
            null === $class ? $this->pushed[] = false : $this->push(SymbolId::method($class, $node->name->toString()));
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classes);
        } elseif ($node instanceof Node\FunctionLike && (array_pop($this->pushed) ?? false)) {
            array_pop($this->parents);
        }

        return null;
    }

    private function push(SymbolId $parent): void
    {
        $this->parents[] = $parent;
        $this->pushed[] = true;
    }

    /** Names a closure once: an argument is named when its call is entered, before the closure itself. */
    private function name(Expr $closure, string $anchor): void
    {
        if (null !== $closure->getAttribute(self::ATTRIBUTE)) {
            return;
        }
        $parent = $this->parents[\count($this->parents) - 1];
        $id = SymbolId::closure($parent, $anchor);
        $count = $this->counts[$id->key] = ($this->counts[$id->key] ?? 0) + 1;
        $closure->setAttribute(self::ATTRIBUTE, 1 === $count ? $id : SymbolId::closure($parent, $anchor . '#' . $count));
    }

    /** `a('x')->b()->c(1)` → `a('x')/b()/c(1)`; a static call's class and a call's receiver variable are left out. */
    private function chain(Expr\CallLike $call): string
    {
        $parts = [];
        $node = $call;
        while (true) {
            if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
                $parts[] = self::call($node->name, $node->getArgs());
                $node = $node->var;
                continue;
            }
            if ($node instanceof Expr\StaticCall) {
                $parts[] = self::call($node->name, $node->getArgs());
            } elseif ($node instanceof Expr\FuncCall) {
                $parts[] = self::call($node->name, $node->getArgs());
            } elseif ($node instanceof Expr\New_) {
                $parts[] = 'new ' . self::call($node->class, $node->getArgs());
            }
            break;
        }

        return implode('/', array_reverse($parts));
    }

    /**
     * @param array<Node\Arg> $args
     */
    private static function call(Node $name, array $args): string
    {
        $text = match (true) {
            $name instanceof Node\Identifier => $name->toString(),
            $name instanceof Name => $name->getLast(),
            default => '?',
        };
        $literals = array_values(array_filter(array_map(static fn(Node\Arg $arg): ?string => self::literal($arg->value), $args), static fn(?string $l): bool => null !== $l));

        return $text . '(' . implode(', ', $literals) . ')';
    }

    /** A literal argument as written, short: 'x', 42, true, X::class; null for anything else. */
    private static function literal(Expr $expr): ?string
    {
        $text = match (true) {
            $expr instanceof Scalar\String_ => "'" . addcslashes($expr->value, "'\\") . "'",
            $expr instanceof Scalar\Int_, $expr instanceof Scalar\Float_ => (string) $expr->value,
            $expr instanceof Expr\ConstFetch && \in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true) => strtolower($expr->name->toString()),
            $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Node\Identifier && 'class' === strtolower($expr->name->toString()) => $expr->class->getLast() . '::class',
            default => null,
        };

        return null !== $text && \strlen($text) > self::MAX_LITERAL ? substr($text, 0, self::MAX_LITERAL - 4) . "…'" : $text;
    }

    private static function isClosure(?Node $node): bool
    {
        return $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction;
    }
}
