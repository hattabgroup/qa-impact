<?php

declare(strict_types=1);

namespace QaImpact\Model;

/**
 * How strongly static evidence supports a relationship. A path is as strong as its weakest hop.
 */
enum Strength: string
{
    /** Resolved exactly: a fully qualified call, `new X`, `self::`/`parent::`, `$this->m()`, an XML binding. */
    case Proven = 'proven';

    /** Resolved through a declared type, docblock, interface, convention or late static binding; runtime may differ. */
    case Inferred = 'inferred';

    /** 0 for the strongest evidence; sorts proven before inferred. */
    public function rank(): int
    {
        return Strength::Proven === $this ? 0 : 1;
    }
}
