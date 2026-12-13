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
 * Container bindings of a class to an abstract type (v0.2 stage L5.1). See LaravelFacts::BINDING.
 *
 * - `bind`, `singleton`, `scoped` (and their `…If` forms) on the container: `$this->app`, `app()`,
 *   the `App` facade, `Container::getInstance()`, or a variable named `$app` or `$container`;
 * - contextual bindings, `->when(Consumer::class)->needs(Abstract::class)->give(Concrete::class)`;
 * - a service provider's `$bindings` and `$singletons`;
 * - `#[Bind]`, `#[BindWhen]` on the abstract type, with `#[Singleton]`/`#[Scoped]` for the lifetime.
 *
 * A closure concrete is read from its return type, or from what it returns when that is one class
 * (`new X`, `$app->make(X::class)`); otherwise the concrete is '' (unresolved). A string abstract
 * such as 'payment' is recorded with `alias`: it has no type for callers to be typed against, but a
 * facade's accessor may name it.
 *
 * @internal
 */
final class BindingCollector extends NodeVisitorAbstract
{
    private const array METHODS = ['bind' => 'bind', 'bindif' => 'bind', 'singleton' => 'singleton', 'singletonif' => 'singleton', 'scoped' => 'scoped', 'scopedif' => 'scoped'];
    private const array APP_FACADE = ['app', 'illuminate\support\facades\app'];
    private const array CONTAINER_CLASSES = ['illuminate\container\container', 'illuminate\foundation\application'];
    private const array VARIABLES = ['app', 'container'];
    private const string ATTRIBUTES = 'illuminate\container\attributes\\';

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike && null !== $node->namespacedName) {
            $this->attributes($node, $node->namespacedName->toString());
            if ($node instanceof Stmt\Class_) {
                $this->properties($node);
            }
        } elseif ($node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable()) {
            $method = $node->name->toLowerString();
            if (isset(self::METHODS[$method]) && self::isContainer($node->var)) {
                $this->binding(self::METHODS[$method], Values::args($node), $node->getStartLine());
            } elseif ('give' === $method) {
                $this->contextual($node);
            }
        } elseif ($node instanceof Expr\StaticCall && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable()
            && $node->class instanceof Node\Name && \in_array(strtolower($node->class->toString()), self::APP_FACADE, true)
            && isset(self::METHODS[$node->name->toLowerString()])) {
            $this->binding(self::METHODS[$node->name->toLowerString()], Values::args($node), $node->getStartLine());
        }

        return null;
    }

    /**
     * @param list<Node\Arg> $args
     */
    private function binding(string $lifetime, array $args, int $line): void
    {
        $abstractArg = Values::arg($args, 0, 'abstract')?->value;
        $abstract = self::classOf($abstractArg);
        $alias = null === $abstract ? Values::string($abstractArg) : null;
        $concrete = Values::arg($args, 1, 'concrete')?->value;
        if ((null === $abstract && null === $alias) || null === $concrete || ($concrete instanceof Expr\ConstFetch && 'null' === $concrete->name->toLowerString())) {
            return; // a computed abstract, or the class bound to itself
        }
        $this->add($abstract ?? (string) $alias, $lifetime, self::concrete($concrete), null === $alias ? [] : ['alias' => true], $line);
    }

    /** `->when(Consumer::class)->needs(Abstract::class)->give(Concrete::class)` */
    private function contextual(Expr\MethodCall $give): void
    {
        $needs = $give->var;
        if (!$needs instanceof Expr\MethodCall || !$needs->name instanceof Node\Identifier || 'needs' !== $needs->name->toLowerString() || $needs->isFirstClassCallable()) {
            return;
        }
        $when = $needs->var;
        if (!$when instanceof Expr\MethodCall || !$when->name instanceof Node\Identifier || 'when' !== $when->name->toLowerString() || $when->isFirstClassCallable() || !self::isContainer($when->var)) {
            return;
        }
        $abstract = self::classOf(Values::arg(Values::args($needs), 0, 'abstract')?->value);
        if (null === $abstract) {
            return; // a primitive ('$limit') or a computed abstract
        }
        $consumers = [];
        $concreteArg = Values::arg(Values::args($when), 0, 'concrete')?->value;
        foreach ($concreteArg instanceof Expr\Array_ ? array_map(static fn(Node\ArrayItem $i): Node => $i->value, $concreteArg->items) : [$concreteArg] as $item) {
            $class = self::classOf($item);
            if (null !== $class) {
                $consumers[] = $class;
            }
        }
        $concrete = Values::arg(Values::args($give), 0, 'implementation')?->value;
        $this->add($abstract, 'contextual', null === $concrete ? '' : self::concrete($concrete), ['when' => $consumers], $give->getStartLine());
    }

    /** A service provider's `public $bindings = [A::class => B::class]` and `$singletons`. */
    private function properties(Stmt\Class_ $class): void
    {
        if (null === $class->extends) {
            return;
        }
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                $name = $prop->name->toLowerString();
                if (('bindings' !== $name && 'singletons' !== $name) || !$prop->default instanceof Expr\Array_) {
                    continue;
                }
                foreach ($prop->default->items as $item) {
                    $abstract = self::classOf($item->key);
                    $alias = null === $abstract ? Values::string($item->key) : null;
                    if (null !== $abstract || null !== $alias) {
                        $this->add($abstract ?? (string) $alias, 'bindings' === $name ? 'bind' : 'singleton', self::concrete($item->value), ['source' => 'property', ...(null === $alias ? [] : ['alias' => true])], $item->getStartLine());
                    }
                }
            }
        }
    }

    /** `#[Bind(Concrete::class, environments: […])]`, `#[BindWhen(Concrete::class, fn …)]` on the abstract. */
    private function attributes(Stmt\ClassLike $class, string $abstract): void
    {
        $lifetime = 'bind';
        $bindings = [];
        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $name = strtolower($attribute->name->toString());
                if (!str_starts_with($name, self::ATTRIBUTES)) {
                    continue;
                }
                $kind = substr($name, \strlen(self::ATTRIBUTES));
                if ('singleton' === $kind || 'scoped' === $kind) {
                    $lifetime = $kind;
                } elseif ('bind' === $kind || 'bindwhen' === $kind) {
                    $concrete = self::classOf(Values::arg($attribute->args, 0, 'concrete')?->value) ?? '';
                    $data = ['source' => 'attribute'];
                    if ('bindwhen' === $kind) {
                        $data['condition'] = true;
                    } else {
                        $environments = Values::arg($attribute->args, 1, 'environments');
                        $data['environments'] = null === $environments ? ['*'] : (Values::strings([$environments]) ?? ['?']);
                    }
                    $bindings[] = [$concrete, $data, $attribute->getStartLine()];
                }
            }
        }
        foreach ($bindings as [$concrete, $data, $line]) {
            $this->add($abstract, $lifetime, $concrete, $data, $line);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function add(string $abstract, string $lifetime, string $concrete, array $data, int $line): void
    {
        $this->facts[] = new ConfigFact(LaravelFacts::BINDING, '*', $abstract, $lifetime, $concrete, $data, $line);
    }

    /** The class a concrete names: a class, or what a closure returns; '' when that can't be read. */
    private static function concrete(Node $expr): string
    {
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            $type = $expr->returnType instanceof Node\NullableType ? $expr->returnType->type : $expr->returnType;
            if ($type instanceof Node\Name && !$type->isSpecialClassName()) {
                return ltrim($type->toString(), '\\');
            }
            $returned = $expr instanceof Expr\ArrowFunction ? [$expr->expr] : array_map(
                static fn(Stmt\Return_ $r): ?Expr => $r->expr,
                (new NodeFinder())->findInstanceOf($expr->stmts, Stmt\Return_::class),
            );
            $classes = [];
            foreach ($returned as $value) {
                $class = self::created($value);
                if (null === $class) {
                    return '';
                }
                $classes[strtolower($class)] = $class;
            }

            return 1 === \count($classes) ? (string) reset($classes) : '';
        }

        return self::classOf($expr) ?? '';
    }

    /** `new X(…)`, `$app->make(X::class)`, `app(X::class)`, `resolve(X::class)` */
    private static function created(?Expr $expr): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name && !$expr->class->isSpecialClassName()) {
            return ltrim($expr->class->toString(), '\\');
        }
        if ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier && \in_array($expr->name->toLowerString(), ['make', 'get'], true) && !$expr->isFirstClassCallable()) {
            return self::classOf(Values::args($expr)[0]->value ?? null);
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && \in_array(strtolower($expr->name->toString()), ['app', 'resolve'], true) && !$expr->isFirstClassCallable()) {
            return self::classOf(Values::args($expr)[0]->value ?? null);
        }

        return null;
    }

    /** A class: `X::class`, or a namespaced class name in a string; null for an alias or a computed value. */
    private static function classOf(?Node $expr): ?string
    {
        $class = Values::className($expr);
        if (null === $class || (!$expr instanceof Expr\ClassConstFetch && !str_contains($class, '\\'))) {
            return null;
        }

        return ltrim($class, '\\');
    }

    private static function isContainer(Expr $expr): bool
    {
        return match (true) {
            $expr instanceof Expr\PropertyFetch => $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Node\Identifier && 'app' === $expr->name->toString(),
            $expr instanceof Expr\FuncCall => $expr->name instanceof Node\Name && 'app' === strtolower($expr->name->toString()) && [] === $expr->args,
            $expr instanceof Expr\Variable => \is_string($expr->name) && \in_array($expr->name, self::VARIABLES, true),
            $expr instanceof Expr\StaticCall => $expr->class instanceof Node\Name && \in_array(strtolower($expr->class->toString()), self::CONTAINER_CLASSES, true)
                && $expr->name instanceof Node\Identifier && 'getinstance' === $expr->name->toLowerString(),
            default => false,
        };
    }
}
