<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * A declaration found in one file.
 *
 * The line span starts at the docblock when there is one, so docblock-only edits map to the symbol.
 * `signatureHash` covers what callers depend on (modifiers, name, parameters, return type,
 * attributes; for a class its header). `tokenHash` covers the symbol's own tokens with whitespace
 * and comments removed; for a class-like it excludes its members, for the file pseudo-symbol it
 * excludes every class and function. Equal token hashes mean "only formatting or comments changed".
 */
final readonly class Symbol
{
    public function __construct(
        public SymbolId $id,
        public SymbolKind $kind,
        public int $startLine,
        public int $endLine,
        public string $signatureHash,
        public string $tokenHash,
        public ?string $parentKey = null,
        /** Space-separated modifiers: abstract final static public protected private readonly. */
        public string $flags = '',
    ) {}

    public function hasFlag(string $flag): bool
    {
        return \in_array($flag, explode(' ', $this->flags), true);
    }

    public function overlaps(int $start, int $end): bool
    {
        return $this->startLine <= $end && $start <= $this->endLine;
    }
}
