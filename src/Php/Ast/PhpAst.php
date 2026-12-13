<?php

declare(strict_types=1);

namespace QaImpact\Php\Ast;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\Token;
use QaImpact\Php\Internal\ClosureNamer;
use QaImpact\Php\ParseIssue;
use QaImpact\Php\SymbolId;

/**
 * One PHP file parsed once for every extractor that reads it (v0.2 stage L2.3): the PHP extractor
 * and an adapter's extractors (Magento's registration.php, Laravel's routes) share the syntax tree
 * and agree on symbol names. Names are resolved (NameResolver) and every closure is named
 * (ClosureNamer, ADR 0004). A file with syntax or name errors has no tree; its errors are the PHP
 * extractor's `parse_error`, and other extractors read nothing from it.
 *
 * The last file parsed is kept, so the extractors of one file (they run one after another) parse
 * it once. Readers must not change the tree.
 */
final class PhpAst
{
    private static ?Parser $parser = null;

    /** @var array{string, self}|null the last file parsed, by sha1 of path and content */
    private static ?array $last = null;

    /**
     * @param array<Node>       $stmts  empty when the file has errors
     * @param array<int, Token> $tokens
     * @param list<ParseIssue>  $errors
     */
    private function __construct(
        public readonly string $path,
        public readonly array $stmts,
        public readonly array $tokens,
        public readonly array $errors,
    ) {}

    public static function parse(string $code, string $path): self
    {
        $key = sha1($path . "\0" . $code);
        if (null !== self::$last && $key === self::$last[0]) {
            return self::$last[1];
        }
        $ast = self::build($code, $path);
        self::$last = [$key, $ast];

        return $ast;
    }

    public function ok(): bool
    {
        return [] === $this->errors;
    }

    /**
     * Visits every node in source order with the symbol it belongs to.
     *
     * @param \Closure(Node, ScopeTracker): void $visit
     */
    public function walk(\Closure $visit): void
    {
        $scope = new ScopeTracker($this->path);
        $callback = new class ($visit, $scope) extends NodeVisitorAbstract {
            /** @param \Closure(Node, ScopeTracker): void $visit */
            public function __construct(private readonly \Closure $visit, private readonly ScopeTracker $scope) {}

            public function enterNode(Node $node): null
            {
                ($this->visit)($node, $this->scope);

                return null;
            }
        };
        (new NodeTraverser($scope, $callback))->traverse($this->stmts);
    }

    /**
     * @template T of Node
     *
     * @param class-string<T> $class
     *
     * @return list<T> in source order
     */
    public function find(string $class): array
    {
        return array_values((new NodeFinder())->findInstanceOf($this->stmts, $class));
    }

    /** The name of a closure or arrow function of this tree, as the PHP extractor records it. */
    public static function closureName(Node $closure): ?SymbolId
    {
        $id = $closure->getAttribute(ClosureNamer::ATTRIBUTE);

        return $id instanceof SymbolId ? $id : null;
    }

    private static function build(string $code, string $path): self
    {
        $parser = self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $errors = new Collecting();
        $stmts = $parser->parse($code, $errors);
        $tokens = $parser->getTokens();
        if (null !== $stmts && !$errors->hasErrors()) {
            // NameResolver reports its own errors (e.g. conflicting imports) through the same handler.
            $stmts = (new NodeTraverser(new NameResolver($errors), new ClosureNamer($path)))->traverse($stmts);
        }
        if (null === $stmts || $errors->hasErrors()) {
            $issues = array_map(
                static fn(Error $e): ParseIssue => new ParseIssue($e->getRawMessage(), max(1, $e->getStartLine())),
                array_values($errors->getErrors() ?: [new Error('The parser returned no syntax tree.')]),
            );

            return new self($path, [], $tokens, $issues);
        }

        return new self($path, $stmts, $tokens, []);
    }
}
