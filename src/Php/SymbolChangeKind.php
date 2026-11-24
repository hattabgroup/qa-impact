<?php

declare(strict_types=1);

namespace QaImpact\Php;

enum SymbolChangeKind: string
{
    /** Exists only at head. */
    case Added = 'added';
    /** Exists only at base. Traced with the base revision's relationships. */
    case Removed = 'removed';
    /** Parameters, return type, modifiers or attributes changed (callers may break). For a class: its header. */
    case SignatureChanged = 'signature_changed';
    /** Same signature, different code. For constants/properties/enum cases: the definition changed. */
    case BodyChanged = 'body_changed';
    /** Lines inside the symbol changed but its tokens did not: whitespace, comments, docblocks. */
    case FormattingOnly = 'formatting_only';
    /** Class-level code outside members changed, e.g. `use SomeTrait;`. */
    case ClassLevel = 'class_level';
    /** Code outside every class and function changed: namespace, imports, top-level statements. */
    case FileLevel = 'file_level';
    /** Identical symbol now lives in another file (e.g. a class moved between paths). */
    case Moved = 'moved';
}
