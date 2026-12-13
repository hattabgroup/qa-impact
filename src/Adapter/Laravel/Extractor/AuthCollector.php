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

/**
 * Policies and gate abilities (v0.2 stage L5.6). See LaravelFacts::POLICY and LaravelFacts::GATE.
 *
 * - policies: a provider's `$policies = [Post::class => PostPolicy::class]`, `Gate::policy()`, and
 *   `#[UsePolicy(PostPolicy::class)]` on the model; discovered policies need no fact;
 * - gates: `Gate::define('ability', …)` with a closure, `[Class::class, 'method']` or `'Class@method'`.
 *
 * @internal
 */
final class AuthCollector extends NodeVisitorAbstract
{
    private const string USE_POLICY = 'illuminate\database\eloquent\attributes\usepolicy';

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
            $this->classPolicies($node, $node->namespacedName->toString());
        } elseif ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && 'gate' === strtolower($node->class->getLast()) && $node->name instanceof Node\Identifier && !$node->isFirstClassCallable()) {
            $args = Values::args($node);
            match ($node->name->toLowerString()) {
                'policy' => $this->policy(Values::className($args[0]->value ?? null), Values::className($args[1]->value ?? null), 'Gate::policy', $node->getStartLine()),
                'define' => $this->gate(Values::string($args[0]->value ?? null), $args[1]->value ?? null, $node->getStartLine()),
                default => null,
            };
        }

        return null;
    }

    private function classPolicies(Stmt\Class_ $class, string $name): void
    {
        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (self::USE_POLICY === strtolower($attribute->name->toString())) {
                    $this->policy($name, Values::className($attribute->args[0]->value ?? null), 'attribute', $attribute->getStartLine());
                }
            }
        }
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ('policies' === $prop->name->toLowerString() && $prop->default instanceof Expr\Array_) {
                    foreach ($prop->default->items as $item) {
                        $this->policy(Values::className($item->key), Values::className($item->value), '$policies', $item->getStartLine());
                    }
                }
            }
        }
    }

    private function policy(?string $model, ?string $policy, string $source, int $line): void
    {
        if (null !== $model && null !== $policy) {
            $this->facts[] = new ConfigFact(LaravelFacts::POLICY, '*', $model, '', $policy, ['source' => $source], $line);
        }
    }

    /** The method or closure that decides an ability; nothing when it is computed. */
    private function gate(?string $ability, ?Node $callback, int $line): void
    {
        if (null === $ability) {
            return;
        }
        $target = null;
        if ($callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction) {
            $target = PhpAst::closureName($callback)?->display;
        } elseif ($callback instanceof Expr\Array_ && 2 === \count($callback->items)) {
            $class = Values::className($callback->items[0]->value);
            $method = Values::string($callback->items[1]->value);
            $target = null === $class || null === $method ? null : $class . '::' . $method . '()';
        } elseif (null !== ($string = Values::string($callback)) && 1 === substr_count($string, '@')) {
            [$class, $method] = explode('@', ltrim($string, '\\'));
            $target = $class . '::' . $method . '()';
        }
        if (null !== $target) {
            $this->facts[] = new ConfigFact(LaravelFacts::GATE, '*', $ability, '', $target, ['source' => 'Gate::define'], $line);
        }
    }
}
