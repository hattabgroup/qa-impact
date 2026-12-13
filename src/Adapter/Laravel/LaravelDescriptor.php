<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\SelectorSyntax;
use QaImpact\Php\PhpAnalysisFeatures;

/**
 * What the Laravel adapter adds (ADR 0002). Laravel has no areas, and its components are the
 * Composer packages. Stage L3 declares the HTTP entry points; later stages add the console (L4),
 * the container and events (L5), views (L6) and Filament (L7).
 */
final class LaravelDescriptor
{
    public static function create(): AdapterDescriptor
    {
        return new AdapterDescriptor(
            adapter: 'laravel',
            entryPointKinds: [
                // ep:route:<METHOD>:<uri>. The definition (middleware, name, domain) is its `via`, so a
                // change of the middleware alone makes the route `changed`.
                new EntryPointKind('route', 'route', 10, true, SelectorSyntax::MethodPath, '"METHOD /uri" or "/uri", e.g. "GET /users/{user}"', compareDefinition: true),
                // ep:route_group:global|web|api: every route of a middleware group (D18).
                new EntryPointKind('route_group', 'route group', 20, false, SelectorSyntax::Name, 'web', specialNames: ['global' => 'every route', 'web' => 'every web route', 'api' => 'every API route']),
            ],
            edgeKinds: [],
            areas: [],
            componentNoun: 'package',
            componentPattern: '^[a-z0-9*_.-]+\/[a-z0-9*_.-]+$',
            componentExample: 'acme/billing',
            phpFeatures: new PhpAnalysisFeatures(namedClosures: true, containerResolution: true),
        );
    }
}
