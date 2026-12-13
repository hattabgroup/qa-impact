<?php

declare(strict_types=1);

namespace QaImpact\Php\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Php\Internal\ClosureNamer;
use QaImpact\Php\SymbolId;

/**
 * Which symbol the code being visited belongs to, by the rules the PHP extractor uses for a
 * reference's source with named closures: a closure, else a method of a named class, else a
 * function, else the file. Code of an anonymous class belongs to the symbol around the class.
 * For a declaration (a method, a closure), the symbol is the one it declares.
 *
 * Use it in a traversal of a PhpAst (PhpAst::walk() does), before the visitors that read it.
 */
final class ScopeTracker extends NodeVisitorAbstract
{
    /** @var list<SymbolId> */
    private array $symbols;

    /** @var list<string|null> FQN of the enclosing class-like; null for an anonymous class */
    private array $classes = [];

    /** @var list<bool> whether each FunctionLike pushed a symbol */
    private array $pushed = [];

    public function __construct(string $path)
    {
        $this->symbols = [SymbolId::file($path)];
    }

    public function symbol(): SymbolId
    {
        return $this->symbols[\count($this->symbols) - 1];
    }

    /** The FQN of the named class-like around the code, or null (top level, anonymous class). */
    public function className(): ?string
    {
        return [] === $this->classes ? null : $this->classes[\count($this->classes) - 1];
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->classes[] = null === $node->name ? null : ($node->namespacedName?->toString() ?? $node->name->toString());
        } elseif ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $id = $node->getAttribute(ClosureNamer::ATTRIBUTE);
            $id instanceof SymbolId ? $this->push($id) : $this->pushed[] = false;
        } elseif ($node instanceof Stmt\Function_) {
            $this->push(SymbolId::function($node->namespacedName?->toString() ?? $node->name->toString()));
        } elseif ($node instanceof Stmt\ClassMethod) {
            $class = $this->className();
            null === $class ? $this->pushed[] = false : $this->push(SymbolId::method($class, $node->name->toString()));
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classes);
        } elseif ($node instanceof Node\FunctionLike && (array_pop($this->pushed) ?? false)) {
            array_pop($this->symbols);
        }

        return null;
    }

    private function push(SymbolId $symbol): void
    {
        $this->symbols[] = $symbol;
        $this->pushed[] = true;
    }
}
