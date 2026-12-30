<?php

declare(strict_types=1);

namespace QaImpact\Store;

use QaImpact\Change\ComparisonMode;

/** What a report run from the dashboard compares (docs/dashboard.md, "Run a report"). */
enum RunKind: string
{
    /** A branch against its target branch, as a merge request shows it. */
    case Branch = 'branch';

    /** One commit against its first parent. */
    case Commit = 'commit';

    /** Any two commits, branches or tags. */
    case Range = 'range';

    /** How `analyze` compares the two commits. */
    public function mode(): ComparisonMode
    {
        return self::Branch === $this ? ComparisonMode::MergeRequest : ComparisonMode::Explicit;
    }
}
