<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * di.xml: `<preference>`, `<type>`/`<virtualType>` with `<plugin>` declarations, `<virtualType>`
 * bases, and object arguments (recorded as evidence, not traced).
 */
final class DiXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'di.xml';
    }

    protected function kind(): string
    {
        return 'di';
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
        foreach ($root->childNodes as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            if ('preference' === $node->localName) {
                $for = self::className($node->getAttribute('for'));
                $type = self::className($node->getAttribute('type'));
                if ('' !== $for && '' !== $type) {
                    $facts[] = new ConfigFact('preference', $area, $for, '', $type, [], self::line($node));
                }
            } elseif ('type' === $node->localName || 'virtualType' === $node->localName) {
                $name = self::className($node->getAttribute('name'));
                if ('' === $name) {
                    continue;
                }
                if ('virtualType' === $node->localName) {
                    $facts[] = new ConfigFact('virtual_type', $area, $name, '', self::className($node->getAttribute('type')), [], self::line($node));
                }
                foreach (self::children($node, 'plugin') as $plugin) {
                    $data = [];
                    if ($plugin->hasAttribute('sortOrder')) {
                        $data['sortOrder'] = (int) $plugin->getAttribute('sortOrder');
                    }
                    $disabled = self::boolean($plugin, 'disabled');
                    if (null !== $disabled) {
                        $data['disabled'] = $disabled;
                    }
                    if ('virtualType' === $node->localName) {
                        $data['declared_in_virtual_type'] = true;
                    }
                    $facts[] = new ConfigFact('plugin', $area, $name, self::attribute($plugin, 'name'), self::className($plugin->getAttribute('type')), $data, self::line($plugin));
                }
                foreach (self::children($node, 'arguments') as $arguments) {
                    foreach (self::children($arguments, 'argument') as $argument) {
                        $this->objectArguments($argument, self::attribute($argument, 'name'), $name, $area, $facts);
                    }
                }
            }
        }

        return $facts;
    }

    /**
     * @param list<ConfigFact> $facts
     */
    private function objectArguments(\DOMElement $element, string $path, string $subject, string $area, array &$facts): void
    {
        $type = $element->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type') ?: $element->getAttribute('xsi:type');
        if ('object' === $type) {
            $class = self::className((string) $element->textContent);
            if ('' !== $class) {
                $facts[] = new ConfigFact('argument', $area, $subject, $path, $class, [], self::line($element));
            }

            return;
        }
        foreach (self::children($element, 'item') as $item) {
            $this->objectArguments($item, $path . '/' . self::attribute($item, 'name'), $subject, $area, $facts);
        }
    }
}
