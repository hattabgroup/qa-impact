<?php

declare(strict_types=1);

namespace QaImpact\Result;

/**
 * The hash that tells whether two result documents say the same thing: sha256 of the document
 * without `run` (when it ran), so the same change analysed twice gives the same hash. A publisher
 * (the GitHub Action's pull request comment) compares it with the one it published to skip an update.
 */
final class ResultHash
{
    /**
     * @param array<mixed> $document a decoded result document
     */
    public static function of(array $document): string
    {
        unset($document['run']);

        return hash('sha256', json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));
    }
}
