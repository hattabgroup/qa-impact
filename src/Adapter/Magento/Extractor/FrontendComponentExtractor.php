<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * Scripts a template loads, read statically. Facts:
 *
 *   js_component   value = module id or alias; name = how: "x-magento-init" (a component key of a
 *                  `<script type="text/x-magento-init">` object), "data-mage-init" (a component key
 *                  of the attribute), "require" (an inline `require([...])`), "component" (a
 *                  `component` value inside either)
 *   ko_template    value = Knockout template id (a `template` value inside either)
 *
 * PHP inside the script or attribute counts as a neutral value. In a `data-mage-init` attribute, the
 * PHP itself is read too: a `'Vendor_Module/js/…' =>` key of an array it encodes
 * (`$block->encodeJson(['Vendor_Module/js/x' => […]])`) names a component.
 */
final class FrontendComponentExtractor implements FileExtractor
{
    public function id(): string
    {
        return 'magento-frontend-component@2';
    }

    public function supports(string $path): bool
    {
        return 'phtml' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (false === stripos($content, 'x-magento-init') && false === stripos($content, 'data-mage-init') && false === stripos($content, 'require')) {
            return new FileFacts();
        }
        $facts = [];
        $lineAt = static fn(int $offset): int => substr_count($content, "\n", 0, $offset) + 1;

        preg_match_all('#<script\b[^>]*type\s*=\s*["\']text/x-magento-init["\'][^>]*>(.*?)</script>#is', $content, $scripts, \PREG_OFFSET_CAPTURE);
        foreach ($scripts[1] as [$body, $offset]) {
            $facts = [...$facts, ...self::components(self::withoutPhp($body), $lineAt($offset), 'x-magento-init', 2)];
        }
        // PHP blocks are masked first: their quotes would end the attribute early. Newlines are kept,
        // so offsets in the masked text give the same lines.
        $php = [];
        $masked = (string) preg_replace_callback('#<\?(?:php|=)?.*?(?:\?>|$)#s', static function (array $m) use (&$php): string {
            $php[] = $m[0];

            return "\x01" . (\count($php) - 1) . "\x02" . str_repeat("\n", substr_count($m[0], "\n"));
        }, $content);
        $maskedLineAt = static fn(int $offset): int => substr_count($masked, "\n", 0, $offset) + 1;
        preg_match_all('#data-mage-init\s*=\s*([\'"])(.*?)\1#s', $masked, $attributes, \PREG_OFFSET_CAPTURE);
        foreach ($attributes[2] as [$value, $offset]) {
            $json = (string) preg_replace('#\x01\d+\x02#', '0', $value);
            $facts = [...$facts, ...self::components(html_entity_decode($json, \ENT_QUOTES | \ENT_HTML5), $maskedLineAt($offset), 'data-mage-init', 1)];
            preg_match_all('#\x01(\d+)\x02#', $value, $blocks, \PREG_OFFSET_CAPTURE);
            foreach ($blocks[1] as [$index, $at]) {
                $code = $php[(int) $index];
                preg_match_all('#([\'"])([A-Za-z0-9]+_[A-Za-z0-9]+/[A-Za-z0-9_./-]+)\1\s*=>#', $code, $keys, \PREG_OFFSET_CAPTURE);
                foreach ($keys[2] as [$id, $keyAt]) {
                    if (JsLiteral::isModuleId($id)) {
                        $facts[] = new ConfigFact('js_component', 'global', '', 'data-mage-init', $id, [], $maskedLineAt($offset + $at) + substr_count($code, "\n", 0, $keyAt));
                    }
                }
            }
        }
        preg_match_all('#\brequire\s*\(\s*\[([^\]]*)\]#', $content, $requires, \PREG_OFFSET_CAPTURE);
        foreach ($requires[1] as [$list, $offset]) {
            preg_match_all('#([\'"])([^\'"]+)\1#', $list, $ids, \PREG_OFFSET_CAPTURE);
            foreach ($ids[2] as [$id, $at]) {
                if (JsLiteral::isModuleId($id)) {
                    $facts[] = new ConfigFact('js_component', 'global', '', 'require', $id, [], $lineAt($offset + $at));
                }
            }
        }
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => [$a->line, $a->type, $a->name, $a->value] <=> [$b->line, $b->type, $b->name, $b->value]);

        return new FileFacts(config: array_values(array_unique($facts, \SORT_REGULAR)));
    }

    /**
     * Component keys at the given depth (x-magento-init: {selector: {component: …}}; data-mage-init:
     * {component: …}), and `component` / `template` values anywhere below.
     *
     * @return list<ConfigFact>
     */
    private static function components(string $json, int $firstLine, string $how, int $depth): array
    {
        $tokens = JsLiteral::tokenize($json, $firstLine);
        $i = 0;
        while (isset($tokens[$i]) && !('punct' === $tokens[$i][0] && '{' === $tokens[$i][1])) {
            ++$i;
        }
        if (!isset($tokens[$i])) {
            return [];
        }
        $root = JsLiteral::parse($tokens, $i);
        $level = [$root];
        for ($d = 1; $d < $depth; ++$d) {
            $next = [];
            foreach ($level as $node) {
                foreach ($node->entries as $entry) {
                    $next[] = $entry['value'];
                }
            }
            $level = $next;
        }
        $facts = [];
        foreach ($level as $node) {
            foreach ($node->entries as $entry) {
                if (JsLiteral::isModuleId($entry['key'])) {
                    $facts[] = new ConfigFact('js_component', 'global', '', $how, $entry['key'], [], $entry['line']);
                }
            }
        }
        foreach ($root->stringsOf(['component', 'template']) as $found) {
            if (JsLiteral::isModuleId($found['value'])) {
                $facts[] = new ConfigFact('component' === $found['key'] ? 'js_component' : 'ko_template', 'global', '', $found['key'], $found['value'], [], $found['line']);
            }
        }

        return $facts;
    }

    /** PHP blocks become a neutral token; newlines are kept so lines stay right. */
    private static function withoutPhp(string $body): string
    {
        return (string) preg_replace_callback('#<\?(?:php|=)?.*?(?:\?>|$)#s', static fn(array $m): string => '0' . str_repeat("\n", substr_count($m[0], "\n")), $body);
    }
}
