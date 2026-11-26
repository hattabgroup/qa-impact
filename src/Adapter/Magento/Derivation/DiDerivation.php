<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * The effective dependency-injection configuration per area, from di.xml files of enabled modules
 * merged in module order (global first, then the area on top):
 *
 *   di_preference  Interface → Implementation           (class level)
 *   virtual_type   VirtualName → BaseType                (class level)
 *   plugin         Type → PluginClass                    (class level: the binding)
 *   plugin         Type::method() → Plugin::aroundMethod()  (method level: calling the method runs the plugin)
 *
 * Plugins merge attribute by attribute (a later `<plugin name="x" disabled="true"/>` keeps the type
 * declared earlier). Magento applies a type's plugins to its subtypes too, so a plugin declared on an
 * interface or parent class also gets inferred edges from subtypes that declare the method.
 */
final class DiDerivation
{
    private const int MAX_VIRTUAL_TYPE_HOPS = 10;

    /** @var list<DerivedEdge> */
    public array $edges = [];

    /** @var list<Issue> */
    public array $issues = [];

    /** @var array<string, array<string, Declaration>> area → lowercase virtual type name → declaration */
    private array $virtualTypes = [];

    /** @var array<string, array<string, Declaration>> area → lowercase type → effective preference */
    private array $preferences = [];

    private const int MAX_PARENT_HOPS = 10;

    /** @var array<string, list<array{key: string, display: string}>>|null parent key → direct subtypes */
    private ?array $children = null;

    /** @var array<string, string> class key → key of the class it extends */
    private array $parents = [];

