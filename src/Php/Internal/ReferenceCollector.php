<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Model\Strength;
use QaImpact\Php\PhpAnalysisFeatures;
use QaImpact\Php\Reference;
use QaImpact\Php\ReferenceKind;
use QaImpact\Php\SymbolId;
use QaImpact\Php\UnresolvedReason;
use QaImpact\Php\UnresolvedReference;

/**
 * Extracts references from method and function bodies with a light, flow-insensitive type scope:
 *
 *   - `$this->m()`, `self::m()`, `parent::m()`, `X::m()`, `new X`, `X::CONST`, `f()`  → proven
 *   - `$this->prop->m()` via typed / promoted / @var-documented properties (Magento DI)  → inferred
 *   - `$x->m()` via typed parameters, `@param`, `$x = new X`, inline `@var`              → inferred
 *   - `$this->xFactory->create()->m()` (Magento generated factory returns X)             → inferred
 *   - `static::m()` (late static binding), `$this->m()` inside a trait                   → inferred
 *
 * Anything else is recorded as an UnresolvedReference with a reason, never dropped silently.
 *
 * With named closures (ClosureNamer), code inside a closure is the closure's, and the symbol around
 * it gets a `closure` reference to it: running that code may run the closure.
 *
 * With container resolution, `app(X::class)`, `resolve(X::class)`, `app()->make(X::class)`,
 * `App::make(X::class)` and `$this->app->make(X::class)` evaluate to an X (inferred: the container may
 * bind another class to X). A computed id is an UnresolvedReference (`container_resolution`).
 *
 * @internal
 */
final class ReferenceCollector extends NodeVisitorAbstract
{
    private const int MAX_EXPRESSION_LENGTH = 120;


    /** @var list<Reference> */
    private array $references = [];

    /** @var list<UnresolvedReference> */
    private array $unresolved = [];

    /** @var array<string, true> */
    private array $seen = [];

    /** @var list<ClassContext> */
    private array $classes = [];

    /** @var array<int, SymbolId> enclosing symbol for the code being visited (the file at the bottom) */
    private array $sources;

    /** @var array<int, array<string, list<string>>> variable name → class FQNs, one scope per function */
    private array $scopes = [[]];

    /** @var array<int, true> resolutions (spl_object_id) whose computed id the call on their result reported; the tree is shared (PhpAst), so it is not marked */
    private array $containerReported = [];

    /** @var list<bool> whether each FunctionLike pushed a source symbol */
    private array $pushedSource = [];

    public function __construct(
        private readonly TypeResolver $types,
        private readonly string $code,
        string $path,
        private readonly PhpAnalysisFeatures $features = new PhpAnalysisFeatures(),
    ) {
        $this->sources = [SymbolId::file($path)];
    }

    /**
     * @return list<Reference>
     */
    public function references(): array
    {
        return $this->references;
    }

    /**
     * @return list<UnresolvedReference>
     */
    public function unresolved(): array
    {
        return $this->unresolved;
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->enterClassLike($node);
        } elseif ($node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) {
            $this->enterFunction($node);
        } elseif ($node instanceof Expr\Closure) {
            $this->enterClosure($node);
        } elseif ($node instanceof Expr\ArrowFunction) {
            $this->enterArrowFunction($node);
        } elseif ($node instanceof Stmt\TraitUse) {
            $this->traitUse($node);
        } elseif ($node instanceof Expr\Assign) {
            $this->assign($node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $this->methodCall($node);
        } elseif ($node instanceof Expr\StaticCall) {
            $this->staticCall($node);
        } elseif ($node instanceof Expr\New_) {
            $this->newExpression($node);
        } elseif ($node instanceof Expr\FuncCall) {
            $this->functionCall($node);
        } elseif ($node instanceof Expr\ClassConstFetch) {
            $this->constFetch($node);
        }

        if ($node instanceof Stmt && !$node instanceof Stmt\ClassLike && !$node instanceof Stmt\ClassMethod && !$node instanceof Stmt\Function_) {
            $this->inlineVarDocs($node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classes);
        } elseif ($node instanceof Node\FunctionLike) {
            array_pop($this->scopes);
            if (array_pop($this->pushedSource) ?? false) {
                array_pop($this->sources);
            }
        }

        return null;
    }

