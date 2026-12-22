<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * Page layout files: `<module>/view/<area>/layout/<handle>.xml` and, in a theme,
 * `<theme>/<Vendor_Module>/layout/<handle>.xml` (also under `layout/override/…`).
 *
 * Facts, with the handle (the file name) as subject:
 *
 *   layout_block   name = block name, value = class. From `<block class>`, `<referenceBlock class>`
 *                  (element in data), and `<argument xsi:type="object">` (data: argument name, the
 *                  block it belongs to as name): a view model or other object the block's template uses.
 *   layout_update  value = a handle this one includes (`<update handle>`).
 *   layout_template name = block name, value = the template as written ("Vendor_Module::path.phtml",
 *                  or a path relative to the block's module). From the `template` attribute of
 *                  `<block>`/`<referenceBlock>` and from a string argument named "template" (block
 *                  arguments, `<action method="setTemplate">`). data: element, and the block's class
 *                  when the element declares one (a relative template belongs to the class's module).
 *   js_component   value = a jsLayout `<item name="component" xsi:type="string">` (a UI component script).
 *   ko_template    value = a jsLayout `<item name="template" xsi:type="string">` (a Knockout template).
 *   page_asset     name = css, link or script, value = its `src` in `<head>` (not a URL).
 *   layout_ui_component value = the name of a `<uiComponent name>`: the page loads
 *                  `ui_component/<name>.xml` (LayoutDerivation finds the files).
 *
 * The area of a module file comes from its path (frontend, adminhtml, base); a theme file records
 * area "theme", and the theme's registered name ("frontend/Vendor/theme") gives the area later.
 */
final class LayoutXmlExtractor extends XmlConfigExtractor
{
    public const string THEME_AREA = 'theme';

    private const string XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const string OVERRIDE = '(?:override/(?:base|theme/[^/]+/[^/]+)/)?';

    protected function fileName(): string
    {
        return 'layout';
    }

    protected function kind(): string
    {
        return 'layout';
    }

    protected function version(): string
    {
        return '4';
    }

    protected function areaScoped(): bool
    {
        return true;
    }

    protected function areaOf(string $path): ?string
    {
        return self::layoutArea($path);
    }

    /** frontend, adminhtml or base for a module layout file, "theme" for a theme layout file, null for other paths. */
    public static function layoutArea(string $path): ?string
    {
        if (1 === preg_match('#(?:^|/)view/(frontend|adminhtml|base)/layout/' . self::OVERRIDE . '[^/]+\.xml$#', $path, $m)) {
            return $m[1];
        }
        if (1 === preg_match('#(?:^|/)[A-Z][A-Za-z0-9]*_[A-Za-z0-9]+/layout/' . self::OVERRIDE . '[^/]+\.xml$#', $path)) {
            return self::THEME_AREA;
        }

        return null;
    }

    /** The handle a layout file declares: its file name. */
    public static function handleOf(string $path): string
    {
        return basename($path, '.xml');
    }

    /** `Vendor_Module` of a theme layout file, or null. */
    public static function themeModuleOf(string $path): ?string
    {
        return 1 === preg_match('#(?:^|/)([A-Z][A-Za-z0-9]*_[A-Za-z0-9]+)/layout/' . self::OVERRIDE . '[^/]+\.xml$#', $path, $m) ? $m[1] : null;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach (self::descendants($root, ['block', 'referenceBlock']) as $block) {
            $class = self::className($block->getAttribute('class'));
            if ('' !== $class) {
                $facts[] = new ConfigFact('layout_block', $area, '', self::attribute($block, 'name'), $class, ['element' => $block->localName], self::line($block));
            }
        }
        foreach (self::descendants($root, ['block', 'referenceBlock']) as $block) {
            $template = self::attribute($block, 'template');
            if ('' !== $template) {
                $facts[] = new ConfigFact('layout_template', $area, '', self::attribute($block, 'name'), $template, ['element' => $block->localName, 'class' => self::className($block->getAttribute('class'))], self::line($block));
            }
        }
        foreach (self::descendants($root, ['argument']) as $argument) {
            $type = trim($argument->hasAttributeNS(self::XSI, 'type') ? $argument->getAttributeNS(self::XSI, 'type') : $argument->getAttribute('xsi:type'));
            $owner = self::ownerBlock($argument);
            $ownerName = null === $owner ? '' : self::attribute($owner, 'name');
            if ('string' === $type && 'template' === self::attribute($argument, 'name')) {
                $template = trim((string) $argument->textContent);
                if ('' !== $template) {
                    $facts[] = new ConfigFact('layout_template', $area, '', $ownerName, $template, ['element' => 'argument', 'class' => null === $owner ? '' : self::className($owner->getAttribute('class'))], self::line($argument));
                }
                continue;
            }
            $class = self::className((string) $argument->textContent);
            if ('object' !== $type || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $class)) {
                continue;
            }
            $facts[] = new ConfigFact('layout_block', $area, '', $ownerName, $class, ['element' => 'argument', 'argument' => self::attribute($argument, 'name')], self::line($argument));
        }
        // jsLayout: UI components and their Knockout templates.
        foreach (self::descendants($root, ['item']) as $item) {
            $name = self::attribute($item, 'name');
            $type = trim($item->hasAttributeNS(self::XSI, 'type') ? $item->getAttributeNS(self::XSI, 'type') : $item->getAttribute('xsi:type'));
            $value = trim((string) $item->textContent);
            if (\in_array($name, ['component', 'template'], true) && 'string' === $type && JsLiteral::isModuleId($value) && str_contains($value, '/')) {
                $facts[] = new ConfigFact('component' === $name ? 'js_component' : 'ko_template', $area, '', '', $value, [], self::line($item));
            }
        }
        // Head assets: <css src>, <link src>, <script src>.
        foreach (self::descendants($root, ['css', 'link', 'script']) as $asset) {
            $src = self::attribute($asset, 'src');
            if ('' !== $src && !str_contains($src, '://') && 'url' !== self::attribute($asset, 'src_type')) {
                $facts[] = new ConfigFact('page_asset', $area, '', $asset->tagName, $src, [], self::line($asset));
            }
        }
        foreach (self::descendants($root, ['uiComponent']) as $component) {
            $name = self::attribute($component, 'name');
            if (1 === preg_match('/^[A-Za-z0-9_.-]+$/', $name)) {
                $facts[] = new ConfigFact('layout_ui_component', $area, '', '', $name, [], self::line($component));
            }
        }
        foreach (self::descendants($root, ['update']) as $update) {
            $handle = self::attribute($update, 'handle');
            if ('' !== $handle) {
                $facts[] = new ConfigFact('layout_update', $area, '', '', $handle, [], self::line($update));
            }
        }
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => [$a->line, $a->type, $a->value] <=> [$b->line, $b->type, $b->value]);

        return $facts;
    }

    /** The `<block>` or `<referenceBlock>` an element belongs to. */
    private static function ownerBlock(\DOMElement $element): ?\DOMElement
    {
        for ($owner = $element->parentNode; $owner instanceof \DOMElement; $owner = $owner->parentNode) {
            if (\in_array($owner->localName, ['block', 'referenceBlock'], true)) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * @param list<string> $names
     *
     * @return list<\DOMElement>
     */
    private static function descendants(\DOMElement $root, array $names): array
    {
        $found = [];
        foreach ($root->getElementsByTagName('*') as $element) {
            if (\in_array($element->localName, $names, true)) {
                $found[] = $element;
            }
        }

        return $found;
    }
}
