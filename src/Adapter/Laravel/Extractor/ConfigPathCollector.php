<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

/**
 * Where an app keeps its configuration when it is not config/ (v0.2 stage L10.2): an application
 * class that overrides `configPath()` with the base path and literal segments (BookStack's
 * `$this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Config' . …`), or
 * `->useConfigPath(base_path('settings'))`. See LaravelFacts::CONFIG_PATH.
 *
 * @internal
 */
final class ConfigPathCollector extends NodeVisitorAbstract
{
    /** @var list<ConfigFact> */
    public array $facts = [];

    public function __construct(private readonly string $path) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->extends && null !== $node->namespacedName && str_ends_with(strtolower($node->extends->toString()), 'application')) {
            $method = $node->getMethod('configPath');
            $returns = null === $method?->stmts ? [] : (new NodeFinder())->findInstanceOf($method->stmts, Stmt\Return_::class);
            $directory = 1 === \count($returns) ? self::underBasePath($returns[0]->expr) : null;
            if (null !== $method && null !== $directory) {
                $this->facts[] = new ConfigFact(LaravelFacts::CONFIG_PATH, '*', $node->namespacedName->toString(), 'configPath', $directory, [], $method->getStartLine());
            }
        } elseif ($node instanceof Expr\MethodCall && $node->name instanceof Identifier && 'useconfigpath' === $node->name->toLowerString() && !$node->isFirstClassCallable()) {
            $directory = Values::path($node->getArgs()[0]->value ?? null, $this->path);
            if (null !== $directory) {
                $this->facts[] = new ConfigFact(LaravelFacts::CONFIG_PATH, '*', '', 'useConfigPath', $directory, [], $node->getStartLine());
            }
        }

        return null;
    }

    /**
     * `$this->basePath . DIRECTORY_SEPARATOR . 'app' . '/Config' . ($path ? … : …)`: the literal
     * segments after the base path, up to a last computed part (the `$path` the caller appends).
     */
    private static function underBasePath(?Expr $expr): ?string
    {
        $parts = [];
        while ($expr instanceof Expr\BinaryOp\Concat) {
            array_unshift($parts, $expr->right);
            $expr = $expr->left;
        }
        $base = $expr instanceof Expr\PropertyFetch || $expr instanceof Expr\MethodCall
            ? $expr->var instanceof Expr\Variable && 'this' === $expr->var->name && $expr->name instanceof Identifier && 'basepath' === $expr->name->toLowerString()
            : $expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && 'base_path' === $expr->name->toLowerString() && [] === $expr->args;
        if (!$base) {
            return null;
        }
        $directory = '';
        foreach ($parts as $i => $part) {
            $literal = match (true) {
                $part instanceof Expr\ConstFetch && 'DIRECTORY_SEPARATOR' === $part->name->toString() => '/',
                $part instanceof Scalar\String_ => $part->value,
                default => null,
            };
            if (null === $literal) {
                if ($i !== \count($parts) - 1) {
                    return null;
                }
                break;
            }
            $directory .= $literal;
        }
        $directory = trim(str_replace('\\', '/', $directory), '/');

        return '' === $directory || str_contains($directory, '..') ? null : $directory;
    }
}
