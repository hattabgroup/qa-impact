<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * Git's diff status letters (see `git diff --raw`).
 */
enum ChangeStatus: string
{
    case Added = 'A';
    case Modified = 'M';
    case Deleted = 'D';
    case Renamed = 'R';
    case Copied = 'C';
    case TypeChanged = 'T';
    case Unmerged = 'U';
    case Unknown = 'X';

    public static function fromRaw(string $letter): self
    {
        return self::tryFrom($letter) ?? throw new \UnexpectedValueException(\sprintf('Unknown git diff status "%s".', $letter));
    }
}
