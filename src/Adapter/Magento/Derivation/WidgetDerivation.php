<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Templates a widget offers (`etc/widget.xml`): `Class::$_template → file:<template>`, kind
 * `widget_template`. Editors place widgets in CMS pages, CMS blocks and widget instances, which
 * live in the database, so these edges reach a page only when layout XML also creates the widget
 * class (its `block_template` edge leads to `$_template`). Otherwise the report names the widget.
 */
final class WidgetDerivation
{
    public const string KIND = 'widget_template';

    /** @var list<DerivedEdge> */
    public array $edges = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
        private readonly TemplateResolver $templates,
    ) {}

    public function derive(): void
    {
        $found = [];
        foreach ($this->view->configFacts(['widget_template']) as ['path' => $path, 'fact' => $fact]) {
            if ('' === $fact->subject || null === $this->modules->configFile($path, 'widget.xml', false)) {
                continue;
            }
            $id = TemplateResolver::templateId($fact->value, $fact->subject);
            if (null === $id) {
                continue;
            }
            foreach ($this->templates->files($id[0], $id[1], ['frontend']) as $file) {
                $via = \sprintf('template of widget "%s" (%s, %s)', $fact->string('label', $fact->name), $fact->name, $path)
                    . (null === $file['theme'] ? '' : \sprintf('; theme %s overrides it', $file['theme']));
                $source = SymbolId::property($fact->subject, '_template');
                $target = SymbolId::file($file['path']);
                $found[$source->key . "\0" . $target->key] ??= new DerivedEdge($source, $target, self::KIND, Strength::Inferred, $via, 'frontend', $path, $fact->line);
            }
        }
        $this->edges = array_values($found);
    }
}
