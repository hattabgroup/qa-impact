<?php

declare(strict_types=1);

namespace QaImpact\Change;

enum ComparisonMode: string
{
    /** `--base=A --head=B`: tree of A against tree of B (`git diff A B`). */
    case Explicit = 'explicit';

    /** `--mr --target=T --head=B`: merge base of T and B against B (`git diff T...B`). */
    case MergeRequest = 'merge-request';
}
