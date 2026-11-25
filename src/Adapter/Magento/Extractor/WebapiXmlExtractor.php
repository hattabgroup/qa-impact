<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * webapi.xml: `<route url method>` with its `<service class method>` and ACL resources.
 */
final class WebapiXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'webapi.xml';
    }

    protected function kind(): string
    {
        return 'webapi';
    }

    protected function version(): string
    {
        return '1';
    }

    protected function areaScoped(): bool
    {
        return false;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach (self::children($root, 'route') as $route) {
            $url = self::attribute($route, 'url');
            $method = strtoupper(self::attribute($route, 'method'));
            $service = self::children($route, 'service')[0] ?? null;
            if ('' === $url || '' === $method || null === $service) {
                continue;
            }
            $resources = [];
            foreach (self::children($route, 'resources') as $list) {
                foreach (self::children($list, 'resource') as $resource) {
                    $resources[] = self::attribute($resource, 'ref');
                }
            }
            $facts[] = new ConfigFact(
                'webapi_route',
                $area,
                $method . ' ' . $url,
                '',
                self::className($service->getAttribute('class')) . '::' . self::attribute($service, 'method'),
                ['resources' => $resources],
                self::line($route),
            );
        }

        return $facts;
    }
}
