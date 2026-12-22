<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Index\Extraction\ProjectCodeExtractor;
use QaImpact\Php\Ast\PhpAst;

/**
 * UI component scripts and Knockout templates a project class names in PHP, typically the jsLayout
 * a block builds (`'component' => 'Vendor_Module/js/view/x'`, `'template' => 'Vendor_Module/x'`).
 * Facts, with the class as subject (FrontendDerivation links the class to the files):
 *
 *   js_component   name "component", value = module id
 *   ko_template    name "template", value = Knockout template id
 *
 * Only array items with a string key and a `Vendor_Module/…` string value count. Like
 * JsModuleExtractor, only project code is read (ProjectCodeExtractor): other vendor classes name
 * vendor scripts.
 */
final class PhpJsLayoutExtractor implements ProjectCodeExtractor
{
    public function id(): string
    {
        return 'magento-php-js-layout@1';
    }

    public function supports(string $path): bool
    {
        return 'php' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (1 !== preg_match('#[\'"](?:component|template)[\'"]\s*=>\s*[\'"][A-Za-z0-9]+_[A-Za-z0-9]+/#', $content)) {
            return new FileFacts();
        }
        $ast = PhpAst::parse($content, $path);
        if (!$ast->ok()) {
            return new FileFacts();
        }
        $facts = [];
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($ast->stmts, Stmt\Class_::class) as $class) {
            if (null === $class->namespacedName) {
                continue;
            }
            $name = $class->namespacedName->toString();
            foreach ($finder->findInstanceOf($class->stmts, Expr\ArrayItem::class) as $item) {
                if (!$item->key instanceof String_ || !$item->value instanceof String_ || !\in_array($item->key->value, ['component', 'template'], true)) {
                    continue;
                }
                $value = $item->value->value;
                if (1 === preg_match('#^[A-Za-z0-9]+_[A-Za-z0-9]+/#', $value) && JsLiteral::isModuleId($value)) {
                    $facts[] = new ConfigFact('component' === $item->key->value ? 'js_component' : 'ko_template', 'global', $name, $item->key->value, $value, [], $item->getStartLine());
                }
            }
        }
        usort($facts, static fn(ConfigFact $a, ConfigFact $b): int => [$a->line, $a->type, $a->value] <=> [$b->line, $b->type, $b->value]);

        return new FileFacts(config: array_values(array_unique($facts, \SORT_REGULAR)));
    }
}
