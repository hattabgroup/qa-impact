<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * PHP-layer features an adapter turns on (ADR 0002, 0004), for constructs its framework relies on.
 * All are off by default, so the PHP extractor's id and output stay those of v0.1 unless an
 * adapter in use asks for one.
 */
final readonly class PhpAnalysisFeatures
{
    public function __construct(
        /** Each closure and arrow function is a symbol, `closure:<parent>@<anchor>` (ADR 0004) */
        public bool $namedClosures = false,
    ) {}

    /** What any of the adapters in use turns on. */
    public static function merge(self ...$features): self
    {
        return new self(
            namedClosures: [] !== array_filter($features, static fn(self $f): bool => $f->namedClosures),
        );
    }

    /** Appended to the PHP extractor id, e.g. "+closures"; empty when every feature is off. */
    public function suffix(): string
    {
        return $this->namedClosures ? '+closures' : '';
    }
}
