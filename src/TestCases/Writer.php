<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

/**
 * An AI model that writes the test cases: one request, a JSON answer.
 */
interface Writer
{
    /** The provider's name, for the saved test cases and the page ("anthropic", "openai-compatible"). */
    public function provider(): string;

    /**
     * @param array<string, mixed> $schema the JSON Schema the answer must match
     *
     * @throws \QaImpact\Exception\TransientException when the provider fails, refuses or cuts the answer off
     */
    public function write(string $system, string $user, array $schema): WriterReply;
}
