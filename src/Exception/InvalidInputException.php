<?php

declare(strict_types=1);

namespace QaImpact\Exception;

use QaImpact\Cli\ExitCode;

final class InvalidInputException extends QaImpactException
{
    public function exitCode(): ExitCode
    {
        return ExitCode::InvalidInput;
    }
}
