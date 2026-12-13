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
use QaImpact\Php\Ast\ScopeTracker;

/**
 * Model methods Laravel calls when code reads a property (v0.2 stage L5.6). See
 * LaravelFacts::MODEL_MEMBER. Recorded for any class or trait; the derivation keeps those of models.
 *
 * - accessors and mutators: `getFullNameAttribute()`, `setFullNameAttribute()`, and a method typed
 *   `Attribute` (`fullName(): Attribute`), read as `$user->full_name`;
 * - relations: a method that returns `$this->hasMany(…)` (chained calls included) or is typed with
 *   a class of `Illuminate\Database\Eloquent\Relations`, read as `$user->posts`.
 *
 * @internal
 */
final class ModelMemberCollector extends NodeVisitorAbstract
{
    public const array RELATIONS = ['hasOne', 'hasMany', 'belongsTo', 'belongsToMany', 'morphTo', 'morphOne', 'morphMany', 'morphToMany', 'morphedByMany', 'hasOneThrough', 'hasManyThrough', 'through'];
    private const string ATTRIBUTE = 'illuminate\database\eloquent\casts\attribute';
    private const string RELATION_NAMESPACE = 'illuminate\database\eloquent\relations\\';

    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly ScopeTracker $scope) {}

    public function enterNode(Node $node): null
    {
        $class = $this->scope->className();
        if (!$node instanceof Stmt\ClassMethod || $node->isStatic() || $node->isAbstract() || null === $class) {
            return null;
        }
        $method = $node->name->toString();
        $type = $node->returnType instanceof Node\NullableType ? $node->returnType->type : $node->returnType;
        $type = $type instanceof Node\Name ? strtolower($type->toString()) : '';
        [$kind, $attribute] = match (true) {
            1 === preg_match('/^(get|set)(\w+)Attribute$/', $method, $m) => ['get' === $m[1] ? 'accessor' : 'mutator', self::snake($m[2])],
            self::ATTRIBUTE === $type => ['attribute', self::snake($method)],
            str_starts_with($type, self::RELATION_NAMESPACE), $this->returnsRelation($node) => ['relation', $method],
            default => [null, ''],
        };
        if (null !== $kind) {
            $this->facts[] = new ConfigFact(LaravelFacts::MODEL_MEMBER, '*', $class, $method, $kind, ['attribute' => $attribute], $node->getStartLine());
        }

        return null;
    }

    /** `return $this->hasMany(Post::class)->latest();` */
    private function returnsRelation(Stmt\ClassMethod $method): bool
    {
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Stmt\Return_::class) as $return) {
            for ($expr = $return->expr; $expr instanceof Expr\MethodCall; $expr = $expr->var) {
                if ($expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Node\Identifier) {
                    return \in_array($expr->name->toString(), self::RELATIONS, true);
                }
            }
        }

        return false;
    }

    /** `FullName` → `full_name`, as Laravel's Str::snake() */
    private static function snake(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));
    }
}
