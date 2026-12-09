<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * `etc/widget.xml`: the widgets editors can place in CMS content. Facts `widget_template`, one per
 * template the widget offers: subject = widget class, name = widget id, value = template
 * (an `<option value>` of its `template` parameter, or the parameter's `<value>`), data.label = the
 * widget's label.
 */
final class WidgetXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'widget.xml';
    }

    protected function kind(): string
    {
        return 'widget';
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
        foreach (self::children($root, 'widget') as $widget) {
            $id = self::attribute($widget, 'id');
            $class = self::className($widget->getAttribute('class'));
            $label = trim((string) (self::children($widget, 'label')[0] ?? null)?->textContent);
            foreach (self::children($widget, 'parameters') as $parameters) {
                foreach (self::children($parameters, 'parameter') as $parameter) {
                    if ('template' !== self::attribute($parameter, 'name')) {
                        continue;
                    }
                    $values = [];
                    foreach (self::children($parameter, 'options') as $options) {
                        foreach (self::children($options, 'option') as $option) {
                            $values[] = [self::attribute($option, 'value'), self::line($option)];
                        }
                    }
                    foreach (self::children($parameter, 'value') as $value) {
                        $values[] = [trim((string) $value->textContent), self::line($value)];
                    }
                    foreach ($values as [$template, $line]) {
                        if ('' !== $template && '' !== $id) {
                            $facts[] = new ConfigFact('widget_template', $area, $class, $id, $template, ['label' => '' === $label ? $id : $label], $line);
                        }
                    }
                }
            }
        }

        return $facts;
    }
}
