<?php

declare(strict_types=1);

namespace QaImpact\Exception;

use QaImpact\Cli\ExitCode;

/**
 * Git history needed for the comparison is not present locally (shallow clone,
 * missing merge base, missing object). Retryable after deepening the fetch.
 */
final class HistoryUnavailableException extends QaImpactException
{
    public function exitCode(): ExitCode
    {
        return ExitCode::HistoryUnavailable;
    }
}
