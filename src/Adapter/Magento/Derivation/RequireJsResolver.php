<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\Component;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;

/**
 * Where a RequireJS module id ("Vendor_Module/js/menu", an alias such as "acmeMenu", "js/theme")
 * lives in a snapshot, as Magento's static file fallback finds it:
 *
 *   Vendor_Module/x   the enabled module's `view/<area>/web/x.js` or `view/base/web/x.js`, and in
 *                     every theme of the area `<theme>/Vendor_Module/web/x.js`, which overrides it
 *   x                 every theme's `web/x.js`, then `lib/web/x.js`
 *
 * Before that, the `map` aliases and `paths` of every requirejs-config.js of the area apply (the
 * files of every module and theme of the area are merged, as Magento merges them into one
 * requirejs-config.js). Knockout template ids ("Vendor_Module/path") are files under `web/template/`.
 * Only files in the snapshot are returned.
 */
final class RequireJsResolver
{
    public const array AREAS = ['frontend', 'adminhtml'];

    /** @var array<string, true> js, html, css and less files of the snapshot */
    private array $files = [];

    /** @var array<string, list<Component>> area → themes */
    private array $themes = [];

    /** @var array<string, array<string, array{string, string}>> area → alias → [module id, how] */
    private array $maps = [];

    /** @var array<string, array<string, array{string, string}>> area → id prefix → [path, how] */
    private array $paths = [];

    /** @var array<string, list<string>> path of a requirejs-config.js → its areas */
    public array $configFiles = [];

    public function __construct(SnapshotView $view, private readonly ModuleMap $modules)
    {
        foreach ($view->paths() as $path) {
            if (1 === preg_match('/\.(js|html|css|less)$/', $path)) {
                $this->files[$path] = true;
            }
        }
        foreach ($modules->components as $component) {
            if ('theme' === $component->type && '' !== $component->root && $component->isActive()) {
                $this->themes[explode('/', $component->name)[0]][] = $component;
            }
        }
        foreach ($this->files as $path => $_) {
            $path = (string) $path;
            if (str_ends_with($path, '/requirejs-config.js')) {
                $areas = $this->configAreas($path);
                if ([] !== $areas) {
                    $this->configFiles[$path] = $areas;
                }
            }
        }
        foreach ($view->configFacts(['requirejs_map', 'requirejs_path']) as ['path' => $path, 'fact' => $fact]) {
            foreach ($this->configFiles[$path] ?? [] as $area) {
                $how = \sprintf('%s %s → %s (%s:%d)', 'requirejs_map' === $fact->type ? 'map' : 'paths', $fact->name, $fact->value, $path, $fact->line);
                if ('requirejs_map' === $fact->type) {
                    $this->maps[$area][$fact->name] ??= [$fact->value, $how];
                } else {
                    $this->paths[$area][$fact->name] ??= [$fact->value, $how];
                }
            }
        }
    }

    /**
     * Facts of the given types from the requirejs-config.js files of an area, with their file.
     *
     * @param list<array{path: string, fact: ConfigFact}> $facts
     *
     * @return list<array{path: string, fact: ConfigFact, area: string}>
     */
    public function perArea(array $facts): array
    {
        $found = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            foreach ($this->configFiles[$path] ?? [] as $area) {
                $found[] = ['path' => $path, 'fact' => $fact, 'area' => $area];
            }
        }

