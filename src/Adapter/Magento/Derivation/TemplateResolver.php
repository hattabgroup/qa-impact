<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\Component;
use QaImpact\Index\SnapshotView;

/**
 * Where a template ("Vendor_Module::path.phtml") lives in a snapshot: the enabled module's
 * `view/<area>/templates/path.phtml` or `view/base/templates/path.phtml`, and in every theme of
 * the area `<theme>/Vendor_Module/templates/path.phtml`, which overrides it when the theme is in use.
 */
final class TemplateResolver
{
    public const array AREAS = ['frontend', 'adminhtml'];

    /** @var array<string, true> */
    private array $files = [];

    /** @var array<string, list<Component>> area → themes */
    private array $themes = [];

    public function __construct(SnapshotView $view, private readonly ModuleMap $modules)
    {
        foreach ($view->paths() as $path) {
            if (str_ends_with($path, '.phtml')) {
                $this->files[$path] = true;
            }
        }
        foreach ($modules->components as $component) {
            if ('theme' === $component->type && '' !== $component->root && $component->isActive()) {
                $this->themes[explode('/', $component->name)[0]][] = $component;
            }
        }
    }

    /**
     * [Vendor_Module, path] of a template as code or layout writes it, or null when it cannot be
     * resolved. A template without "Module::" belongs to the module of the block's class.
     *
     * @return array{string, string}|null
     */
    public static function templateId(string $template, string $blockClass): ?array
    {
        if (1 === preg_match('/^([A-Za-z0-9]+_[A-Za-z0-9]+)::([^:]+)$/', $template, $m)) {
            [$module, $relative] = [$m[1], $m[2]];
        } elseif (!str_contains($template, '::') && 1 === preg_match('/^\\\\?([A-Za-z0-9]+)\\\\([A-Za-z0-9]+)\\\\/', $blockClass, $m)) {
            [$module, $relative] = [$m[1] . '_' . $m[2], $template];
        } else {
            return null;
        }
        $relative = ltrim($relative, '/');
        if ('' === $relative || \in_array('..', explode('/', $relative), true)) {
            return null;
        }

        return [$module, $relative];
    }

    /**
     * The area a template file renders in: "frontend" or "adminhtml", "*" for a module's
     * `view/base/templates`, null when the file is not a template of an active component.
     */
    public function areaOf(string $path): ?string
    {
        $owner = $this->modules->ownerOf($path);
        if (null === $owner || !$owner->isActive() || '' === $owner->root || !str_starts_with($path, $owner->root . '/')) {
            return null;
        }
        $relative = substr($path, \strlen($owner->root) + 1);
        if ('theme' === $owner->type) {
            $area = explode('/', $owner->name)[0];

            return \in_array($area, self::AREAS, true) && 1 === preg_match('#^[A-Za-z0-9]+_[A-Za-z0-9]+/templates/#', $relative) ? $area : null;
        }
        if ('module' === $owner->type && 1 === preg_match('#^view/(frontend|adminhtml|base)/templates/#', $relative, $m)) {
            return 'base' === $m[1] ? '*' : $m[1];
        }

        return null;
    }

    /**
     * Template files for the given areas. A module file under `view/base` has area "*".
     *
     * @param list<string> $areas
     *
     * @return list<array{path: string, area: string, theme: ?string}>
     */
    public function files(string $module, string $relative, array $areas): array
    {
        $found = [];
        $owner = $this->modules->module($module);
        if (null !== $owner && $this->modules->isEnabled($module)) {
            foreach ([...$areas, 'base'] as $directory) {
                $path = $owner->root . '/view/' . $directory . '/templates/' . $relative;
                if (isset($this->files[$path])) {
                    $found[] = ['path' => $path, 'area' => 'base' === $directory ? '*' : $directory, 'theme' => null];
                }
            }
        }
        foreach ($areas as $area) {
            foreach ($this->themes[$area] ?? [] as $theme) {
                $path = $theme->root . '/' . $module . '/templates/' . $relative;
                if (isset($this->files[$path])) {
                    $found[] = ['path' => $path, 'area' => $area, 'theme' => $theme->name];
                }
            }
        }

        return $found;
    }
}
