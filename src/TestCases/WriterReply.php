<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

final readonly class WriterReply
{
    /**
     * @param string $model the model that answered, as the provider reports it
     */
    public function __construct(
        public string $text,
        public string $model,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
    ) {}
}
