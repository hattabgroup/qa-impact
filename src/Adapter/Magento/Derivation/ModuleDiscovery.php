<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Extractor\ModuleConfigExtractor;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;

/**
 * Finds components from their registration.php files and decides which modules are enabled and in
 * which order, from app/etc/config.php:
 *
 *  - listed with 1 → enabled, with 0 → disabled; the list order is the merge order;
 *  - registered but not listed → "unlisted": treated as enabled (Magento enables new modules on the
 *    next setup:upgrade), ordered after the listed ones by their module.xml sequence;
 *  - listed but never registered → "missing" (typically vendor/ not indexed);
 *  - no config.php at all → every registered module is enabled, ordered by module.xml sequence.
 *
 * registration.php files outside vendor count only where Magento loads them
 * (app/etc/registration_globlist.php).
 */
final class ModuleDiscovery
{
    private const array REGISTRATION_GLOBS = [
        'app/code/*/*/registration.php',
        'app/design/*/*/*/registration.php',
        'app/i18n/*/*/registration.php',
        'lib/internal/*/*/registration.php',
        'lib/internal/*/*/*/registration.php',
        'setup/src/*/*/registration.php',
    ];

    /** @var list<Issue> */
    public array $issues = [];

    public function discover(SnapshotView $view): ModuleMap
    {
        $this->issues = [];
        $registered = $this->registrations($view);
        [$configState, $listed] = $this->moduleList($view);
        $declarations = $this->declarations($view);

        $components = [];
        $modules = [];
        foreach ($registered as $key => $registration) {
            if ('module' === $registration['type']) {
                $modules[$registration['name']] = $registration;
            } else {
                $components[] = new Component($registration['name'], $registration['type'], $registration['root'], Component::REGISTERED, -1, $registration['path'], $registration['line']);
            }
        }

        $sequence = 0;
        foreach ($listed as $name => $entry) {
            $registration = $modules[$name] ?? null;
            if (null === $registration) {
                $components[] = new Component($name, 'module', '', Component::MISSING, $sequence++, '', 0);
                if ($entry['enabled']) {
                    $this->issues[] = new Issue('module_not_found', $name, \sprintf('%s is enabled in %s but no registration.php registers it (is vendor/ indexed?).', $name, ModuleConfigExtractor::PATH), ModuleConfigExtractor::PATH, $entry['line']);
                }
                continue;
            }
            $components[] = new Component($name, 'module', $registration['root'], $entry['enabled'] ? Component::ENABLED : Component::DISABLED, $sequence++, $registration['path'], $registration['line']);
            unset($modules[$name]);
        }

        // Modules config.php does not list (or every module when there is no usable config.php).
        foreach (self::sortBySequence(array_keys($modules), $declarations) as $name) {
            $registration = $modules[$name];
            $components[] = new Component($name, 'module', $registration['root'], 'ok' === $configState ? Component::UNLISTED : Component::ENABLED, $sequence++, $registration['path'], $registration['line']);
            if ('ok' === $configState) {
                $this->issues[] = new Issue('module_unlisted', $name, \sprintf('%s is registered but not listed in %s; treated as enabled (setup:upgrade enables new modules).', $name, ModuleConfigExtractor::PATH), $registration['path'], $registration['line']);
            }
        }

        if ('missing' === $configState) {
            $this->issues[] = new Issue('module_config_missing', ModuleConfigExtractor::PATH, \sprintf('%s is neither tracked nor present on disk: every registered module is treated as enabled, ordered by module.xml sequence.', ModuleConfigExtractor::PATH), '', 0);
        } elseif ('unreadable' === $configState) {
            $this->issues[] = new Issue('module_config_unreadable', ModuleConfigExtractor::PATH, \sprintf('%s has no readable `modules` list: every registered module is treated as enabled.', ModuleConfigExtractor::PATH), ModuleConfigExtractor::PATH, 1);
        }

        return new ModuleMap($components);
    }

    /**
     * @return array<string, array{name: string, type: string, root: string, path: string, line: int}> keyed by "type:name", first registration wins
     */
    private function registrations(SnapshotView $view): array
    {
        $registered = [];
        foreach ($view->configFacts(['registration']) as ['path' => $path, 'fact' => $fact]) {
            if (!self::loadedByMagento($path)) {
                continue;
            }
            $root = $fact->string('root', \dirname($path));
            $key = $fact->value . ':' . $fact->subject;
            if (isset($registered[$key])) {
                $this->issues[] = new Issue('duplicate_registration', $fact->subject, \sprintf('%s %s is registered again (first in %s); Magento refuses duplicate registrations.', $fact->value, $fact->subject, $registered[$key]['path']), $path, $fact->line);
                continue;
            }
            $registered[$key] = ['name' => $fact->subject, 'type' => $fact->value, 'root' => $root, 'path' => $path, 'line' => $fact->line];
        }

        return $registered;
    }

    /**
     * @return array{string, array<string, array{enabled: bool, line: int}>} state (ok|unreadable|missing) and the module list in order
     */
    private function moduleList(SnapshotView $view): array
    {
        $state = 'missing';
        $rows = [];
        foreach ($view->configFacts(['module_config', 'module_status']) as ['path' => $path, 'fact' => $fact]) {
            if (ModuleConfigExtractor::PATH !== $path) {
                continue;
            }
            if ('module_config' === $fact->type) {
                $state = $fact->value;
                continue;
            }
            $rows[] = [(int) ($fact->data['position'] ?? 0), $fact->subject, '1' === $fact->value, $fact->line];
        }
        usort($rows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $listed = [];
        foreach ($rows as [, $name, $enabled, $line]) {
            $listed[$name] ??= ['enabled' => $enabled, 'line' => $line];
        }

        return [$state, $listed];
    }

    /**
     * @return array<string, list<string>> module → modules it is sequenced after
     */
    private function declarations(SnapshotView $view): array
    {
        $sequence = [];
        foreach ($view->configFacts(['module_declaration']) as ['fact' => $fact]) {
            $after = $fact->data['sequence'] ?? [];
            $sequence[$fact->subject] ??= \is_array($after) ? array_values(array_map('strval', $after)) : [];
        }

        return $sequence;
    }

    /**
     * Dependencies first, alphabetical otherwise; a cycle is broken where it closes.
     *
     * @param list<string>                $names
     * @param array<string, list<string>> $sequence
     *
     * @return list<string>
     */
    public static function sortBySequence(array $names, array $sequence): array
    {
        sort($names, \SORT_STRING);
        $pending = array_fill_keys($names, true);
        $sorted = [];
        $visit = static function (string $name, array $stack) use (&$visit, &$pending, &$sorted, $sequence): void {
            if (!isset($pending[$name]) || isset($stack[$name])) {
                return;
            }
            $stack[$name] = true;
            $dependencies = $sequence[$name] ?? [];
            sort($dependencies, \SORT_STRING);
            foreach ($dependencies as $dependency) {
                $visit($dependency, $stack);
            }
            unset($pending[$name]);
            $sorted[] = $name;
        };
        foreach ($names as $name) {
            $visit($name, []);
        }

        return $sorted;
    }

    private static function loadedByMagento(string $path): bool
    {
        if (!str_starts_with($path, 'app/') && !str_starts_with($path, 'lib/') && !str_starts_with($path, 'setup/')) {
            return true; // Composer-installed packages (vendor/) register through their autoload "files"
        }
        foreach (self::REGISTRATION_GLOBS as $glob) {
            if (fnmatch($glob, $path, \FNM_PATHNAME)) {
                return true;
            }
        }

        return false;
    }
}
