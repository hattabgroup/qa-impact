<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

use QaImpact\Php\FileAnalysis;
use QaImpact\Php\ParseIssue;
use QaImpact\Php\Reference;
use QaImpact\Php\Symbol;
use QaImpact\Php\UnresolvedReference;

/**
 * Everything the extractors of one file produced. A file with parse errors keeps only the errors.
 */
final readonly class FileFacts
{
    /**
     * @param list<Symbol>              $symbols
     * @param list<Reference>           $references
     * @param list<UnresolvedReference> $unresolved
     * @param list<ConfigFact>          $config
     * @param list<ParseIssue>          $parseErrors
     */
    public function __construct(
        public array $symbols = [],
        public array $references = [],
        public array $unresolved = [],
        public array $config = [],
        public array $parseErrors = [],
    ) {}

    public static function fromPhp(FileAnalysis $analysis): self
    {
        return new self($analysis->symbols, $analysis->references, $analysis->unresolved, [], $analysis->parseErrors);
    }

    /**
     * @param list<ParseIssue> $errors
     */
    public static function failed(array $errors): self
    {
        return new self(parseErrors: $errors);
    }

    public function hasParseErrors(): bool
    {
        return [] !== $this->parseErrors;
    }

    public function merge(self $other): self
    {
        $merged = new self(
            [...$this->symbols, ...$other->symbols],
            [...$this->references, ...$other->references],
            [...$this->unresolved, ...$other->unresolved],
            [...$this->config, ...$other->config],
            [...$this->parseErrors, ...$other->parseErrors],
        );

        return $merged->hasParseErrors() ? self::failed($merged->parseErrors) : $merged;
    }
}
