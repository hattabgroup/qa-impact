<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * What the impact tracer does with an edge kind an adapter derives. The tracer follows roles, never
 * kind names, so a new adapter's edges are traced without core changes (ADR 0002).
 */
enum EdgeRole: string
{
    /** Followed from target to source like a call: the source runs or renders the target. */
    case Call = 'call';

    /**
     * An implementation chosen for a type (Magento's `di_preference`, Laravel's container binding).
     * Not followed as a caller: a changed implementation is lifted to the type, and a changed binding
     * reaches every method of the implementation.
     */
    case Binding = 'binding';

    /** Another name for a type (Magento's `virtual_type`). Not followed as a caller; resolved like a binding. */
    case Alias = 'alias';

    /** Code that wraps a method of another class (Magento's `plugin`): followed, and compared as configuration. */
    case Interception = 'interception';

    /** A handler subscribed to an event (Magento's `observer`, Laravel's listener): followed, and compared as configuration. */
    case Subscription = 'subscription';

    /** A view that creates an object of a class (Magento's `creates_block`): it may run any member of that class. */
    case Creates = 'creates';
}
