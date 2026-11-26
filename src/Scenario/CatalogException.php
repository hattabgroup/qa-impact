<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Cli\ExitCode;
use QaImpact\Exception\QaImpactException;

/**
 * The catalog has errors; the message lists every one as `file:line: message` (exit code 2).
 */
final class CatalogException extends QaImpactException
{
    /**
     * @param list<CatalogIssue> $issues
     */
    public function __construct(public readonly array $issues)
    {
        parent::__construct(\sprintf("The scenario catalog has %d error(s):\n%s", \count($issues), implode("\n", array_map(static fn(CatalogIssue $i): string => '  ' . $i, $issues))));
    }

    public function exitCode(): ExitCode
    {
        return ExitCode::InvalidInput;
    }
}
