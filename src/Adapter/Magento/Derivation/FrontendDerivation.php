<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Scripts, Knockout templates and styles, linked to the templates and layout files that load
 * them, so a changed front-end file reaches pages through the graph (file nodes, "loads" direction):
 *
 *   file:<template or layout> → file:<script>     js_component   x-magento-init, data-mage-init,
 *                                                                 require([...]), jsLayout component
 *   file:<script> → file:<mixin>                   requirejs_mixin  config.mixins of a requirejs-config.js
 *   file:<script> → file:<script>                  js_dependency  define([...]) / require([...]) of a
 *                                                                 project script
 *   file:<layout or script> → file:<.html>         ko_template    jsLayout or script `template`
 *   Class → file:<script or .html>                 js_component / ko_template  a project class names
 *                                                                 it in PHP (a block's jsLayout); the
 *                                                                 pages that create the class load it
 *   file:<layout> → file:<css, less or js>         page_asset     `<head>` css, link, script
 *   layout:<area>:default → file:<requirejs-config.js>  requirejs_config  merged into the
 *                                                                 requirejs-config.js every page loads
 *   layout:<area>:default → file:<script>          requirejs_deps deps of a requirejs-config.js
 *   layout:<area>:default → file:<less or css>     theme_style    styles compiled into the theme's
 *                                                                 styles-m.css / styles-l.css
 *
 * Ids resolve through RequireJsResolver (map, paths, module files, theme overrides). Edges to a
 * theme override, and every edge built on aliases or conventions, are inferred. Email styles
 * (`_email*.less`, `email*.less`) are compiled into e-mails, not pages, and get no edge.
 */
final class FrontendDerivation
{
    /** @var list<DerivedEdge> */
    public array $edges = [];

    /** @var array<string, DerivedEdge> */
    private array $edgeIndex = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly RequireJsResolver $scripts,
        private readonly TemplateResolver $templates,
        private readonly LayoutDerivation $layout,
    ) {}

    public function derive(): void
    {
        $this->requireJsConfig();
        foreach ($this->view->configFacts(['js_component', 'ko_template', 'js_dependency', 'page_asset']) as ['path' => $path, 'fact' => $fact]) {
            [$areas, $from, $where] = match (true) {
                str_ends_with($path, '.phtml') => [$this->templateAreas($path), null, 'template'],
                str_ends_with($path, '.php') => ['' === $fact->subject ? [] : RequireJsResolver::AREAS, null, 'class'],
                str_ends_with($path, '.xml') => [$this->layout->areasOf($path), null, 'layout'],
                default => [$this->scripts->areasOf($path), $this->scripts->idOf($path), 'script'],
            };
            foreach ($areas as $area) {
                $files = match ($fact->type) {
                    'ko_template' => $this->scripts->koTemplates($area, $fact->value),
                    'page_asset' => $this->scripts->asset($area, $fact->value),
                    default => $this->scripts->scripts($area, $fact->value, $from),
                };
                $what = match (true) {
                    'class' === $where => \sprintf('class %s names %s %s', $fact->subject, 'ko_template' === $fact->type ? 'Knockout template' : 'component', $fact->value),
                    'page_asset' === $fact->type => \sprintf('<head> %s src %s', $fact->name, $fact->value),
                    'ko_template' === $fact->type => \sprintf('%s Knockout template %s', $where, $fact->value),
                    'js_dependency' === $fact->type => \sprintf('script requires %s', $fact->value),
                    'layout' === $where => \sprintf('jsLayout component %s', $fact->value),
                    default => \sprintf('%s %s %s', $where, '' === $fact->name || 'component' === $fact->name ? 'component' : $fact->name, $fact->value),
                };
                $source = 'class' === $where ? SymbolId::classLike($fact->subject) : SymbolId::file($path);
                foreach ($files as $file) {
                    $this->edge($source, SymbolId::file($file['path']), $fact->type, 'class' === $where ? Strength::Inferred : self::strength($file), self::via($what, $file), $area, $path, $fact->line);
                }
            }
        }
        $this->styles();
        $this->edges = array_values($this->edgeIndex);
    }

    private function requireJsConfig(): void
    {
        foreach ($this->scripts->configFiles as $path => $areas) {
            foreach ($areas as $area) {
                $this->edge(SymbolId::layoutHandle($area, 'default'), SymbolId::file($path), 'requirejs_config', Strength::Inferred, 'merged into the requirejs-config.js every page of the area loads', $area, $path, 1);
            }
        }
        foreach ($this->scripts->perArea($this->view->configFacts(['requirejs_mixin', 'requirejs_deps'])) as ['path' => $path, 'fact' => $fact, 'area' => $area]) {
            if ('requirejs_deps' === $fact->type) {
                foreach ($this->scripts->scripts($area, $fact->value) as $file) {
                    $this->edge(SymbolId::layoutHandle($area, 'default'), SymbolId::file($file['path']), 'requirejs_deps', Strength::Inferred, self::via(\sprintf('deps %s of %s: loaded on every page', $fact->value, $path), $file), $area, $path, $fact->line);
                }
                continue;
            }
            $mixins = $this->scripts->scripts($area, $fact->value);
            foreach ($this->scripts->scripts($area, $fact->subject) as $target) {
                foreach ($mixins as $mixin) {
                    $how = [...$target['how'], ...$mixin['how']];
                    $via = \sprintf('%s is a mixin of %s (%s:%d)', $fact->value, $fact->subject, $path, $fact->line)
                        . (null === $mixin['theme'] ? '' : \sprintf('; theme %s file', $mixin['theme']))
                        . ([] === $how ? '' : '; ' . implode('; ', array_unique($how)));
                    $this->edge(SymbolId::file($target['path']), SymbolId::file($mixin['path']), 'requirejs_mixin', Strength::Inferred, $via, $area, $path, $fact->line);
                }
            }
        }
    }

    /**
     * Theme styles and module `web/css/source` styles are compiled into every theme's
     * styles-m.css / styles-l.css, which every page loads.
     */
    private function styles(): void
    {
        foreach ($this->scripts->files() as $path) {
            if (1 !== preg_match('/\.(less|css)$/', $path) || 1 === preg_match('#(^|/)_?email[^/]*$#', $path)) {
                continue;
            }
            foreach ($this->scripts->areasOf($path) as $area) {
                $via = $this->styleVia($path, $area);
                if (null !== $via) {
                    $this->edge(SymbolId::layoutHandle($area, 'default'), SymbolId::file($path), 'theme_style', Strength::Inferred, $via, $area, $path, 1);
                }
            }
        }
    }

    private function styleVia(string $path, string $area): ?string
    {
        foreach ($this->scripts->themes($area) as $theme) {
            if (str_starts_with($path, $theme->root . '/') && 1 === preg_match('#^(?:[A-Za-z0-9]+_[A-Za-z0-9]+/)?web/css/#', substr($path, \strlen($theme->root) + 1))) {
                return \sprintf('compiled into styles-m.css/styles-l.css of theme %s, which every page of the theme loads', $theme->name);
            }
        }
        if (1 === preg_match('#/view/(?:frontend|adminhtml|base)/web/css/source/#', $path)) {
            return \sprintf('module styles compiled into styles-m.css/styles-l.css of every %s theme, which every page loads', $area);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function templateAreas(string $path): array
    {
        $area = $this->templates->areaOf($path);

        return null === $area ? [] : ('*' === $area ? RequireJsResolver::AREAS : [$area]);
    }

    /**
     * @param array{path: string, theme: ?string, how: list<string>} $file
     */
    private static function strength(array $file): Strength
    {
        return null === $file['theme'] && [] === $file['how'] ? Strength::Proven : Strength::Inferred;
    }

    /**
     * @param array{path: string, theme: ?string, how: list<string>} $file
     */
    private static function via(string $what, array $file): string
    {
        return $what
            . (null === $file['theme'] ? '' : \sprintf('; theme %s overrides it', $file['theme']))
            . ([] === $file['how'] ? '' : '; ' . implode('; ', array_unique($file['how'])));
    }

    private function edge(SymbolId $source, SymbolId $target, string $kind, Strength $strength, string $via, string $area, string $path, int $line): void
    {
        if ($source->key === $target->key) {
            return;
        }
        $this->edgeIndex[$source->key . "\0" . $target->key . "\0" . $kind . "\0" . $area] ??= new DerivedEdge($source, $target, $kind, $strength, $via, $area, $path, $line);
    }
}
