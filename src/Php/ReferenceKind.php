<?php

declare(strict_types=1);

namespace QaImpact\Php;

enum ReferenceKind: string
{
    /** `$obj->m()`, `$this->m()`, `$obj?->m()` */
    case Call = 'call';
    /** `X::m()`, `self::m()`, `parent::m()`, `static::m()` */
    case StaticCall = 'static_call';
    /** `new X()` → `X::__construct()` */
    case New = 'new';
    /** `f()` */
    case FunctionCall = 'function_call';
    /** `X::CONST`, `Enum::Case` */
    case ConstFetch = 'const_fetch';
    case Extends = 'extends';
    case Implements = 'implements';
    case UsesTrait = 'uses_trait';
    /** `$eventManager->dispatch('event_name')` → the `event:event_name` pseudo-symbol */
    case Dispatch = 'dispatch';
    /** The code around a closure defines it and may run it (PhpAnalysisFeatures::$namedClosures) */
    case Closure = 'closure';
}
