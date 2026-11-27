<?php

declare(strict_types=1);

namespace QaImpact\Change;

enum ComparisonMode: string
{
    /** `--base=A --head=B`: tree of A against tree of B (`git diff A B`). */
    case Explicit = 'explicit';

    /** `--mr --target=T --head=B`: merge base of T and B against B (`git diff T...B`). */
    case MergeRequest = 'merge-request';

    /**
     * `--deployed`: the previously deployed revision against the newly deployed one, which descends
     * from it (`git diff PREV CURR`). A non-descendant (force push, branch reset) is also a deploy,
     * with a warning.
     */
    case Deploy = 'deploy';

    /** `--deployed` where the new revision is an ancestor of the previous one: a rollback. */
    case Rollback = 'rollback';
}
