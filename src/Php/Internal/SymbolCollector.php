<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;
use QaImpact\Php\Symbol;
use QaImpact\Php\SymbolId;
use QaImpact\Php\SymbolKind;

/**
 * Collects declarations: class-likes, methods, functions, constants, enum cases and properties.
 * Members of anonymous classes are not symbols; their lines belong to the enclosing method.
 * Runs after NameResolver in the same traversal (needs `namespacedName`).
 *
 * With named closures (ClosureNamer, which then runs before it), each closure and arrow function
 * is a symbol too, and its tokens are left out of the hash of the symbol around it, so an edit
 * inside one closure changes that closure only (ADR 0004).
 *
 * @internal
 */
final class SymbolCollector extends NodeVisitorAbstract
{
    /** @var list<Symbol> */
    private array $symbols = [];

    /** @var list<string|null> FQN of the enclosing class-like; null for an anonymous class */
    private array $classStack = [];

    /** @var list<Node> top-level classes and functions, excluded from the file pseudo-symbol hash */
    private array $topLevel = [];

    private int $functionDepth = 0;

    public function __construct(
        private readonly TokenHasher $hasher,
        private readonly Standard $printer,
        private readonly bool $namedClosures = false,
    ) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->enterClassLike($node);
        } elseif ($node instanceof Stmt\ClassMethod) {
            $class = $this->currentClass();
            if (null !== $class) {
                $this->add(SymbolId::method($class, $node->name->toString()), SymbolKind::Method, $node, $this->signature($node), $class, self::flags($node->flags, true));
            }
        } elseif ($node instanceof Stmt\Function_) {
            if (0 === $this->functionDepth && [] === $this->classStack) {
                $this->topLevel[] = $node;
            }
            $fqn = $node->namespacedName?->toString() ?? $node->name->toString();
            $this->add(SymbolId::function($fqn), SymbolKind::Function_, $node, $this->signature($node), null);
        } elseif ($node instanceof Stmt\Property) {
            $class = $this->currentClass();
            if (null !== $class) {
                foreach ($node->props as $prop) {
                    $this->add(SymbolId::property($class, $prop->name->toString()), SymbolKind::Property, $node, '', $class);
                }
            }
        } elseif ($node instanceof Stmt\ClassConst) {
            $class = $this->currentClass();
            if (null !== $class) {
                foreach ($node->consts as $const) {
                    $this->add(SymbolId::constant($class, $const->name->toString()), SymbolKind::Constant, $node, '', $class);
                }
            }
        } elseif ($node instanceof Stmt\EnumCase) {
            $class = $this->currentClass();
            if (null !== $class) {
                $this->add(SymbolId::constant($class, $node->name->toString()), SymbolKind::EnumCase, $node, '', $class);
            }
        } elseif ($this->namedClosures && ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction)) {
            $id = $node->getAttribute(ClosureNamer::ATTRIBUTE);
            \assert($id instanceof SymbolId);
            $this->add($id, SymbolKind::Closure, $node, $this->signature($node), null);
        }

        if ($node instanceof Node\FunctionLike) {
            ++$this->functionDepth;
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classStack);
        }
        if ($node instanceof Node\FunctionLike) {
            --$this->functionDepth;
        }

        return null;
    }

    /**
     * @param array<Node> $ast
     *
     * @return list<Symbol> the file pseudo-symbol first, then declarations in source order
     */
    public function symbols(string $path, array $ast, int $lastLine): array
    {
        $first = $ast[0] ?? null;
        $last = $ast[array_key_last($ast) ?? 0] ?? null;
        $tokenHash = null === $first || null === $last
            ? sha1('')
            : $this->hasher->hashSpan(0, $last->getEndTokenPos(), [...$this->topLevel, ...$this->closuresIn($ast)]);

        return [
            new Symbol(SymbolId::file($path), SymbolKind::File, 1, max(1, $lastLine), '', $tokenHash),
            ...$this->symbols,
        ];
    }

    private function enterClassLike(Stmt\ClassLike $node): void
    {
        if (null === $node->name) { // anonymous class
            $this->classStack[] = null;

            return;
        }

        $fqn = $node->namespacedName?->toString() ?? $node->name->toString();
        if (0 === $this->functionDepth && [] === $this->classStack) {
            $this->topLevel[] = $node;
        }

        $kind = match (true) {
            $node instanceof Stmt\Interface_ => SymbolKind::Interface_,
            $node instanceof Stmt\Trait_ => SymbolKind::Trait_,
            $node instanceof Stmt\Enum_ => SymbolKind::Enum_,
            default => SymbolKind::Class_,
        };

        $members = array_values(array_filter(
            $node->stmts,
            static fn(Stmt $s): bool => $s instanceof Stmt\ClassMethod || $s instanceof Stmt\Property || $s instanceof Stmt\ClassConst || $s instanceof Stmt\EnumCase,
        ));

        $header = clone $node;
        $header->stmts = [];
        $header->setAttribute('comments', []);

        $this->symbols[] = new Symbol(
            SymbolId::classLike($fqn),
            $kind,
            $this->startLine($node),
            $node->getEndLine(),
            sha1($this->printer->prettyPrint([$header])),
            $this->hasher->hashNode($node, $members),
            null,
            $node instanceof Stmt\Class_ ? self::flags($node->flags, false) : '',
        );
        $this->classStack[] = $fqn;
    }

    private function add(SymbolId $id, SymbolKind $kind, Node $node, string $signatureHash, ?string $parentClass, string $flags = ''): void
    {
        $this->symbols[] = new Symbol(
            $id,
            $kind,
            $this->startLine($node),
            $node->getEndLine(),
            $signatureHash,
            $this->hasher->hashNode($node, $node instanceof Node\FunctionLike ? $this->closuresIn([$node]) : []),
            null === $parentClass ? null : SymbolId::classLike($parentClass)->key,
            $flags,
        );
    }

    /**
     * Modifiers as space-separated words. Methods without a visibility modifier are public.
     */
    private static function flags(int $modifiers, bool $member): string
    {
        $flags = [];
        foreach ([Modifiers::ABSTRACT => 'abstract', Modifiers::FINAL => 'final', Modifiers::STATIC => 'static', Modifiers::READONLY => 'readonly'] as $bit => $word) {
            if (0 !== ($modifiers & $bit)) {
                $flags[] = $word;
            }
        }
        if ($member) {
            $flags[] = match (true) {
                0 !== ($modifiers & Modifiers::PRIVATE) => 'private',
                0 !== ($modifiers & Modifiers::PROTECTED) => 'protected',
                default => 'public',
            };
        }

        return implode(' ', $flags);
    }

    /** The signature of a method, function or closure: everything but its body and comments. */
    private function signature(Stmt\ClassMethod|Stmt\Function_|Expr\Closure|Expr\ArrowFunction $node): string
    {
        $copy = clone $node;
        if ($copy instanceof Expr\ArrowFunction) {
            $copy->expr = new Expr\ConstFetch(new Name('null'));
        } else {
            $copy->stmts = $copy instanceof Stmt\ClassMethod ? null : [];
        }
        $copy->setAttribute('comments', []);

        return $copy instanceof Expr ? sha1($this->printer->prettyPrintExpr($copy)) : sha1($this->printer->prettyPrint([$copy]));
    }

    /**
     * The closures directly inside these nodes, to leave out of their hash: not those inside a
     * closure found, a named function or a named class-like (each has its own symbol). Code of an
     * anonymous class belongs to the symbol around it, so its closures count.
     *
     * @param array<mixed> $nodes
     *
     * @return list<Node>
     */
    private function closuresIn(array $nodes, bool $root = true): array
    {
        if (!$this->namedClosures) {
            return [];
        }
        $found = [];
        foreach ($nodes as $node) {
            if (\is_array($node)) {
                $found = [...$found, ...$this->closuresIn($node, false)];
                continue;
            }
            if (!$node instanceof Node) {
                continue;
            }
            if (!$root && ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction)) {
                $found[] = $node;
                continue;
            }
            if (!$root && ($node instanceof Stmt\Function_ || ($node instanceof Stmt\ClassLike && null !== $node->name))) {
                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $found = [...$found, ...$this->closuresIn([$node->{$name}], false)];
            }
        }

        return $found;
    }

    /** Start at the docblock when present, so docblock-only edits map to the symbol. */
    private function startLine(Node $node): int
    {
        $doc = $node->getDocComment();

        return null !== $doc ? min($doc->getStartLine(), $node->getStartLine()) : $node->getStartLine();
    }

    private function currentClass(): ?string
    {
        return [] === $this->classStack ? null : $this->classStack[array_key_last($this->classStack)];
    }
}
