<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * The class-typed parameters of the public methods of controllers, which Laravel fills from the
 * container: a FormRequest it validates, a model it binds from the URI. A controller is a class
 * named `…Controller`, extending a `…Controller`, or in a `…\Controllers\…` namespace.
 *
 * @internal
 */
final class ParameterCollector extends NodeVisitorAbstract
{
    /** @var list<ConfigFact> */
    public array $facts = [];

    /**
     * The class-typed parameters of a function: `[name, class]`, each class of a union or a
     * nullable type.
     *
     * @return list<array{string, string}>
     */
    public static function parameters(Node\FunctionLike $function): array
    {
        $parameters = [];
        foreach ($function->getParams() as $param) {
            if (!$param->var instanceof Node\Expr\Variable || !\is_string($param->var->name)) {
                continue;
            }
            $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
            $types = $type instanceof Node\UnionType || $type instanceof Node\IntersectionType ? $type->types : [$type];
            foreach ($types as $one) {
                if ($one instanceof Node\Name && !$one->isSpecialClassName()) {
                    $parameters[] = [$param->var->name, $one->toString()];
                }
            }
        }

        return $parameters;
    }

    public function enterNode(Node $node): null
    {
        if (!$node instanceof Stmt\Class_ || null === $node->namespacedName || !self::isController($node)) {
            return null;
        }
        $class = $node->namespacedName->toString();
        foreach ($node->getMethods() as $method) {
            $parameters = $method->isPublic() && !$method->isStatic() ? self::parameters($method) : [];
            if ([] !== $parameters) {
                $this->facts[] = new ConfigFact(LaravelFacts::PARAMETERS, '*', $class, $method->name->toString(), '', ['parameters' => $parameters], $method->getStartLine());
            }
        }

        return null;
    }

    private static function isController(Stmt\Class_ $class): bool
    {
        $name = (string) $class->namespacedName?->toString();

        return str_ends_with($name, 'Controller')
            || str_contains($name, '\Controllers\\')
            || (null !== $class->extends && str_ends_with($class->extends->toString(), 'Controller'));
    }
}
