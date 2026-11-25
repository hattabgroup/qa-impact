<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * events.xml: `<event name>` with its `<observer name instance disabled>` declarations.
 * Event names are lowercased (Magento dispatches them lowercased).
 */
final class EventsXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'events.xml';
    }

    protected function kind(): string
    {
        return 'events';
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
        foreach (self::children($root, 'event') as $event) {
            $name = strtolower(self::attribute($event, 'name'));
            if ('' === $name) {
                continue;
            }
            foreach (self::children($event, 'observer') as $observer) {
                $data = [];
                $disabled = self::boolean($observer, 'disabled');
                if (null !== $disabled) {
                    $data['disabled'] = $disabled;
                }
                $facts[] = new ConfigFact('observer', $area, $name, self::attribute($observer, 'name'), self::className($observer->getAttribute('instance')), $data, self::line($observer));
            }
        }

        return $facts;
    }
}