    /** @var array<string, list<array{display: string, class: string, prefix: string, target: string}>> plugin class key → interception methods */
    private array $pluginMethods = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
    ) {}

    public function derive(): void
    {
        $declarations = Declaration::inMergeOrder($this->view->configFacts(['preference', 'virtual_type', 'plugin']), $this->modules, 'di.xml');
        $ofType = static fn(string $type): array => array_values(array_filter($declarations, static fn(Declaration $d): bool => $type === $d->fact->type));
        $last = static fn(?Declaration $previous, Declaration $d): Declaration => $d;

        // Preferences: the last declaration for an interface wins.
        $preferences = Declaration::effectivePerArea($ofType('preference'), static fn(Declaration $d): string => strtolower($d->fact->subject), $last, Area::AREAS);
        $this->preferences = $preferences;
        foreach (AreaCompressor::rows($preferences, self::declarationId(...)) as ['value' => $d, 'areas' => $areas]) {
            foreach ($areas as $area) {
                $this->edges[] = new DerivedEdge(SymbolId::classLike($d->fact->subject), SymbolId::classLike($d->fact->value), 'di_preference', Strength::Proven, self::inherited(null, $d, $area), $area, $d->path, $d->fact->line);
            }
        }

        // Virtual types.
        $this->virtualTypes = Declaration::effectivePerArea($ofType('virtual_type'), static fn(Declaration $d): ?string => '' === $d->fact->value ? null : strtolower($d->fact->subject), $last, Area::AREAS);
        foreach (AreaCompressor::rows($this->virtualTypes, self::declarationId(...)) as ['value' => $d, 'areas' => $areas]) {
            foreach ($areas as $area) {
                $this->edges[] = new DerivedEdge(SymbolId::classLike($d->fact->subject), SymbolId::classLike($d->fact->value), 'virtual_type', Strength::Proven, self::inherited(null, $d, $area), $area, $d->path, $d->fact->line);
            }
        }

        $this->plugins($ofType('plugin'));
    }

    /**
     * Follows virtual types to a real class: [class, explanation or null].
     *
     * @return array{string, ?string}
     */
    public function resolveClass(string $name, string $area): array
    {
        $areaTable = $this->virtualTypes[Area::ALL === $area ? Area::GLOBAL : $area] ?? [];
        $chain = [];
        $current = $name;
        for ($hop = 0; $hop < self::MAX_VIRTUAL_TYPE_HOPS && isset($areaTable[strtolower($current)]); ++$hop) {
            $chain[] = $current;
            $current = $areaTable[strtolower($current)]->fact->value;
        }

        return [$current, [] === $chain ? null : 'virtual type ' . implode(' → ', $chain)];
    }

    /**
     * The class the object manager creates for a requested type in an area: its preference (if
     * any), then virtual types followed to a real class. [class, explanation or null].
     *
     * @return array{string, ?string}
     */
    public function createdClass(string $name, string $area): array
    {
        $preference = $this->preferences[Area::ALL === $area ? Area::GLOBAL : $area][strtolower($name)] ?? null;
        $via = null;
        if (null !== $preference && strtolower($preference->fact->value) !== strtolower($name)) {
            $via = \sprintf('di.xml preference %s → %s (%s:%d)', $name, $preference->fact->value, $preference->path, $preference->fact->line);
            $name = $preference->fact->value;
        }
        [$class, $virtual] = $this->resolveClass($name, $area);

        return [$class, null === $virtual ? $via : (null === $via ? $virtual : $via . ', ' . $virtual)];
    }

    public function isVirtualType(string $name): bool
    {
        foreach ($this->virtualTypes as $table) {
            if (isset($table[strtolower($name)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Declaration> $declarations
     */
    private function plugins(array $declarations): void
    {
        /** @var array<string, array<string, array{subject: string, name: string, type: string, sortOrder: ?int, disabled: bool, decl: Declaration, last: Declaration}>> $perArea */
        $perArea = Declaration::effectivePerArea(
            $declarations,
            static fn(Declaration $d): ?string => '' === $d->fact->name ? null : strtolower($d->fact->subject) . "\0" . $d->fact->name,
            static function (?array $previous, Declaration $d): array {
                // decl: the declaration that set the plugin class (cited as evidence); last: the latest one that changed it.
                $merged = $previous ?? ['subject' => $d->fact->subject, 'name' => $d->fact->name, 'type' => '', 'sortOrder' => null, 'disabled' => false, 'decl' => $d, 'last' => $d];
                $merged['last'] = $d;
                if ('' !== $d->fact->value) {
                    $merged['type'] = $d->fact->value;
                    $merged['decl'] = $d;
                }
                if (\array_key_exists('sortOrder', $d->fact->data)) {
                    $merged['sortOrder'] = (int) $d->fact->data['sortOrder'];
                }
                if (\array_key_exists('disabled', $d->fact->data)) {
                    $merged['disabled'] = true === $d->fact->data['disabled'];
                }

                return $merged;
            },
            Area::AREAS,
        );

        $effective = [];
        $reported = [];
        foreach ($perArea as $area => $plugins) {
            foreach ($plugins as $key => $plugin) {
                if ($plugin['disabled']) {
                    continue;
                }
                $d = $plugin['decl'];
                if ('' === $plugin['type']) {
                    $reported['type:' . $key] ??= new Issue('plugin_without_type', $plugin['subject'], \sprintf('Plugin "%s" on %s has no type in any merged declaration.', $plugin['name'], $plugin['subject']), $d->path, $d->fact->line);
                    continue;
                }
                if ($this->isVirtualType($plugin['subject']) || $d->fact->bool('declared_in_virtual_type')) {
                    $reported['vt:' . $key] ??= new Issue('plugin_on_virtual_type', $plugin['subject'], \sprintf('Plugin "%s" is declared on virtual type %s; Magento does not apply plugins to virtual types.', $plugin['name'], $plugin['subject']), $d->path, $d->fact->line);
                    continue;
                }
                $effective[$area][$key] = $plugin;
            }
        }
        $this->issues = [...$this->issues, ...array_values($reported)];

        $rows = AreaCompressor::rows($effective, static fn(array $p): string => implode("\0", [$p['type'], $p['sortOrder'] ?? '', self::declarationId($p['decl']), self::declarationId($p['last'])]));

        // Interception methods and subtypes are looked up once, then edges are emitted per area row.
        $candidates = [];
        foreach ($rows as $row) {
            $plugin = $row['value'];
            [$class] = $this->resolveClass($plugin['type'], $row['areas'][0]);
            foreach ($this->interceptionMethods($class) as $method) {
                foreach ($this->subtypes(strtolower($plugin['subject'])) as $subtype) {
                    $candidates[] = SymbolId::method($subtype['display'], $method['target'])->key;
                }
            }
        }
        $declared = $this->view->declared($candidates);

        $missingClass = [];
        foreach ($rows as $row) {
            $plugin = $row['value'];
            $d = $plugin['decl'];
            $target = SymbolId::classLike($plugin['subject']);
            $label = 'plugin ' . $plugin['name'] . (null === $plugin['sortOrder'] ? '' : ', sortOrder ' . $plugin['sortOrder']);
            [$class, $virtual] = $this->resolveClass($plugin['type'], $row['areas'][0]);
            $methods = $this->interceptionMethods($class);
            if ([] === $methods && !isset($missingClass[strtolower($class)])) {
                $missingClass[strtolower($class)] = true;
                $this->issues[] = new Issue('plugin_methods_unknown', $class, \sprintf('Plugin class %s is not in the index or has no before/around/after methods; only the class-level binding is recorded.', $class), $d->path, $d->fact->line);
            }
            foreach ($row['areas'] as $area) {
                $via = null === $virtual ? $label : $label . ' (' . $virtual . ')';
                $this->edges[] = new DerivedEdge($target, SymbolId::classLike($plugin['type']), 'plugin', Strength::Proven, self::inherited($via, $plugin['last'], $area), $area, $d->path, $d->fact->line);
                foreach ($methods as $method) {
                    $intercepted = SymbolId::method($plugin['subject'], $method['target']);
                    // The edge points at the code that runs: a method inherited from a parent plugin class lives there.
                    $pluginMethod = SymbolId::method($method['class'], $method['display']);
                    $methodVia = $method['prefix'] . ' ' . $via . (strtolower($method['class']) === strtolower($class) ? '' : ', method inherited by ' . $class);
                    $this->edges[] = new DerivedEdge($intercepted, $pluginMethod, 'plugin', Strength::Proven, self::inherited($methodVia, $plugin['last'], $area), $area, $d->path, $d->fact->line);
                    foreach ($this->subtypes(strtolower($plugin['subject'])) as $subtype) {
                        $overridden = SymbolId::method($subtype['display'], $method['target']);
                        if (isset($declared[$overridden->key])) {
                            $this->edges[] = new DerivedEdge($overridden, $pluginMethod, 'plugin', Strength::Inferred, self::inherited($methodVia . ' declared on ' . $target->display, $plugin['last'], $area), $area, $d->path, $d->fact->line);
                        }
                    }
                }
            }
        }
    }

    /**
     * Public, non-static before/around/after methods of a plugin class, including those it inherits
     * from parent classes (a subclass's own declaration wins). `class` is the declaring class.
     *
     * @return list<array{display: string, class: string, prefix: string, target: string}>
     */
    private function interceptionMethods(string $class): array
    {
        $key = strtolower(ltrim($class, '\\'));
        if (!isset($this->pluginMethods[$key])) {
            $this->hierarchy();
            $methods = [];
            $current = $key;
            for ($hop = 0; null !== $current && $hop < self::MAX_PARENT_HOPS; ++$hop) {
                foreach ($this->view->symbolsWithPrefix($current . '::', ['method']) as $symbol) {
                    $flags = explode(' ', $symbol['flags']);
                    $separator = (int) strrpos($symbol['display'], '::');
                    $name = substr($symbol['display'], $separator + 2, -2);
                    if (!isset($methods[strtolower($name)]) && \in_array('public', $flags, true) && !\in_array('static', $flags, true)
                        && 1 === preg_match('/^(before|around|after)([A-Za-z0-9_].*)$/i', $name, $m)) {
                        $methods[strtolower($name)] = ['display' => $name, 'class' => substr($symbol['display'], 0, $separator), 'prefix' => strtolower($m[1]), 'target' => lcfirst($m[2])];
                    }
                }
                $current = $this->parents[$current] ?? null;
            }
            ksort($methods, \SORT_STRING);
            $this->pluginMethods[$key] = array_values($methods);
        }

        return $this->pluginMethods[$key];
    }

    /** Loads the snapshot's class hierarchy once: subtypes per type, parent class per class. */
    private function hierarchy(): void
    {
        if (null !== $this->children) {
            return;
        }
        $children = [];
        foreach ($this->view->edgesOfKinds(['extends', 'implements']) as $edge) {
            $children[$edge['dst_key']][$edge['src_key']] = ['key' => $edge['src_key'], 'display' => $edge['src_display']];
            if ('extends' === $edge['kind']) {
                $this->parents[$edge['src_key']] ??= $edge['dst_key'];
            }
        }
        $this->children = array_map(static fn(array $c): array => array_values($c), $children);
    }

    /**
     * Every class and interface below $key (extends/implements, transitively), sorted.
     *
     * @return list<array{key: string, display: string}>
     */
    private function subtypes(string $key): array
    {
        $this->hierarchy();
        $found = [];
        $queue = [$key];
        while ([] !== $queue) {
            $current = array_shift($queue);
            foreach ($this->children[$current] ?? [] as $child) {
                if (!isset($found[$child['key']]) && $child['key'] !== $key) {
                    $found[$child['key']] = $child;
                    $queue[] = $child['key'];
                }
            }
        }
        ksort($found, \SORT_STRING);

        return array_values($found);
    }

    public static function declarationId(Declaration $d): string
    {
        return $d->path . ':' . $d->fact->line . ':' . $d->fact->value;
    }

    /** Marks rows of an area whose effective configuration comes only from global declarations. */
    public static function inherited(?string $via, Declaration $d, string $area): ?string
    {
        if (Area::ALL === $area || Area::GLOBAL === $area || $d->fact->area === $area) {
            return $via;
        }

        return null === $via ? 'inherited from global configuration' : $via . '; inherited from global configuration';
    }
}
