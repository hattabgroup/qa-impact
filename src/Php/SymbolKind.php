<?php

declare(strict_types=1);

namespace QaImpact\Php;

enum SymbolKind: string
{
    case Class_ = 'class';
    case Interface_ = 'interface';
    case Trait_ = 'trait';
    case Enum_ = 'enum';
    case Method = 'method';
    case Function_ = 'function';
    case Constant = 'constant';
    case EnumCase = 'enum_case';
    case Property = 'property';
    /** A closure or arrow function, with PhpAnalysisFeatures::$namedClosures (ADR 0004) */
    case Closure = 'closure';
    /** Code outside every class and function: namespace, imports, declare, top-level statements. */
    case File = 'file';

    public function isClassLike(): bool
    {
        return \in_array($this, [self::Class_, self::Interface_, self::Trait_, self::Enum_], true);
    }

    public function isCallable(): bool
    {
        return self::Method === $this || self::Function_ === $this || self::Closure === $this;
    }
}
