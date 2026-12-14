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
use QaImpact\Php\Ast\Literal;
use QaImpact\Php\Ast\ScopeTracker;

/**
 * The cast classes a model's casts name: the `$casts` property, and the array `casts()` returns
 * (Laravel 11+). See LaravelFacts::MODEL_CAST. Recorded for any class or trait. Built-in casts
 * (`'datetime'`, `'array'`) are left out: they name no class of the app.
 *
 * @internal
 */
final class CastCollector extends NodeVisitorAbstract
{
    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        $class = $this->scope->className();
        if (null === $class) {
            return null;
        }
        if ($node instanceof Stmt\Property && !$node->isStatic()) {
            foreach ($node->props as $prop) {
                if ('casts' === $prop->name->toString() && $prop->default instanceof Expr\Array_) {
                    $this->record($class, $prop->default, 'property');
                }
            }
        } elseif ($node instanceof Stmt\ClassMethod && 'casts' === $node->name->toLowerString()) {
            foreach ((new NodeFinder())->findInstanceOf($node->stmts ?? [], Stmt\Return_::class) as $return) {
                if ($return->expr instanceof Expr\Array_) {
                    $this->record($class, $return->expr, 'method');
                }
            }
        }

        return null;
    }

    private function record(string $class, Expr\Array_ $casts, string $source): void
    {
        foreach ($casts->items as $item) {
            $attribute = Values::string($item->key);
            $cast = self::castClass($item->value);
            if (null !== $attribute && null !== $cast) {
                $this->facts[] = new ConfigFact(LaravelFacts::MODEL_CAST, '*', $class, $attribute, $cast, ['source' => $source], $item->getStartLine());
            }
        }
    }

    /** `Money::class`, `Money::class . ':2'`, `'App\Casts\Money:2'`, `AsEncrypted::of(…)`. */
    private static function castClass(Expr $value): ?string
    {
        if ($value instanceof Expr\BinaryOp\Concat) {
            return self::castClass($value->left);
        }
        if ($value instanceof Expr\StaticCall && $value->class instanceof Node\Name && !$value->class->isSpecialClassName()) {
            return ltrim($value->class->toString(), '\\');
        }
        $class = Values::className($value);
        if (null === $class || (null === Literal::className($value) && !str_contains($class, '\\'))) {
            return null;
        }
        $class = explode(':', $class, 2)[0];

        return '' === $class ? null : $class;
    }
}
