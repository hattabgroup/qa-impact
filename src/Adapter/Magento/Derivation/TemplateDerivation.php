<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Templates set in PHP (facts `php_template`), as `template` edges to the template files:
 *
 *   C::$_template → file   `protected $_template = '…'` in C, and in every subclass that does not
 *                          declare `$_template` itself (a relative template belongs to the subclass's
 *                          module, as Magento resolves it). Layout blocks of class C that set no
 *                          template link to this node (LayoutDerivation).
 *   C::m() → file          `setTemplate('…')` (or `$this->_template = '…'`) inside C::m(): running m
 *                          renders the template, through C or through the block m configures.
 *
 * Classes of disabled modules are ignored. Templates computed at run time (constants, variables,
 * getTemplate() overrides) are not read.
 */
final class TemplateDerivation
{
    /** @var list<DerivedEdge> */
    public array $edges = [];

    /** @var array<string, true> class keys whose `$_template` node has template edges */
    private array $defaults = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
        private readonly TemplateResolver $templates,
    ) {}

    public function derive(): void
    {
        $edges = [];
        /** @var array<string, array{display: string, value: string, path: string, line: int}> $declared */
        $declared = [];
        foreach ($this->view->configFacts(['php_template']) as ['path' => $path, 'fact' => $fact]) {
            $owner = $this->modules->ownerOf($path);
            if (null !== $owner && 'module' === $owner->type && !$owner->isActive()) {
                continue;
            }
            if ('property' === $fact->string('kind')) {
                $declared[strtolower($fact->subject)] ??= ['display' => $fact->subject, 'value' => $fact->value, 'path' => $path, 'line' => $fact->line];
                continue;
            }
            $this_ = true === ($fact->data['this'] ?? null);
            $via = \sprintf("%ssetTemplate('%s') in %s::%s()", $this_ ? '$this->' : '', $fact->value, $fact->subject, $fact->name);
            $this->link($edges, SymbolId::method($fact->subject, $fact->name), $fact->value, $this_ ? $fact->subject : '', $via, $path, $fact->line);
        }

        $children = [];
        foreach ($this->view->edgesOfKinds(['extends']) as $edge) {
            $children[$edge['dst_key']][$edge['src_key']] = $edge['src_display'];
        }
        foreach ($declared as $key => $declaration) {
            if ('' === $declaration['value']) {
                continue;
            }
            $queue = [[$key, $declaration['display']]];
            $seen = [$key => true];
            for ($i = 0; $i < \count($queue); ++$i) {
                [$class, $display] = $queue[$i];
                $via = \sprintf("\$_template = '%s' in %s", $declaration['value'], $declaration['display']) . ($class === $key ? '' : \sprintf('; %s inherits it', $display));
                if ($this->link($edges, SymbolId::property($display, '_template'), $declaration['value'], $display, $via, $declaration['path'], $declaration['line'])) {
                    $this->defaults[(string) $class] = true;
                }
                foreach ($children[$class] ?? [] as $child => $childDisplay) {
                    if (!isset($declared[$child]) && !isset($seen[$child])) {
                        $seen[$child] = true;
                        $queue[] = [(string) $child, $childDisplay];
                    }
                }
            }
        }
        $this->edges = array_values($edges);
    }

    /** Whether blocks of the class render a template its PHP declares (`$_template`, own or inherited). */
    public function hasDefaultTemplate(string $classKey): bool
    {
        return isset($this->defaults[$classKey]);
    }

    /**
     * @param array<string, DerivedEdge> $edges
     */
    private function link(array &$edges, SymbolId $source, string $template, string $blockClass, string $via, string $path, int $line): bool
    {
        $id = TemplateResolver::templateId($template, $blockClass);
        if (null === $id) {
            return false;
        }
        $linked = false;
        foreach ($this->templates->files($id[0], $id[1], ['frontend', 'adminhtml']) as $file) {
            $target = SymbolId::file($file['path']);
            $edges[$source->key . "\0" . $target->key . "\0" . $file['area']] ??= new DerivedEdge(
                $source,
                $target,
                'template',
                null === $file['theme'] ? Strength::Proven : Strength::Inferred,
                $via . (null === $file['theme'] ? '' : \sprintf('; theme %s overrides it', $file['theme'])),
                $file['area'],
                $path,
                $line,
            );
            $linked = true;
        }

        return $linked;
    }
}