    // --- declarations -----------------------------------------------------------------------

    private function enterClassLike(Stmt\ClassLike $node): void
    {
        $fqn = null === $node->name ? null : ($node->namespacedName?->toString() ?? $node->name->toString());
        $parent = $node instanceof Stmt\Class_ && null !== $node->extends ? $node->extends->toString() : null;
        $context = new ClassContext($fqn, $parent, $node instanceof Stmt\Trait_);
        $this->classes[] = $context;

        foreach ($node->stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassMethod) {
                $context->methods[$stmt->name->toLowerString()] = true;
                $context->returnTypes[$stmt->name->toLowerString()] = $this->types->fromNode($stmt->returnType, $fqn, $parent)
                    ?: $this->docTypes($stmt->getDocComment(), 'return', null, $fqn, $parent);
                if ('__construct' === $stmt->name->toLowerString()) {
                    foreach ($stmt->params as $param) {
                        if (0 !== $param->flags && $param->var instanceof Expr\Variable && \is_string($param->var->name)) {
                            $context->propertyTypes[$param->var->name] = $this->types->fromNode($param->type, $fqn, $parent)
                                ?: $this->docTypes($stmt->getDocComment(), 'param', $param->var->name, $fqn, $parent);
                        }
                    }
                }
            } elseif ($stmt instanceof Stmt\Property) {
                foreach ($stmt->props as $prop) {
                    $context->propertyTypes[$prop->name->toString()] = $this->types->fromNode($stmt->type, $fqn, $parent)
                        ?: $this->docTypes($stmt->getDocComment(), 'var', null, $fqn, $parent);
                }
            }
        }

