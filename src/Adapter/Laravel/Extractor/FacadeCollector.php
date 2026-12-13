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
 * Facade classes and what they stand for (v0.2 stage L5.2): a class that extends another and
 * declares `getFacadeAccessor()`, which returns `X::class`, a class name, or a container alias
 * (`'payment'`). Whether the class is a facade (extends Illuminate\Support\Facades\Facade, perhaps
 * through the project's own base facade) is decided by the derivation. See LaravelFacts::FACADE.
 *
 * @internal
 */
final class FacadeCollector extends NodeVisitorAbstract
{
    /** @var list<ConfigFact> */
    public array $facts = [];

    public function enterNode(Node $node): null
    {
        if (!$node instanceof Stmt\Class_ || null === $node->extends || null === $node->namespacedName) {
            return null;
        }
        $accessor = $node->getMethod('getFacadeAccessor');
        if (null === $accessor || null === $accessor->stmts) {
            return null;
        }
        $returns = (new NodeFinder())->findInstanceOf($accessor->stmts, Stmt\Return_::class);
        $value = 1 === \count($returns) ? $returns[0]->expr : null;
        $class = $value instanceof Expr\ClassConstFetch ? Values::className($value) : null;
        $string = null === $class ? Values::string($value) : null;
        if (null !== $string && str_contains($string, '\\')) {
            [$class, $string] = [ltrim($string, '\\'), null];
        }
        $data = match (true) {
            null !== $class => [],
            null !== $string => ['alias' => true],
            default => ['dynamic' => true],
        };
        $this->facts[] = new ConfigFact(LaravelFacts::FACADE, '*', $node->namespacedName->toString(), ltrim($node->extends->toString(), '\\'), $class ?? $string ?? '', $data, $accessor->getStartLine());

        return null;
    }
}
