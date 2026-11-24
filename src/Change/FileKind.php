<?php

declare(strict_types=1);

namespace QaImpact\Change;

/**
 * What a tree entry is, derived from its Git mode.
 */
enum FileKind: string
{
    case File = 'file';
    case Symlink = 'symlink';
    /** A gitlink (mode 160000). Not analysed; recorded so the report can say so. */
    case Submodule = 'submodule';

    /**
     * @param string $mode octal mode from `git diff --raw`, e.g. "100644"; "000000" means "absent on this side"
     */
    public static function fromMode(string $mode): ?self
    {
        return match ($mode) {
            '000000' => null,
            '120000' => self::Symlink,
            '160000' => self::Submodule,
            default => self::File,
        };
    }
}
