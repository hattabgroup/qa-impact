<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Index\Extraction\ProjectCodeExtractor;

/**
 * What a project script under `web/` loads, read with patterns, not parsed. Facts:
 *
 *   js_dependency   value = a module id of `define([...])` / `require([...])` (relative ids as written)
 *   js_component    value = a `component: '…'` string (UI components)
 *   ko_template     value = a `template: '…'` string (Knockout templates)
 *
 * Only the scripts a project writes are read (ProjectCodeExtractor): its own modules, themes and
 * packages, and its theme overrides. Other vendor scripts are listed, so they can be resolved, but
 * not read.
 */
final class JsModuleExtractor implements ProjectCodeExtractor
{
    public function id(): string
    {
        return 'magento-js-module@1';
    }

    public function supports(string $path): bool
    {
        return str_ends_with(strtolower($path), '.js')
            && str_contains($path, '/web/') && RequireJsConfigExtractor::FILE !== basename($path)
            && !str_ends_with(strtolower($path), '.min.js');
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $lineAt = static fn(int $offset): int => substr_count($content, "\n", 0, $offset) + 1;
        $facts = [];
        preg_match_all('#\b(?:define|require|requirejs)\s*\(\s*(?:([\'"])[^\'"]*\1\s*,\s*)?\[([^\]]*)\]#', $content, $lists, \PREG_OFFSET_CAPTURE);
        foreach ($lists[2] as [$list, $offset]) {
            preg_match_all('#([\'"])([^\'"]+)\1#', $list, $ids, \PREG_OFFSET_CAPTURE);
            foreach ($ids[2] as [$id, $at]) {
                if (JsLiteral::isModuleId($id)) {
                    $facts[] = new ConfigFact('js_dependency', 'global', '', '', $id, [], $lineAt($offset + $at));
                }
            }
        }
        preg_match_all('#(?<![A-Za-z0-9_$])([\'"]?)(component|template)\1\s*:\s*([\'"])([^\'"\n]+)\3#', $content, $values, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);
        foreach ($values as $match) {
            $id = $match[4][0];
            if (JsLiteral::isModuleId($id) && str_contains($id, '/')) {
                $facts[] = new ConfigFact('component' === $match[2][0] ? 'js_component' : 'ko_template', 'global', '', '', $id, [], $lineAt($match[4][1]));
            }
        }
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => [$a->line, $a->type, $a->value] <=> [$b->line, $b->type, $b->value]);

        return new FileFacts(config: array_values(array_unique($facts, \SORT_REGULAR)));
    }
}