        if (null === $fqn) {
            return;
        }
        $source = SymbolId::classLike($fqn);
        $line = $node->getStartLine();
        if ($node instanceof Stmt\Class_) {
            if (null !== $node->extends) {
                $this->addReference($source, SymbolId::classLike($node->extends->toString()), ReferenceKind::Extends, Strength::Proven, $line);
            }
            foreach ($node->implements as $interface) {
                $this->addReference($source, SymbolId::classLike($interface->toString()), ReferenceKind::Implements, Strength::Proven, $line);
            }
        } elseif ($node instanceof Stmt\Interface_) {
            foreach ($node->extends as $interface) {
                $this->addReference($source, SymbolId::classLike($interface->toString()), ReferenceKind::Extends, Strength::Proven, $line);
            }
        } elseif ($node instanceof Stmt\Enum_) {
            foreach ($node->implements as $interface) {
                $this->addReference($source, SymbolId::classLike($interface->toString()), ReferenceKind::Implements, Strength::Proven, $line);
            }
        }
    }

    private function traitUse(Stmt\TraitUse $node): void
    {
        $class = $this->currentClass();
        if (null === $class?->fqn) {
            return;
        }
        foreach ($node->traits as $trait) {
            $this->addReference(SymbolId::classLike($class->fqn), SymbolId::classLike($trait->toString()), ReferenceKind::UsesTrait, Strength::Proven, $node->getStartLine());
        }
    }

    private function enterFunction(Stmt\ClassMethod|Stmt\Function_ $node): void
    {
        $class = $this->currentClass();
        $pushed = false;
        if ($node instanceof Stmt\Function_) {
            $this->sources[] = SymbolId::function($node->namespacedName?->toString() ?? $node->name->toString());
            $pushed = true;
        } elseif (null !== $class?->fqn) {
            $this->sources[] = SymbolId::method($class->fqn, $node->name->toString());
            $pushed = true;
        } // methods of anonymous classes stay attributed to the enclosing symbol

        $this->pushedSource[] = $pushed;
        $this->scopes[] = $this->paramScope($node, []);
    }

    private function enterClosure(Expr\Closure $node): void
    {
        $parent = $this->scope();
        $inherited = [];
        foreach ($node->uses as $use) {
            if (\is_string($use->var->name) && isset($parent[$use->var->name])) {
                $inherited[$use->var->name] = $parent[$use->var->name];
            }
        }
        $this->pushedSource[] = $this->enterNamedClosure($node);
        $this->scopes[] = $this->paramScope($node, $inherited);
    }

    private function enterArrowFunction(Expr\ArrowFunction $node): void
    {
        $this->pushedSource[] = $this->enterNamedClosure($node);
        $this->scopes[] = $this->paramScope($node, $this->scope());
    }

    /** With named closures: links the code around the closure to it, and makes it the source. */
    private function enterNamedClosure(Expr\Closure|Expr\ArrowFunction $node): bool
    {
        if (!$this->features->namedClosures) {
            return false;
        }
        $id = $node->getAttribute(ClosureNamer::ATTRIBUTE);
        \assert($id instanceof SymbolId);
        $this->addReference($this->source(), $id, ReferenceKind::Closure, Strength::Proven, $node->getStartLine());
        $this->sources[] = $id;

        return true;
    }

    /**
     * @param array<string, list<string>> $scope
     *
     * @return array<string, list<string>>
     */
    private function paramScope(Node\FunctionLike $node, array $scope): array
    {
        $class = $this->currentClass();
        $doc = $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_ ? $node->getDocComment() : null;
        foreach ($node->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && \is_string($param->var->name)) {
                $types = $this->types->fromNode($param->type, $class?->fqn, $class?->parent)
                    ?: $this->docTypes($doc, 'param', $param->var->name, $class?->fqn, $class?->parent);
                if ([] !== $types) {
                    $scope[$param->var->name] = $types;
                }
            }
        }

        return $scope;
    }

    // --- type tracking ----------------------------------------------------------------------

    private function assign(Expr\Assign $node): void
    {
        if (!$node->var instanceof Expr\Variable || !\is_string($node->var->name)) {
            return;
        }
        [$types] = $this->typeOf($node->expr);
        if ([] !== $types) {
            $this->setVariableType($node->var->name, $types);
        }
    }

    /** `/** @var Foo $foo *\/` in front of a statement types `$foo` from here on. */
    private function inlineVarDocs(Stmt $node): void
    {
        $doc = $node->getDocComment();
        if (null === $doc || [] === $this->scopes || !str_contains($doc->getText(), '@var')) {
            return;
        }
        $class = $this->currentClass();
        preg_match_all('/@var\s+(?<type>[^\s$]+)\s+\$(?<var>\w+)/', $doc->getText(), $matches, \PREG_SET_ORDER);
        foreach ($matches as $m) {
            $types = $this->types->fromDocType($m['type'], $class?->fqn, $class?->parent);
            if ([] !== $types) {
                $this->setVariableType($m['var'], $types);
            }
        }
    }

    /**
     * The class types an expression evaluates to, as far as this file can tell.
     *
     * @return array{list<string>, Strength, ?string, UnresolvedReason} types, strength, explanation, reason when empty
     */
    private function typeOf(Expr $expr): array
    {
        $class = $this->currentClass();

        $service = $this->containerArgument($expr);
        if (null !== $service) {
            $resolved = $this->containerClass($service);

            return null === $resolved
                ? [[], Strength::Inferred, null, UnresolvedReason::ContainerResolution]
                : [[$resolved], Strength::Inferred, 'container resolution', UnresolvedReason::UnknownReceiverType];
        }

        if ($expr instanceof Expr\Variable && 'this' === $expr->name) {
            if (null === $class) {
                return [[], Strength::Inferred, null, UnresolvedReason::UnknownReceiverType];
            }
            if (null === $class->fqn) {
                return [[], Strength::Inferred, null, UnresolvedReason::AnonymousClass];
            }

            return $class->isTrait
                ? [[$class->fqn], Strength::Inferred, '$this inside trait', UnresolvedReason::UnknownReceiverType]
                : [[$class->fqn], Strength::Proven, null, UnresolvedReason::UnknownReceiverType];
        }

        if ($expr instanceof Expr\Variable && \is_string($expr->name)) {
            return [$this->scope()[$expr->name] ?? [], Strength::Inferred, 'variable $' . $expr->name, UnresolvedReason::UnknownReceiverType];
        }

        if (($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch)
            && $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Identifier) {
            if (null !== $class && null === $class->fqn) {
                return [[], Strength::Inferred, null, UnresolvedReason::AnonymousClass];
            }

            return [$class?->propertyTypes[$expr->name->toString()] ?? [], Strength::Inferred, 'property $' . $expr->name->toString(), UnresolvedReason::UnknownReceiverType];
        }

        if ($expr instanceof Expr\MethodCall && $expr->var instanceof Expr\Variable && 'this' === $expr->var->name
            && $expr->name instanceof Identifier && null !== $class?->fqn) {
            return [$class->returnTypes[$expr->name->toLowerString()] ?? [], Strength::Inferred, 'return type of ' . $expr->name->toString() . '()', UnresolvedReason::UnknownReceiverType];
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Name) {
            return [$this->className($expr->class) ?? [], Strength::Proven, null, UnresolvedReason::UnknownReceiverType];
        }

        // Eloquent: Post::query() is a query on Post, whose scopes `->published()` and `->scopes(['published'])` call.
        if ($this->features->eloquentScopes && $expr instanceof Expr\StaticCall && $expr->class instanceof Name
            && $expr->name instanceof Identifier && 'query' === $expr->name->toLowerString()) {
            $models = $this->className($expr->class) ?? [];
            if (1 === \count($models)) {
                return [$models, Strength::Inferred, 'query on ' . $models[0], UnresolvedReason::UnknownReceiverType];
            }
        }

        // Magento's generated factories: XFactory::create() returns an X.
        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $expr->name instanceof Identifier && 'create' === $expr->name->toLowerString()) {
            [$factories, , $factoryVia] = $this->typeOf($expr->var);
            if (1 === \count($factories) && 1 === preg_match('/^(.*[^\\\\])Factory$/', $factories[0], $m)) {
                return [[$m[1]], Strength::Inferred, 'factory create()' . (null === $factoryVia ? '' : ' on ' . $factoryVia), UnresolvedReason::UnknownReceiverType];
            }
        }

        return [[], Strength::Inferred, null, UnresolvedReason::UnknownReceiverType];
    }

    // --- container resolution ---------------------------------------------------------------

    /** A resolution with a computed id, unless the call on its result reported it. */
    private function containerSite(Expr\CallLike $node): void
    {
        $service = $this->containerArgument($node);
        if (null !== $service && null === $this->containerClass($service) && !isset($this->containerReported[spl_object_id($node)])) {
            $this->addUnresolved(UnresolvedReason::ContainerResolution, $node, null);
        }
    }

    /** The service id of a container resolution, or null when the expression is not one (or the feature is off). */
    private function containerArgument(Expr $expr): ?Expr
    {
        if (!$this->features->containerResolution || !$expr instanceof Expr\CallLike || $expr->isFirstClassCallable()) {
            return null;
        }
        $resolves = match (true) {
            $expr instanceof Expr\FuncCall => $expr->name instanceof Name && \in_array(strtolower($expr->name->getLast()), ['app', 'resolve'], true),
            $expr instanceof Expr\MethodCall, $expr instanceof Expr\NullsafeMethodCall => $expr->name instanceof Identifier && 'make' === $expr->name->toLowerString() && self::isContainer($expr->var),
            $expr instanceof Expr\StaticCall => $expr->name instanceof Identifier && 'make' === $expr->name->toLowerString()
                && $expr->class instanceof Name && \in_array(strtolower($expr->class->toString()), ['app', 'illuminate\\support\\facades\\app'], true),
            default => false,
        };

        return $resolves ? ($expr->getArgs()[0] ?? null)?->value : null;
    }

    /** `app()` and `$this->app`, Laravel's container. */
    private static function isContainer(Expr $expr): bool
    {
        return ($expr instanceof Expr\FuncCall && $expr->name instanceof Name && 'app' === strtolower($expr->name->getLast()) && [] === $expr->args)
            || ($expr instanceof Expr\PropertyFetch && $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Identifier && 'app' === $expr->name->toString());
    }

    /** `X::class` or a fully qualified class name in a string; null for a computed id or an alias such as 'cache'. */
    private function containerClass(Expr $service): ?string
    {
        if ($service instanceof Expr\ClassConstFetch && $service->class instanceof Name && $service->name instanceof Identifier && 'class' === $service->name->toLowerString()) {
            return $this->className($service->class)[0] ?? null;
        }
        if ($service instanceof Node\Scalar\String_ && 1 === preg_match('/^\\\\?[A-Za-z_]\w*(\\\\[A-Za-z_]\w*)+$/', $service->value)) {
            return ltrim($service->value, '\\');
        }

        return null;
    }

    // --- references -------------------------------------------------------------------------

    private function methodCall(Expr\MethodCall|Expr\NullsafeMethodCall $node): void
    {
        if (!$node->name instanceof Identifier) {
            $this->addUnresolved(UnresolvedReason::DynamicMethodName, $node, null);

            return;
        }
        if (null !== $this->containerArgument($node)) {
            $this->containerSite($node);

            return;
        }
        $method = $node->name->toString();
        $line = $node->name->getStartLine();
        [$types, $strength, $via, $reason] = $this->typeOf($node->var);
        if (UnresolvedReason::ContainerResolution === $reason) {
            // Reported here, with the method called on the result, not again at the resolution.
            $this->containerReported[spl_object_id($node->var)] = true;
        }
        if ('dispatch' === strtolower($method)) {
            $this->eventDispatch($node, $types, $line);
        }
        if ($this->features->eloquentScopes && 'scopes' === strtolower($method)) {
            $this->namedScopes($node, $types, $strength, $via, $reason, $line);
        }

        if (1 === \count($types)) {
            $class = $this->currentClass();
            $isThis = $node->var instanceof Expr\Variable && 'this' === $node->var->name;
            if ($isThis && null !== $class && $class->handlesMagicCalls($method)) {
                $this->addUnresolved(UnresolvedReason::MagicCall, $node, $method, $types);

                return;
            }
            $this->addReference($this->source(), SymbolId::method($types[0], $method), ReferenceKind::Call, $strength, $line, $via);

            return;
        }

        if (\count($types) > 1) {
            $this->addUnresolved(UnresolvedReason::UnionReceiverType, $node, $method, $types);

            return;
        }

        $this->addUnresolved($reason, $node, $method);
    }

    /**
     * Eloquent's `->scopes(['visible', 'ofType' => ['gallery']])` or `->scopes('visible')` applies each
     * named scope as `->visible()` would (PhpAnalysisFeatures::$eloquentScopes): a call to each name
     * on the receiver's type, or, as for any call, an unresolved one when the type is not known. A
     * computed name is one more unresolved call, without a member.
     *
     * @param list<string> $types
     */
    private function namedScopes(Expr\MethodCall|Expr\NullsafeMethodCall $node, array $types, Strength $strength, ?string $via, UnresolvedReason $reason, int $line): void
    {
        $first = $node->args[0] ?? null;
        $value = $first instanceof Node\Arg ? $first->value : null;
        $names = [];
        $computed = !$value instanceof Expr\Array_ && !$value instanceof Node\Scalar\String_;
        foreach ($value instanceof Expr\Array_ ? $value->items : [$value] as $item) {
            // A string item names a scope; a string key names one called with the item as its arguments.
            $name = $item instanceof Node\ArrayItem ? ($item->key ?? $item->value) : $item;
            if ($name instanceof Node\Scalar\String_ && 1 === preg_match('/^[A-Za-z_]\w*$/', $name->value)) {
                $names[$name->value] = true;
            } else {
                $computed = true;
            }
        }
        foreach (array_keys($names) as $name) {
            match (\count($types)) {
                1 => $this->addReference($this->source(), SymbolId::method($types[0], $name), ReferenceKind::Call, $strength, $line, 'scopes()' . (null === $via ? '' : ' on ' . $via)),
                0 => $this->addUnresolved($reason, $node, $name),
                default => $this->addUnresolved(UnresolvedReason::UnionReceiverType, $node, $name, $types),
            };
        }
        if ($computed) {
            $this->addUnresolved(UnresolvedReason::DynamicMethodName, $node, null);
        }
    }

    /**
     * `->dispatch('event_name', …)` links the enclosing symbol to the `event:event_name` pseudo-symbol,
     * which observers (Stage 5, events.xml) hang off. A computed name on something that looks like an
     * event manager is recorded as unresolved; other `dispatch()` methods (front controllers,
     * Symfony's dispatcher with an event object) are ordinary calls.
     *
     * @param list<string> $types
     */
    private function eventDispatch(Expr\MethodCall|Expr\NullsafeMethodCall $node, array $types, int $line): void
    {
        $first = $node->args[0] ?? null;
        if (!$first instanceof Node\Arg) {
            return;
        }
        if ($first->value instanceof Node\Scalar\String_ && 1 === preg_match('/^[A-Za-z0-9_.\-]+$/', $first->value->value)) {
            $this->addReference($this->source(), SymbolId::event($first->value->value), ReferenceKind::Dispatch, Strength::Inferred, $line, 'event name literal');

            return;
        }
        $eventManager = 1 === preg_match('/event_?manager/i', $this->expressionText($node->var));
        foreach ($types as $type) {
            $eventManager = $eventManager || 1 === preg_match('/\\\\event\\\\manager(interface)?$/i', $type);
        }
        if ($eventManager && !$first->value instanceof Node\Expr\New_) {
            $this->addUnresolved(UnresolvedReason::DynamicEventName, $node, 'dispatch');
        }
    }

    private function staticCall(Expr\StaticCall $node): void
    {
        $this->containerSite($node);
        if (!$node->name instanceof Identifier) {
            $this->addUnresolved(UnresolvedReason::DynamicMethodName, $node, null);

            return;
        }
        if (!$node->class instanceof Name) {
            $this->addUnresolved(UnresolvedReason::VariableClass, $node, $node->name->toString());

            return;
        }
        $classes = $this->className($node->class);
        if (null === $classes || [] === $classes) {
            $this->addUnresolved(null === $classes ? UnresolvedReason::AnonymousClass : UnresolvedReason::UnknownReceiverType, $node, $node->name->toString());

            return;
        }
        $isStatic = 'static' === $node->class->toLowerString();
        $this->addReference(
            $this->source(),
            SymbolId::method($classes[0], $node->name->toString()),
            ReferenceKind::StaticCall,
            $isStatic ? Strength::Inferred : Strength::Proven,
            $node->name->getStartLine(),
            $isStatic ? 'late static binding' : null,
        );
    }

    private function newExpression(Expr\New_ $node): void
    {
        if ($node->class instanceof Stmt\Class_) {
            return; // anonymous class: its members are analysed in place
        }
        if (!$node->class instanceof Name) {
            $this->addUnresolved(UnresolvedReason::VariableClass, $node, '__construct');

            return;
        }
        $classes = $this->className($node->class);
        if (null === $classes || [] === $classes) {
            $this->addUnresolved(null === $classes ? UnresolvedReason::AnonymousClass : UnresolvedReason::UnknownReceiverType, $node, '__construct');

            return;
        }
        $isStatic = 'static' === $node->class->toLowerString();
        $this->addReference(
            $this->source(),
            SymbolId::method($classes[0], '__construct'),
            ReferenceKind::New,
            $isStatic ? Strength::Inferred : Strength::Proven,
            $node->getStartLine(),
            $isStatic ? 'late static binding' : null,
        );
    }

    private function functionCall(Expr\FuncCall $node): void
    {
        $this->containerSite($node);
        if (!$node->name instanceof Name) {
            if (!$node->name instanceof Expr\Closure && !$node->name instanceof Expr\ArrowFunction) {
                $this->addUnresolved(UnresolvedReason::DynamicFunction, $node, null);
            }

            return;
        }

        $name = $node->name;
        $lower = strtolower($name->getLast());
        if ('call_user_func' === $lower || 'call_user_func_array' === $lower) {
            $this->addUnresolved(UnresolvedReason::CallUserFunc, $node, null);

            return;
        }

        $namespaced = $name->getAttribute('namespacedName');
        if ($name->isFullyQualified() || !$namespaced instanceof Name) {
            // Resolved by `use function`, fully qualified, or global code: exact.
            $fqn = $name->toString();
            if (!self::isInternalFunction($fqn)) {
                $this->addReference($this->source(), SymbolId::function($fqn), ReferenceKind::FunctionCall, Strength::Proven, $name->getStartLine());
            }

            return;
        }

        // Unqualified inside a namespace: PHP tries Ns\f() first, then the global f().
        if (self::isInternalFunction($name->toString())) {
            return;
        }
        $this->addReference($this->source(), SymbolId::function($namespaced->toString()), ReferenceKind::FunctionCall, Strength::Inferred, $name->getStartLine(), 'namespace fallback');
    }

    private function constFetch(Expr\ClassConstFetch $node): void
    {
        if (!$node->class instanceof Name || !$node->name instanceof Identifier || 'class' === $node->name->toLowerString()) {
            return;
        }
        $classes = $this->className($node->class);
        if (null === $classes || [] === $classes) {
            return;
        }
        $this->addReference($this->source(), SymbolId::constant($classes[0], $node->name->toString()), ReferenceKind::ConstFetch, Strength::Proven, $node->getStartLine());
    }

    // --- helpers ----------------------------------------------------------------------------

    /**
     * @return list<string>|null class name(s); [] when self/parent cannot be resolved; null inside an anonymous class
     */
    private function className(Name $name): ?array
    {
        $class = $this->currentClass();
        if (\in_array($name->toLowerString(), ['self', 'static', 'parent'], true) && null !== $class && null === $class->fqn) {
            return null;
        }

        // Also resolves names NameResolver has not reached yet (e.g. `new X` inside an assignment).
        return $this->types->fromNode($name, $class?->fqn, $class?->parent);
    }

    /**
     * @return list<string>
     */
    private function docTypes(?Doc $doc, string $tag, ?string $variable, ?string $self, ?string $parent): array
    {
        if (null === $doc) {
            return [];
        }
        $pattern = null === $variable
            ? '/@' . $tag . '\s+(?<type>[^\s$]+)/'
            : '/@' . $tag . '\s+(?<type>[^\s$]+)\s+(?:\.\.\.)?\$' . preg_quote($variable, '/') . '\b/';

        return 1 === preg_match($pattern, $doc->getText(), $m) ? $this->types->fromDocType($m['type'], $self, $parent) : [];
    }

    private function addReference(SymbolId $source, SymbolId $target, ReferenceKind $kind, Strength $strength, int $line, ?string $via = null): void
    {
        $key = implode("\0", [$source->key, $target->key, $kind->value, $line]);
        if (isset($this->seen[$key])) {
            return;
        }
        $this->seen[$key] = true;
        $this->references[] = new Reference($source, $target, $kind, $strength, $line, $via);
    }

    /**
     * @param list<string> $candidates
     */
    private function addUnresolved(UnresolvedReason $reason, Expr $node, ?string $member, array $candidates = []): void
    {
        $line = $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall
            ? $node->name->getStartLine()
            : $node->getStartLine();

        $this->unresolved[] = new UnresolvedReference($this->source(), $reason, $this->expressionText($node), $line, $member, $candidates);
    }

    private function expressionText(Node $node): string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();
        $text = $start >= 0 && $end >= $start ? substr($this->code, $start, $end - $start + 1) : '';
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return mb_strlen($text) > self::MAX_EXPRESSION_LENGTH ? mb_substr($text, 0, self::MAX_EXPRESSION_LENGTH - 1) . '…' : $text;
    }

    /**
     * @param list<string> $types
     */
    private function setVariableType(string $name, array $types): void
    {
        $last = array_key_last($this->scopes);
        if (null !== $last) {
            $this->scopes[$last][$name] = $types;
        }
    }

    private function source(): SymbolId
    {
        return $this->sources[array_key_last($this->sources) ?? 0] ?? throw new \LogicException('Source stack is empty.');
    }

    /**
     * @return array<string, list<string>>
     */
    private function scope(): array
    {
        return $this->scopes[array_key_last($this->scopes) ?? 0] ?? [];
    }

    private function currentClass(): ?ClassContext
    {
        return [] === $this->classes ? null : $this->classes[array_key_last($this->classes)];
    }

    private static function isInternalFunction(string $name): bool
    {
        return \function_exists($name) && (new \ReflectionFunction($name))->isInternal();
    }
}
