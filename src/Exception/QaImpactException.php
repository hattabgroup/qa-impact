<?php

declare(strict_types=1);

namespace QaImpact\Exception;

use QaImpact\Cli\ExitCode;

/**
 * Base class for expected failures. The exception code is the process exit code,
 * which Symfony Console propagates from uncaught exceptions.
 */
abstract class QaImpactException extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $this->exitCode()->value, $previous);
    }

    abstract public function exitCode(): ExitCode;
}
