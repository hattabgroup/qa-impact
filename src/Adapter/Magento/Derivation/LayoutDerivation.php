<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Extractor\LayoutXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\UiComponentXmlExtractor;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Pages, by layout handle: `ep:layout:<area>:<handle>` targets each class a layout file of that
 * handle creates (a `<block class>`, or an object argument such as a view model). Its target is
 * the class; the tracer counts the page as reached when the trace runs any method of exactly that
 * class, because the page creates the block, and the block's template may call any of its methods.
 *
 * - Module files (`view/<area>/layout`) of enabled modules; `base` applies to frontend and adminhtml.
 * - Theme files (`<theme>/<Vendor_Module>/layout`) when Vendor_Module is enabled. Which theme a store
 *   uses is configuration in the database, so every theme counts; the theme is named in the evidence.
 * - `<update handle="x"/>` in handle h puts x's blocks on h too, so they also reach `ep:layout:<area>:h`.
 * - The object manager creates the class: a di.xml preference for it in the area, then virtual
 *   types, give the class that actually runs.
 *
 * Strength is inferred: layout instructions that remove or move blocks are not evaluated, and the
 * page a handle belongs to is a naming convention.
 *
 * Changed layout and template files reach pages through the graph (the tracer starts from
 * `file:<path>`):
 *
 *   ep:layout:<area>:<handle> → layout:<area>:<handle>     one entry point per handle with a layout file
 *   layout:<area>:h → layout:<area>:x                      layout_update: h includes x
 *   layout:<area>:<handle> → file:<layout file>             layout_file: the page loads the file
 *   file:<layout file> → file:<template>                    template: a block of the file renders it
 *   file:<layout file> → file:<ui_component file>           ui_component: `<uiComponent name="x"/>`
 *                                                          loads every `ui_component/x.xml` of the
 *                                                          area (modules: base and the area; themes
 *                                                          of the area, inferred), merged by name
 *   file:<ui_component file> → Class                        ui_data_provider: the component's
 *                                                          `<dataProvider class>`; the tracer lets
 *                                                          every member of the class reach it, as
 *                                                          for creates_block
 *
 *   file:<layout file> → Class::$_template                  block_template: a block that sets no
 *                                                          template renders its class's `$_template`
 *                                                          (TemplateDerivation links that to the file)
 *
 *   file:<template> → Class                                 creates_block: the template's PHP calls
 *                                                          `createBlock(Class::class)`; the tracer
 *                                                          lets every member of the class reach it
 *   file:<template> → file:<template>                       template: `->setTemplate('…')` chained on
 *                                                          that createBlock() call
 *
 * Templates resolve through TemplateResolver (module file proven, theme override inferred).
 */
final class LayoutDerivation
{
    private const array AREAS = ['frontend', 'adminhtml'];

    /** @var list<EntryPoint> */
    public array $entryPoints = [];

    /** @var list<DerivedEdge> */
    public array $edges = [];

