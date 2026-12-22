<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * UI component files: `<module>/view/<area>/ui_component/<name>.xml` and, in a theme,
 * `<theme>/<Vendor_Module>/ui_component/<name>.xml`.
 *
 * Facts:
 *
 *   ui_data_provider  name = the data source name (the `<dataProvider name>`; empty in the older form),
 *                     value = the class of the component's data provider: `<dataProvider class>`
 *                     (Magento 2.2+), or the string argument "class" of a configurableObject
 *                     argument named "dataProvider" (the older form).
 *
 * The area of a module file comes from its path (frontend, adminhtml, base); a theme file records
 * area "theme", as LayoutXmlExtractor does.
 */
final class UiComponentXmlExtractor extends XmlConfigExtractor
{
    private const string XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const string CLASS_NAME = '/^[A-Za-z_][A-Za-z0-9_\\\\]*$/';

    protected function fileName(): string
    {
        return 'ui_component';
    }

    protected function kind(): string
    {
        return 'ui-component';
    }

    protected function version(): string
    {
        return '1';
    }

    protected function areaScoped(): bool
    {
        return true;
    }

    protected function areaOf(string $path): ?string
    {
        return self::componentArea($path);
    }

    /** frontend, adminhtml or base for a module UI component file, "theme" for a theme one, null for other paths. */
    public static function componentArea(string $path): ?string
    {
        if (1 === preg_match('#(?:^|/)view/(frontend|adminhtml|base)/ui_component/[^/]+\.xml$#', $path, $m)) {
            return $m[1];
        }
        if (1 === preg_match('#(?:^|/)[A-Z][A-Za-z0-9]*_[A-Za-z0-9]+/ui_component/[^/]+\.xml$#', $path)) {
            return LayoutXmlExtractor::THEME_AREA;
        }

        return null;
    }

    /** `Vendor_Module` of a theme UI component file, or null. */
    public static function themeModuleOf(string $path): ?string
    {
        return 1 === preg_match('#(?:^|/)([A-Z][A-Za-z0-9]*_[A-Za-z0-9]+)/ui_component/[^/]+\.xml$#', $path, $m) ? $m[1] : null;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach ($root->getElementsByTagName('*') as $element) {
            if ('dataProvider' === $element->localName) {
                $class = self::className($element->getAttribute('class'));
                if (1 === preg_match(self::CLASS_NAME, $class)) {
                    $facts[] = new ConfigFact('ui_data_provider', $area, '', self::attribute($element, 'name'), $class, [], self::line($element));
                }
                continue;
            }
            if ('argument' !== $element->localName || 'dataProvider' !== self::attribute($element, 'name') || 'configurableObject' !== self::type($element)) {
                continue;
            }
            foreach (self::children($element, 'argument') as $argument) {
                $class = self::className((string) $argument->textContent);
                if ('class' === self::attribute($argument, 'name') && 'string' === self::type($argument) && 1 === preg_match(self::CLASS_NAME, $class)) {
                    $facts[] = new ConfigFact('ui_data_provider', $area, '', '', $class, [], self::line($argument));
                }
            }
        }

        return $facts;
    }

    private static function type(\DOMElement $element): string
    {
        return trim($element->hasAttributeNS(self::XSI, 'type') ? $element->getAttributeNS(self::XSI, 'type') : $element->getAttribute('xsi:type'));
    }
}
