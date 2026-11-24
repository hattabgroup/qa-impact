<?php

declare(strict_types=1);

namespace QaImpact\Exception;

use QaImpact\Cli\ExitCode;

/**
 * A resource problem that may succeed on retry (timeout, lock, I/O).
 */
final class TransientException extends QaImpactException
{
    public function exitCode(): ExitCode
    {
        return ExitCode::Transient;
    }
}
