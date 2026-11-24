<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * A call the analyser saw but could not resolve to a single target. Recorded explicitly
 * so reports can say "may also reach …" instead of silently dropping the call.
 */
final readonly class UnresolvedReference
{
    public function __construct(
        public SymbolId $source,
        public UnresolvedReason $reason,
        public string $expression,
        public int $line,
        /** The method or function name when it is known, e.g. "getPrice". */
        public ?string $member = null,
        /** @var list<string> candidate class names, e.g. for a union receiver type */
        public array $candidates = [],
    ) {}
}
