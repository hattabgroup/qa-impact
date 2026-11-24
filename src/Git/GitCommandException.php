<?php

declare(strict_types=1);

namespace QaImpact\Git;

/**
 * A git command failed in a way the caller did not anticipate (exit code 1, internal error).
 * Callers translate expected failures into input or history errors first.
 */
final class GitCommandException extends \RuntimeException
{
    public function __construct(public readonly GitResult $result)
    {
        parent::__construct(\sprintf(
            'git %s failed with exit code %d: %s',
            implode(' ', $result->args),
            $result->exitCode,
            trim($result->stderr) ?: '(no error output)',
        ));
    }

    /**
     * True when the failure means an object is not available locally (shallow or partial clone).
     */
    public function isMissingObject(): bool
    {
        return 1 === preg_match(
            '/bad object|missing (blob|tree|commit|object)|unable to read|could not read|not a valid object|invalid object|promisor|lazy fetch/i',
            $this->result->stderr,
        );
    }
}
