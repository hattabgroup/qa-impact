<?php

declare(strict_types=1);

namespace QaImpact\Php;

enum UnresolvedReason: string
{
    /** `$obj->$name()`, `X::$name()` */
    case DynamicMethodName = 'dynamic_method_name';
    /** `new $class`, `$class::m()` */
    case VariableClass = 'variable_class';
    /** `$x->m()` where the type of `$x` is unknown, including results of calls into other classes */
    case UnknownReceiverType = 'unknown_receiver_type';
    /** The receiver could be one of several declared types (`A|B`). */
    case UnionReceiverType = 'union_receiver_type';
    /** The class handles the call through `__call`/`__callStatic` (e.g. DataObject getters). */
    case MagicCall = 'magic_call';
    /** `call_user_func()`, `call_user_func_array()` */
    case CallUserFunc = 'call_user_func';
    /** `$fn()`, `$callable(...)` */
    case DynamicFunction = 'dynamic_function';
    /** `$this` inside an anonymous class */
    case AnonymousClass = 'anonymous_class';
    /** An event manager dispatches an event whose name is computed (`$this->_eventPrefix . '_save_after'`). */
    case DynamicEventName = 'dynamic_event_name';
    /** A view rendered by a computed name (`view($name)`); adapters that resolve view names report it. */
    case DynamicViewName = 'dynamic_view_name';
    /** A service resolved from the container by a computed id (`app($id)`, `$container->make($class)`). */
    case ContainerResolution = 'container_resolution';
}
