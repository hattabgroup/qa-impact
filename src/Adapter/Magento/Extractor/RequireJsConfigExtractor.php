<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\ParseIssue;

/**
 * A `requirejs-config.js` (a module's `view/<area>/`, a theme's root or `<theme>/<Vendor_Module>/`),
 * read as data. Facts:
 *
 *   requirejs_map     subject = context ("*" or a module id), name = alias, value = module id
 *   requirejs_path    name = module id prefix, value = path (the first one of a fallback list)
 *   requirejs_mixin   subject = target module id, value = mixin module id (only mixins set to true)
 *   requirejs_deps    value = module id loaded on every page
 *
 * Which area the file applies to is decided later, from the component that owns it. A file whose
 * configuration object cannot be found is a parse error.
 */
final class RequireJsConfigExtractor implements FileExtractor
{
    public const string FILE = 'requirejs-config.js';

    public function id(): string
    {
        return 'magento-requirejs-config@1';
    }

    public function supports(string $path): bool
    {
        return self::FILE === basename($path);
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $tokens = JsLiteral::tokenize($content);
        $start = JsLiteral::configStart($tokens);
        if (null === $start) {
            return FileFacts::failed([new ParseIssue('No RequireJS configuration object found (expected "var config = {…}" or "require.config({…})").', 1)]);
        }
        $i = $start;
        $config = JsLiteral::parse($tokens, $i);

        $facts = [];
        foreach ($config->entry('map')->entries ?? [] as $context) {
            foreach ($context['value']->entries as $alias) {
                $id = $alias['value']->string();
                if (null !== $id) {
                    $facts[] = new ConfigFact('requirejs_map', 'global', $context['key'], $alias['key'], $id, [], $alias['line']);
                }
            }
        }
        foreach ($config->entry('paths')->entries ?? [] as $entry) {
            $value = $entry['value'];
            $path = ('array' === $value->type ? ($value->items[0] ?? null) : $value)?->string();
            if (null !== $path) {
                $facts[] = new ConfigFact('requirejs_path', 'global', '', $entry['key'], $path, [], $entry['line']);
            }
        }
        foreach ($config->entry('config')?->entry('mixins')->entries ?? [] as $target) {
            foreach ($target['value']->entries as $mixin) {
                if ($mixin['value']->isTrue()) {
                    $facts[] = new ConfigFact('requirejs_mixin', 'global', $target['key'], '', $mixin['key'], [], $mixin['line']);
                }
            }
        }
        foreach ($config->entry('deps')->items ?? [] as $dep) {
            $id = $dep->string();
            if (null !== $id) {
                $facts[] = new ConfigFact('requirejs_deps', 'global', '', '', $id, [], $dep->line);
            }
        }

        return new FileFacts(config: $facts);
    }
}
