<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * routes.xml: `<router id>` → `<route id frontName>` → the `<module name before after>` list whose
 * Controller directories serve the route.
 */
final class RoutesXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'routes.xml';
    }

    protected function kind(): string
    {
        return 'routes';
    }

    protected function version(): string
    {
        return '1';
    }

    protected function areaScoped(): bool
    {
        return true;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach (self::children($root, 'router') as $router) {
            foreach (self::children($router, 'route') as $route) {
                $modules = [];
                foreach (self::children($route, 'module') as $module) {
                    $modules[] = array_filter([
                        'name' => self::attribute($module, 'name'),
                        'before' => self::attribute($module, 'before'),
                        'after' => self::attribute($module, 'after'),
                    ], static fn(string $v): bool => '' !== $v);
                }
                $facts[] = new ConfigFact('route', $area, self::attribute($router, 'id'), self::attribute($route, 'id'), self::attribute($route, 'frontName'), ['modules' => $modules], self::line($route));
            }
        }

        return $facts;
    }
}
