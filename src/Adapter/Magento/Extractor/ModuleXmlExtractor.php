<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * module.xml: the module name and its `<sequence>` (modules it loads after). Used to order modules
 * that app/etc/config.php does not list.
 */
final class ModuleXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'module.xml';
    }

    protected function kind(): string
    {
        return 'module';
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
        foreach (self::children($root, 'module') as $module) {
            $sequence = [];
            foreach (self::children($module, 'sequence') as $list) {
                foreach (self::children($list, 'module') as $dependency) {
                    $sequence[] = self::attribute($dependency, 'name');
                }
            }
            $facts[] = new ConfigFact('module_declaration', $area, self::attribute($module, 'name'), '', '', ['sequence' => $sequence], self::line($module));
        }

        return $facts;
    }
}
