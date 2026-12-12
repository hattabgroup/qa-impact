<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * How a scenario catalog names entry points of one kind (`rest: "GET /V1/x"`). Each syntax turns the
 * catalog value into a glob over entry point ids.
 */
enum SelectorSyntax: string
{
    /** `"GET /V1/carts/mine"` or `"/V1/carts/*"` (any method) → `ep:<kind>:GET:/V1/carts/mine` */
    case MethodPath = 'method_path';

    /** `'Acme\Api\CartInterface::save'` → `ep:<kind>:Acme\Api\CartInterface::save` (no "()") */
    case Operation = 'operation';

    /** `"frontend:checkout/cart/add"` or `"checkout/cart/*"` (any area) → `ep:<kind>:frontend:checkout/cart/add` */
    case AreaPath = 'area_path';

    /** `"frontend:catalog_product_view"` or `"default"` (any area) → `ep:<kind>:frontend:catalog_product_view` */
    case AreaHandle = 'area_handle';

    /** A name without spaces, `"sales_clean_quotes"` → `ep:<kind>:sales_clean_quotes` */
    case Name = 'name';
}
