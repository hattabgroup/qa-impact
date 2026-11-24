<?php

declare(strict_types=1);

namespace QaImpact\Cli;

/**
 * Process exit codes. These values are a public contract used by CI templates
 * (allow_failure / retry rules); never renumber an existing case.
 */
enum ExitCode: int
{
    /** Analysis completed; artifacts written. */
    case Complete = 0;

    /** Unexpected internal error (a bug). Not retryable. */
    case InternalError = 1;

    /** Usage, input or configuration error (bad ref, invalid YAML, missing repository). Not retryable. */
    case InvalidInput = 2;

    /** Analysis completed with partial results; artifacts written. */
    case Partial = 3;

    /** Git history unavailable (shallow clone, missing merge base or object). Retry after deepening the fetch. */
    case HistoryUnavailable = 4;

    /** Transient resource error (index lock timeout, I/O). Retry with backoff. */
    case Transient = 5;
}
