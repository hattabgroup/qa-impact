<?php

declare(strict_types=1);

namespace QaImpact\Php;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\PrettyPrinter\Standard;
use QaImpact\Php\Ast\PhpAst;
use QaImpact\Php\Internal\ReferenceCollector;
use QaImpact\Php\Internal\SymbolCollector;
use QaImpact\Php\Internal\TokenHasher;
use QaImpact\Php\Internal\TypeResolver;

/**
 * Parses one PHP file (nikic/php-parser, newest supported syntax: PHP 8.5; through PhpAst, so the
 * adapters' extractors of the same file share the parse) and extracts its symbols, resolved
 * references and unresolved references. Never executes or autoloads code.
 */
final class PhpFileAnalyzer
{
    /** Bump when extraction output changes: the index then re-extracts instead of reusing old facts. */
    public const string VERSION = '3';

    private readonly Standard $printer;

    public function __construct(public readonly PhpAnalysisFeatures $features = new PhpAnalysisFeatures())
    {
        $this->printer = new Standard();
    }

    /**
     * @param string $rev  commit SHA the content was read from (recorded in every location)
     * @param string $path repository-relative path
     */
    public function analyze(string $code, string $rev, string $path): FileAnalysis
    {
        $ast = PhpAst::parse($code, $path);
        if (!$ast->ok()) {
            return new FileAnalysis($rev, $path, [], [], [], $ast->errors);
        }

        // The names are resolved already; NameResolver runs again for its NameContext, which the
        // TypeResolver reads at each node (the namespace and imports of docblock types).
        $nameResolver = new NameResolver();
        $hasher = new TokenHasher($ast->tokens);
        $symbols = new SymbolCollector($hasher, $this->printer, $this->features->namedClosures);
        $references = new ReferenceCollector(new TypeResolver($nameResolver->getNameContext()), $code, $path, $this->features);
        $stmts = (new NodeTraverser($nameResolver, $symbols, $references))->traverse($ast->stmts);

        return new FileAnalysis(
            $rev,
            $path,
            $symbols->symbols($path, $stmts, substr_count($code, "\n") + (str_ends_with($code, "\n") ? 0 : 1)),
            $references->references(),
            $references->unresolved(),
            [],
        );
    }
}