        return $found;
    }

    /**
     * Files of a script id in an area.
     *
     * @param string|null $from id of the script that requires it, for "./x" and "../x"
     *
     * @return list<array{path: string, theme: ?string, how: list<string>}>
     */
    public function scripts(string $area, string $id, ?string $from = null): array
    {
        $how = [];
        if (str_contains($id, '!')) {
            [$plugin, $resource] = explode('!', $id, 2);
            if ('text' !== $plugin || '' === $resource) {
                return [];
            }
            [$id, $extension] = [$resource, ''];
        } else {
            $extension = '.js';
        }
        if (null !== $from && (str_starts_with($id, './') || str_starts_with($id, '../'))) {
            $id = self::relative($from, $id);
            if (null === $id) {
                return [];
            }
        }
        $id = $this->apply($this->maps[$area] ?? [], $id, $how);
        $id = $this->apply($this->paths[$area] ?? [], $id, $how);
        if (str_contains($id, '://') || str_starts_with($id, '/')) {
            return [];
        }

        return array_map(static fn(array $file): array => [...$file, 'how' => $how], $this->locate($area, $id . $extension));
    }

    /**
     * Files of a Knockout template id ("Vendor_Module/path" → `web/template/path.html`).
     *
     * @return list<array{path: string, theme: ?string, how: list<string>}>
     */
    public function koTemplates(string $area, string $id): array
    {
        if (1 !== preg_match('#^([A-Za-z0-9]+_[A-Za-z0-9]+)/(.+?)(\.html)?$#', $id, $m)) {
            return [];
        }

        return array_map(static fn(array $file): array => [...$file, 'how' => []], $this->locate($area, $m[1] . '/template/' . $m[2] . '.html'));
    }

    /**
     * Files of a `<head>` asset src ("Vendor_Module::css/x.css", "css/styles-m.css", "js/x.js"). A css
     * file Magento compiles from LESS resolves to the `.less` source too.
     *
     * @return list<array{path: string, theme: ?string, how: list<string>}>
     */
    public function asset(string $area, string $src): array
    {
        $id = str_replace('::', '/', $src);
        $found = $this->locate($area, $id);
        if (str_ends_with($id, '.css')) {
            $found = [...$found, ...$this->locate($area, substr($id, 0, -4) . '.less')];
        }

        return array_map(static fn(array $file): array => [...$file, 'how' => []], $found);
    }

    /**
     * The id a script file is known by in RequireJS, or null.
     */
    public function idOf(string $path): ?string
    {
        $owner = $this->modules->ownerOf($path);
        if (null === $owner || '' === $owner->root || !str_starts_with($path, $owner->root . '/')) {
            return null;
        }
        $relative = (string) preg_replace('/\.js$/', '', substr($path, \strlen($owner->root) + 1));
        if ('module' === $owner->type && 1 === preg_match('#^view/(?:frontend|adminhtml|base)/web/(.+)$#', $relative, $m)) {
            return $owner->name . '/' . $m[1];
        }
        if ('theme' === $owner->type && 1 === preg_match('#^(?:([A-Za-z0-9]+_[A-Za-z0-9]+)/)?web/(.+)$#', $relative, $m)) {
            return ('' === $m[1] ? '' : $m[1] . '/') . $m[2];
        }

        return null;
    }

    /**
     * Areas a script, template or style file of an active module or theme serves: a module's
     * `view/<area>/` (base: both), a theme's area; empty for any other file.
     *
     * @return list<string>
     */
    public function areasOf(string $path): array
    {
        $owner = $this->modules->ownerOf($path);
        if (null === $owner || !$owner->isActive() || '' === $owner->root || !str_starts_with($path, $owner->root . '/')) {
            return [];
        }
        $relative = substr($path, \strlen($owner->root) + 1);
        if ('module' === $owner->type && 1 === preg_match('#^view/(frontend|adminhtml|base)/#', $relative, $m)) {
            return 'base' === $m[1] ? self::AREAS : [$m[1]];
        }
        if ('theme' === $owner->type) {
            $area = explode('/', $owner->name)[0];
            if (!\in_array($area, self::AREAS, true)) {
                return [];
            }
            if (1 === preg_match('#^([A-Za-z0-9]+_[A-Za-z0-9]+)/#', $relative, $m) && !$this->modules->isEnabled($m[1])) {
                return [];
            }

            return [$area];
        }

        return [];
    }

    /**
     * @return list<Component>
     */
    public function themes(string $area): array
    {
        return $this->themes[$area] ?? [];
    }

    /**
     * @return list<string> js, html, css and less files of the snapshot
     */
    public function files(): array
    {
        return array_map('strval', array_keys($this->files));
    }

    /**
     * Areas a requirejs-config.js applies to: a module's `view/<area>/requirejs-config.js`, a theme's
     * `requirejs-config.js` or `<Vendor_Module>/requirejs-config.js`.
     *
     * @return list<string>
     */
    private function configAreas(string $path): array
    {
        $owner = $this->modules->ownerOf($path);
        if (null === $owner || '' === $owner->root || !str_starts_with($path, $owner->root . '/')) {
            return [];
        }
        $relative = substr($path, \strlen($owner->root) + 1);
        if ('module' === $owner->type && 1 !== preg_match('#^view/(frontend|adminhtml|base)/requirejs-config\.js$#', $relative)) {
            return [];
        }
        if ('theme' === $owner->type && 1 !== preg_match('#^(?:[A-Za-z0-9]+_[A-Za-z0-9]+/)?requirejs-config\.js$#', $relative)) {
            return [];
        }

        return $this->areasOf($path);
    }

    /**
     * Applies the longest matching prefix ("a/b" matches "a/b" and "a/b/c") of a map or paths table.
     *
     * @param array<string, array{string, string}> $table
     * @param list<string>                         $how
     */
    private function apply(array $table, string $id, array &$how): string
    {
        $best = null;
        foreach ($table as $prefix => [$replacement, $why]) {
            $prefix = (string) $prefix;
            if (($id === $prefix || str_starts_with($id, $prefix . '/')) && (null === $best || \strlen($prefix) > \strlen($best[0]))) {
                $best = [$prefix, $replacement, $why];
            }
        }
        if (null === $best) {
            return $id;
        }
        $how[] = $best[2];

        return $best[1] . substr($id, \strlen($best[0]));
    }

    /**
     * @return list<array{path: string, theme: ?string}>
     */
    private function locate(string $area, string $id): array
    {
        $found = [];
        if (1 === preg_match('#^([A-Za-z0-9]+_[A-Za-z0-9]+)/(.+)$#', $id, $m)) {
            [$module, $relative] = [$m[1], $m[2]];
            $owner = $this->modules->module($module);
            if (null !== $owner && $this->modules->isEnabled($module)) {
                foreach ([$area, 'base'] as $directory) {
                    $path = $owner->root . '/view/' . $directory . '/web/' . $relative;
                    if (isset($this->files[$path])) {
                        $found[] = ['path' => $path, 'theme' => null];
                    }
                }
            }
            foreach ($this->themes[$area] ?? [] as $theme) {
                $path = $theme->root . '/' . $module . '/web/' . $relative;
                if (isset($this->files[$path])) {
                    $found[] = ['path' => $path, 'theme' => $theme->name];
                }
            }

            return $found;
        }
        foreach ($this->themes[$area] ?? [] as $theme) {
            $path = $theme->root . '/web/' . $id;
            if (isset($this->files[$path])) {
                $found[] = ['path' => $path, 'theme' => $theme->name];
            }
        }
        if (isset($this->files['lib/web/' . $id])) {
            $found[] = ['path' => 'lib/web/' . $id, 'theme' => null];
        }

        return $found;
    }

    /** "Vendor_Module/js/a" + "./b" → "Vendor_Module/js/b"; null when it leaves the root. */
    private static function relative(string $from, string $id): ?string
    {
        $parts = explode('/', $from);
        array_pop($parts);
        foreach (explode('/', $id) as $part) {
            if ('..' === $part) {
                if ([] === $parts) {
                    return null;
                }
                array_pop($parts);
            } elseif ('.' !== $part && '' !== $part) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
