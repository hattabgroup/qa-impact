<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\ComponentMap;

/**
 * Magento's view of the discovered components: modules by name, whether a module is enabled, and
 * where its configuration files apply. Which component owns a path is the generic ComponentMap.
 */
final class ModuleMap
{
    /** @var list<Component> */
    public readonly array $components;

    private readonly ComponentMap $map;

    /** @var array<string, Component> module name → module */
    private array $modules = [];

    /**
     * @param list<Component> $components
     */
    public function __construct(array $components)
    {
        $this->components = $components;
        $this->map = new ComponentMap($components);
        foreach ($components as $component) {
            if ('module' === $component->type) {
                $this->modules[$component->name] ??= $component;
            }
        }
    }

    public function ownerOf(string $path): ?Component
    {
        return $this->map->ownerOf($path);
    }

    public function module(string $name): ?Component
    {
        return $this->modules[$name] ?? null;
    }

    public function isEnabled(string $module): bool
    {
        $component = $this->modules[$module] ?? null;

        return null !== $component && '' !== $component->root && $component->isActive();
    }

    /**
     * Where an enabled module's configuration file applies: [module, area, merge order], or null when
     * the file is not `<module root>/etc/<file>` or `<module root>/etc/<area>/<file>` of an enabled
     * module. app/etc/di.xml (the primary configuration) is loaded before every module.
     *
     * @return array{module: string, area: string, order: int}|null
     */
    public function configFile(string $path, string $fileName, bool $areaScoped = true): ?array
    {
        if ('di.xml' === $fileName && 'app/etc/di.xml' === $path) {
            return ['module' => 'app/etc', 'area' => Area::GLOBAL, 'order' => -1];
        }
        $owner = $this->ownerOf($path);
        if (null === $owner || 'module' !== $owner->type || !$owner->isActive()) {
            return null;
        }
        $relative = substr($path, \strlen($owner->root) + 1);
        $area = Area::ofConfigFile($relative, $fileName, $areaScoped);
        if (null === $area || ($relative !== 'etc/' . $fileName && $relative !== 'etc/' . $area . '/' . $fileName)) {
            return null;
        }

        return ['module' => $owner->name, 'area' => $area, 'order' => $owner->sequence];
    }

    /** Magento's convention: Vendor_Module → Vendor\Module */
    public static function namespaceOf(string $module): string
    {
        return str_replace('_', '\\', $module);
    }
}
