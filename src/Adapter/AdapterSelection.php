<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * The adapters an analysis uses, and how they were chosen (ADR 0003).
 */
final readonly class AdapterSelection
{
    /** Named in the `adapters` setting */
    public const string CONFIGURED = 'configured';
    /** `auto`: found by the adapters' detect() on the head tree */
    public const string DETECTED = 'detected';
    /** `auto`: nothing detected, so magento runs as in v0.1 */
    public const string FALLBACK = 'fallback';

    /**
     * @param list<FrameworkAdapter> $adapters
     * @param list<string>           $warnings for the user (stderr), e.g. that nothing was detected
     */
    public function __construct(
        public array $adapters,
        public string $how,
        public array $warnings = [],
    ) {}

    /**
     * The warnings the analysis result carries in `input.warnings`: that several frameworks were
     * detected. The fallback's warning stays on stderr, so a v0.1 project's result is unchanged.
     *
     * @return list<string>
     */
    public function reportWarnings(): array
    {
        return self::DETECTED === $this->how ? $this->warnings : [];
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn(FrameworkAdapter $a): string => $a->id(), $this->adapters);
    }
}