    /** @var array<string, DerivedEdge> source, target, kind and area → edge */
    private array $edgeIndex = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
        private readonly DiDerivation $di,
        private readonly TemplateResolver $templateFiles,
        private readonly TemplateDerivation $phpTemplates,
    ) {}

    public function derive(): void
    {
        $blocks = [];
        $includedBy = [];
        $templates = [];
        $templated = [];
        $components = [];
        foreach ($this->view->configFacts(['layout_block', 'layout_update', 'layout_template', 'layout_ui_component']) as ['path' => $path, 'fact' => $fact]) {
            $source = $this->source($path, $fact->area);
            if (null === $source) {
                continue;
            }
            $handle = LayoutXmlExtractor::handleOf($path);
            foreach ($source['areas'] as $area) {
                if ('layout_update' === $fact->type) {
                    $includedBy[$area][strtolower($fact->value)][$handle] = true;
                    $this->edge(SymbolId::layoutHandle($area, $handle), SymbolId::layoutHandle($area, $fact->value), 'layout_update', Strength::Proven, \sprintf('handle %s includes %s', $handle, $fact->value), $area, $path, $fact->line);
                } elseif ('layout_ui_component' === $fact->type) {
                    $components[] = ['area' => $area, 'path' => $path, 'fact' => $fact];
                } elseif ('layout_template' === $fact->type) {
                    $templates[] = ['area' => $area, 'path' => $path, 'fact' => $fact];
                    $templated[$path . "\0" . $fact->name] = true;
                } else {
                    $blocks[] = ['area' => $area, 'handle' => $handle, 'path' => $path, 'fact' => $fact, 'origin' => $source['origin'], 'module' => $source['module']];
                }
            }
        }
        $this->pages();
        $this->templates($templates);
        $this->templateBlocks();
        $this->uiComponents($components);

        // One entry point per (page, class): the first declaration is the evidence, the others are named.
        $found = [];
        foreach ($blocks as $block) {
            $fact = $block['fact'];
            [$class, $created] = $this->di->createdClass($fact->value, $block['area']);
            $target = SymbolId::classLike($class);
            if ('argument' !== $fact->string('element') && !isset($templated[$block['path'] . "\0" . $fact->name]) && $this->phpTemplates->hasDefaultTemplate($target->key)) {
                // The block renders the template its class declares.
                $this->edge(SymbolId::file($block['path']), SymbolId::property($class, '_template'), 'block_template', Strength::Inferred, \sprintf('%s "%s" of class %s sets no template: its class\'s $_template applies', $fact->string('element', 'block'), $fact->name, $class), $block['area'], $block['path'], $fact->line);
            }
            foreach (self::handlesIncluding($block['handle'], $includedBy[$block['area']] ?? []) as $handle => $through) {
                $key = 'ep:layout:' . $block['area'] . ':' . $handle . "\0" . $target->key;
                if (isset($found[$key])) {
                    $found[$key]['also'][$block['origin']] = true;
                    continue;
                }
                $found[$key] = ['block' => $block, 'handle' => $handle, 'through' => $through, 'target' => $target, 'created' => $created, 'also' => []];
            }
        }
        foreach ($found as $entry) {
            $block = $entry['block'];
            $fact = $block['fact'];
            $what = match ($fact->string('element')) {
                'argument' => \sprintf('object argument "%s" of block "%s"', $fact->string('argument'), $fact->name),
                'referenceBlock' => \sprintf('referenceBlock "%s" class', $fact->name),
                default => \sprintf('block "%s"', $fact->name),
            };
            unset($entry['also'][$block['origin']]);
            $also = array_keys($entry['also']);
            sort($also, \SORT_STRING);
            $via = \sprintf('%s %s in %s', $block['origin'], $what, $block['handle'])
                . (null === $entry['through'] ? '' : \sprintf(' (handle %s includes %s)', $entry['handle'], $entry['through']))
                . (null === $entry['created'] ? '' : '; ' . $entry['created'])
                . ([] === $also ? '' : '; also declared by ' . implode(', ', $also));
            $this->entryPoints[] = new EntryPoint('ep:layout:' . $block['area'] . ':' . $entry['handle'], 'layout', $block['area'], $entry['target'], Strength::Inferred, $via, $block['module'], new SourceLocation($this->view->commit, $block['path'], $fact->line));
        }
        usort($this->entryPoints, static fn(EntryPoint $a, EntryPoint $b): int => [$a->id, $a->target->key] <=> [$b->id, $b->target->key]);
        $this->edges = array_values($this->edgeIndex);
    }

    /**
     * One entry point per handle of an area that has a layout file, and an edge from the handle to
     * each of its files.
     */
    private function pages(): void
    {
        $pages = [];
        foreach ($this->view->paths() as $path) {
            $fileArea = LayoutXmlExtractor::layoutArea($path);
            $source = null === $fileArea ? null : $this->source($path, $fileArea);
            if (null === $source) {
                continue;
            }
            $handle = LayoutXmlExtractor::handleOf($path);
            foreach ($source['areas'] as $area) {
                $this->edge(SymbolId::layoutHandle($area, $handle), SymbolId::file($path), 'layout_file', $source['theme'] ? Strength::Inferred : Strength::Proven, \sprintf('%s layout file of handle %s', $source['origin'], $handle), $area, $path, 1);
                $page = $pages[$area][strtolower($handle)] ?? null;
                // The page is named after the first module in load order that declares the handle
                // (the module the page comes from, not one customising it), a theme's file last.
                $rank = [$source['theme'] ? 1 : 0, $this->modules->module($source['module'])->sequence ?? \PHP_INT_MAX];
                if (null === $page || $rank < $page['rank']) {
                    $pages[$area][strtolower($handle)] = ['handle' => $handle, 'path' => $path, 'module' => $source['module'], 'rank' => $rank];
                }
            }
        }
        foreach ($pages as $area => $handles) {
            foreach ($handles as $page) {
                $this->entryPoints[] = new EntryPoint('ep:layout:' . $area . ':' . $page['handle'], 'layout', $area, SymbolId::layoutHandle($area, $page['handle']), Strength::Inferred, \sprintf('pages with layout handle %s', $page['handle']), $page['module'], new SourceLocation($this->view->commit, $page['path'], 1));
            }
        }
    }

    /**
     * Edges from a layout file to the template files its blocks render.
     *
     * @param list<array{area: string, path: string, fact: \QaImpact\Index\Extraction\ConfigFact}> $templates
     */
    private function templates(array $templates): void
    {
        foreach ($templates as ['area' => $area, 'path' => $path, 'fact' => $fact]) {
            $id = TemplateResolver::templateId($fact->value, $fact->string('class'));
            if (null === $id) {
                continue;
            }
            $what = 'argument' === $fact->string('element')
                ? \sprintf('template argument of block "%s"', $fact->name)
                : \sprintf('%s "%s" template', $fact->string('element', 'block'), $fact->name);
            foreach ($this->templateFiles->files($id[0], $id[1], [$area]) as $file) {
                $via = \sprintf('%s %s::%s', $what, $id[0], $id[1]) . (null === $file['theme'] ? '' : \sprintf('; theme %s overrides it', $file['theme']));
                $this->edge(SymbolId::file($path), SymbolId::file($file['path']), 'template', null === $file['theme'] ? Strength::Proven : Strength::Inferred, $via, $area, $path, $fact->line);
            }
        }
    }

    /**
     * Edges from a layout file to the UI component files its `<uiComponent name>` loads.
     *
     * @param list<array{area: string, path: string, fact: \QaImpact\Index\Extraction\ConfigFact}> $components
     */
    private function uiComponents(array $components): void
    {
        $this->dataProviders();
        if ([] === $components) {
            return;
        }
        $files = [];
        foreach ($this->view->paths() as $path) {
            if (1 === preg_match('#(?:^|/)view/(frontend|adminhtml|base)/ui_component/([^/]+)\.xml$#', $path, $m)) {
                $owner = $this->modules->ownerOf($path);
                if (null !== $owner && 'module' === $owner->type && $owner->isActive()) {
                    foreach ('base' === $m[1] ? self::AREAS : [$m[1]] as $area) {
                        $files[$area][strtolower($m[2])][] = ['path' => $path, 'theme' => null];
                    }
                }
            } elseif (1 === preg_match('#(?:^|/)([A-Z][A-Za-z0-9]*_[A-Za-z0-9]+)/ui_component/([^/]+)\.xml$#', $path, $m)) {
                $owner = $this->modules->ownerOf($path);
                if (null !== $owner && 'theme' === $owner->type && $owner->isActive() && $this->modules->isEnabled($m[1])) {
                    $files[explode('/', $owner->name)[0]][strtolower($m[2])][] = ['path' => $path, 'theme' => $owner->name];
                }
            }
        }
        foreach ($components as ['area' => $area, 'path' => $path, 'fact' => $fact]) {
            foreach ($files[$area][strtolower($fact->value)] ?? [] as $file) {
                $via = \sprintf('uiComponent "%s"', $fact->value) . (null === $file['theme'] ? '' : \sprintf('; theme %s extends it', $file['theme']));
                $this->edge(SymbolId::file($path), SymbolId::file($file['path']), 'ui_component', null === $file['theme'] ? Strength::Proven : Strength::Inferred, $via, $area, $path, $fact->line);
            }
        }
    }

    /**
     * Edges from a UI component file to the data provider class it names (`ui_data_provider` facts),
     * in each area the file applies to: the object manager creates the class, after a di.xml
     * preference or virtual type of that area.
     */
    private function dataProviders(): void
    {
        foreach ($this->view->configFacts(['ui_data_provider']) as ['path' => $path, 'fact' => $fact]) {
            $owner = $this->modules->ownerOf($path);
            if (null === $owner || !$owner->isActive()) {
                continue;
            }
            if ('module' === $owner->type) {
                $areas = 'base' === $fact->area ? self::AREAS : array_intersect([$fact->area], self::AREAS);
            } elseif ('theme' === $owner->type && null !== ($module = UiComponentXmlExtractor::themeModuleOf($path)) && $this->modules->isEnabled($module)) {
                $areas = array_intersect([explode('/', $owner->name)[0]], self::AREAS);
            } else {
                continue;
            }
            foreach ($areas as $area) {
                [$class, $created] = $this->di->createdClass($fact->value, $area);
                $via = \sprintf('UI component %s: dataProvider class %s', basename($path, '.xml'), $fact->value) . (null === $created ? '' : '; ' . $created);
                $this->edge(SymbolId::file($path), SymbolId::classLike($class), 'ui_data_provider', 'module' === $owner->type ? Strength::Proven : Strength::Inferred, $via, $area, $path, $fact->line);
            }
        }
    }

    /**
     * Edges from a template to the blocks its PHP creates (`phtml_block` facts), and to the template
     * set on such a block in the same expression.
     */
    private function templateBlocks(): void
    {
        foreach ($this->view->configFacts(['phtml_block']) as ['path' => $path, 'fact' => $fact]) {
            $area = $this->templateFiles->areaOf($path);
            if (null === $area) {
                continue;
            }
            foreach ('*' === $area ? self::AREAS : [$area] as $blockArea) {
                [$class, $created] = $this->di->createdClass($fact->subject, $blockArea);
                $via = \sprintf('the template creates a %s block', $fact->subject) . (null === $created ? '' : '; ' . $created);
                $this->edge(SymbolId::file($path), SymbolId::classLike($class), 'creates_block', Strength::Inferred, $via, $area, $path, $fact->line);
                $id = '' === $fact->value ? null : TemplateResolver::templateId($fact->value, $class);
                if (null === $id) {
                    continue;
                }
                foreach ($this->templateFiles->files($id[0], $id[1], [$blockArea]) as $file) {
                    $this->edge(SymbolId::file($path), SymbolId::file($file['path']), 'template', null === $file['theme'] ? Strength::Proven : Strength::Inferred, \sprintf('the template creates a %s block with template %s::%s', $fact->subject, $id[0], $id[1]) . (null === $file['theme'] ? '' : \sprintf('; theme %s overrides it', $file['theme'])), $area, $path, $fact->line);
                }
            }
        }
    }

    /**
     * Areas whose pages load a layout file; empty when Magento would not load it.
     *
     * @return list<string>
     */
    public function areasOf(string $path): array
    {
        $area = LayoutXmlExtractor::layoutArea($path);

        return null === $area ? [] : ($this->source($path, $area)['areas'] ?? []);
    }

    /** First declaration wins: the same relationship declared again adds nothing. */
    private function edge(SymbolId $source, SymbolId $target, string $kind, Strength $strength, string $via, string $area, string $path, int $line): void
    {
        $this->edgeIndex[$source->key . "\0" . $target->key . "\0" . $kind . "\0" . $area] ??= new DerivedEdge($source, $target, $kind, $strength, $via, $area, $path, $line);
    }

    /**
     * Where a layout file applies, or null when Magento would not load it.
     *
     * @return array{areas: list<string>, origin: string, module: string, theme: bool}|null
     */
    private function source(string $path, string $area): ?array
    {
        $owner = $this->modules->ownerOf($path);
        if (null === $owner || !$owner->isActive()) {
            return null;
        }
        if (LayoutXmlExtractor::THEME_AREA === $area) {
            $module = LayoutXmlExtractor::themeModuleOf($path);
            $themeArea = explode('/', $owner->name)[0];
            if ('theme' !== $owner->type || null === $module || !$this->modules->isEnabled($module) || !\in_array($themeArea, self::AREAS, true)) {
                return null;
            }

            return ['areas' => [$themeArea], 'origin' => 'theme ' . $owner->name, 'module' => $module, 'theme' => true];
        }
        if ('module' !== $owner->type) {
            return null;
        }

        return ['areas' => 'base' === $area ? self::AREAS : (\in_array($area, self::AREAS, true) ? [$area] : []), 'origin' => 'module ' . $owner->name, 'module' => $owner->name, 'theme' => false];
    }

    /**
     * The handle itself (null) and every handle that includes it, directly or through others
     * (the handle it includes on the way).
     *
     * @param array<string, array<string, true>> $includedBy lowercase handle → handles that include it
     *
     * @return array<string, ?string> handle → included handle on the path (null for the handle itself)
     */
    private static function handlesIncluding(string $handle, array $includedBy): array
    {
        $found = [$handle => null];
        $queue = [$handle];
        for ($i = 0; $i < \count($queue); ++$i) {
            foreach (array_keys($includedBy[strtolower($queue[$i])] ?? []) as $including) {
                $including = (string) $including;
                if (!\array_key_exists($including, $found)) {
                    $found[$including] = $queue[$i];
                    $queue[] = $including;
                }
            }
        }
        ksort($found, \SORT_STRING);

        return $found;
    }
}
