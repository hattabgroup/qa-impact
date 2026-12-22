<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EdgeKind;
use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\Magento\Derivation\WidgetDerivation;
use QaImpact\Adapter\SelectorSyntax;

/**
 * Magento's entry point kinds, edge kinds and areas, as the core handled them in v0.1, plus the
 * bin/magento commands (0.2.4). Tests\Unit\Adapter\MagentoDescriptorTest checks this against the
 * parity goldens.
 */
final class MagentoDescriptor
{
    public static function create(): AdapterDescriptor
    {
        return new AdapterDescriptor(
            adapter: 'magento',
            entryPointKinds: [
                new EntryPointKind('rest', 'REST', 10, true, SelectorSyntax::MethodPath, '"METHOD /path" or "/path", e.g. "GET /V1/carts/mine"'),
                new EntryPointKind('soap', 'SOAP', 20, false, SelectorSyntax::Operation, 'Acme\Api\CartInterface::save'),
                new EntryPointKind('graphql', 'GraphQL', 30, false, SelectorSyntax::Name, 'Query.products'),
                new EntryPointKind('http', 'HTTP', 40, true, SelectorSyntax::AreaPath, '"[area:]frontName/controller/action", e.g. "frontend:checkout/cart/add"'),
                new EntryPointKind('layout', 'page layout', 50, true, SelectorSyntax::AreaHandle, '"[area:]handle", e.g. "frontend:catalog_product_view" or "default"', specialNames: ['default' => 'every page'], targetsClass: true),
                new EntryPointKind('consumer', 'consumer', 60, false, SelectorSyntax::Name, 'async.operations.all'),
                new EntryPointKind('cron', 'cron', 70, false, SelectorSyntax::Name, 'sales_clean_quotes'),
                // Since 0.2.4 (schema 1.2): a result that reaches one is written as 1.2.
                new EntryPointKind('cli', 'bin/magento command', 80, false, SelectorSyntax::Name, 'indexer:reindex'),
            ],
            edgeKinds: [
                new EdgeKind('di_preference', EdgeRole::Binding, comparedAsConfiguration: true),
                new EdgeKind('virtual_type', EdgeRole::Alias, comparedAsConfiguration: true),
                new EdgeKind('plugin', EdgeRole::Interception, comparedAsConfiguration: true),
                new EdgeKind('observer', EdgeRole::Subscription, comparedAsConfiguration: true),
                new EdgeKind('creates_block', EdgeRole::Creates),
                new EdgeKind('ui_data_provider', EdgeRole::Creates),
                // Generated classes (factories, proxies) and views: followed like calls.
                new EdgeKind('generated', EdgeRole::Call),
                new EdgeKind('layout_file', EdgeRole::Call),
                new EdgeKind('layout_update', EdgeRole::Call),
                new EdgeKind('template', EdgeRole::Call),
                new EdgeKind('block_template', EdgeRole::Call),
                new EdgeKind(WidgetDerivation::KIND, EdgeRole::Call),
                new EdgeKind('js_component', EdgeRole::Call),
                new EdgeKind('js_dependency', EdgeRole::Call),
                new EdgeKind('ko_template', EdgeRole::Call),
                new EdgeKind('page_asset', EdgeRole::Call),
                new EdgeKind('requirejs_config', EdgeRole::Call),
                new EdgeKind('requirejs_deps', EdgeRole::Call),
                new EdgeKind('requirejs_mixin', EdgeRole::Call),
                new EdgeKind('theme_style', EdgeRole::Call),
                new EdgeKind('ui_component', EdgeRole::Call),
            ],
            areas: Area::AREAS,
            componentNoun: 'module',
            componentPattern: '^[A-Za-z0-9*]+_[A-Za-z0-9_*]+$',
            componentExample: 'Acme_Cart',
        );
    }
}
