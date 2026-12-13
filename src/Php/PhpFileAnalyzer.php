<?php

declare(strict_types=1);

namespace QaImpact\Php;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use QaImpact\Php\Internal\ClosureNamer;
use QaImpact\Php\Internal\ReferenceCollector;
use QaImpact\Php\Internal\SymbolCollector;
use QaImpact\Php\Internal\TokenHasher;
use QaImpact\Php\Internal\TypeResolver;

/**
 * Parses one PHP file (nikic/php-parser, newest supported syntax: PHP 8.5) and extracts its
 * symbols, resolved references and unresolved references. Never executes or autoloads code.
 */
final class PhpFileAnalyzer
{
    /** Bump when extraction output changes: the index then re-extracts instead of reusing old facts. */
    public const string VERSION = '3';

    private readonly Parser $parser;
    private readonly Standard $printer;

    public function __construct(public readonly PhpAnalysisFeatures $features = new PhpAnalysisFeatures())
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->printer = new Standard();
    }

    /**
     * @param string $rev  commit SHA the content was read from (recorded in every location)
     * @param string $path repository-relative path
     */
    public function analyze(string $code, string $rev, string $path): FileAnalysis
    {
        $errors = new Collecting();
        $ast = $this->parser->parse($code, $errors);

        if (null === $ast || $errors->hasErrors()) {
            return $this->failed($rev, $path, $errors->getErrors());
        }

        $nameResolver = new NameResolver($errors);
        $hasher = new TokenHasher($this->parser->getTokens());
        $closures = $this->features->namedClosures;
        $symbols = new SymbolCollector($hasher, $this->printer, $closures);
        $references = new ReferenceCollector(new TypeResolver($nameResolver->getNameContext()), $code, $path, $this->features);

        // One traversal: NameResolver must run first so the collectors see resolved names
        // and its NameContext reflects the namespace and imports at each node; ClosureNamer
        // names each closure before the collectors reach it.
        $traverser = $closures
            ? new NodeTraverser($nameResolver, new ClosureNamer($path), $symbols, $references)
            : new NodeTraverser($nameResolver, $symbols, $references);
        $ast = $traverser->traverse($ast);

        // NameResolver reports its own errors (e.g. conflicting imports) through the same handler.
        $resolutionErrors = $errors->getErrors();
        if ([] !== $resolutionErrors) {
            return $this->failed($rev, $path, $resolutionErrors);
        }

        return new FileAnalysis(
            $rev,
            $path,
            $symbols->symbols($path, $ast, substr_count($code, "\n") + (str_ends_with($code, "\n") ? 0 : 1)),
            $references->references(),
            $references->unresolved(),
            [],
        );
    }

    /**
     * @param array<Error> $errors
     */
    private function failed(string $rev, string $path, array $errors): FileAnalysis
    {
        $issues = array_map(
            static fn(Error $e): ParseIssue => new ParseIssue($e->getRawMessage(), max(1, $e->getStartLine())),
            array_values($errors ?: [new Error('The parser returned no syntax tree.')]),
        );

        return new FileAnalysis($rev, $path, [], [], [], $issues);
    }
}
