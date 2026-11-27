<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * The reverse view of one snapshot the tracer walks: for a node, the hops whose `from` may run it.
 *
 * Besides stored edges (calls, plugins, observers, dispatches, generated classes), it applies
 * polymorphism rules:
 *
 *   C::m → I::m  through di.xml preferences I → C (per area, through virtual types);
 *                never for constructors, which are not dispatched;
 *   C::m → T::m  through extends/implements, but only when T has no di.xml preference at all
 *                (a type with preferences is resolved by its preferences, which keeps an area's
 *                own preference from leaking into other areas);
 *   P::m → D::m  for subclasses D that inherit m without overriding it;
 *   C   → C::m   for a changed class or binding: every method of the class;
 *   template → C::m, C::$p   a template that creates a C block (`creates_block`) may run any member
 *                of C, as a page whose layout creates C does.
 */
final class ImpactGraph
{
    /** Structural edges handled by the rules above, never followed as "callers". */
    private const array STRUCTURAL = ['extends', 'implements', 'uses_trait', 'di_preference', 'virtual_type'];

    /** Hops that move within the type hierarchy rather than along a call: they do not use up analysis.max_depth. */
    public const array HIERARCHY_HOPS = ['member', 'inherited', 'implements', 'extends'];

    /** Unresolved constructs inside a traced symbol worth a manual look (computed names, callables). */
    private const array DYNAMIC_REASONS = ['dynamic_method_name', 'variable_class', 'call_user_func', 'dynamic_function', 'dynamic_event_name'];

    private const int POSSIBLE_CALLER_SAMPLE = 3;

    /** @var array<string, array{total: int, sites: list<\QaImpact\Index\IndexedUnresolved>}> member → unresolved calls */
    private array $possibleCallers = [];

    /** @var array<string, list<Hop>> */
    private array $predecessors = [];

    /** @var array<string, bool> */
    private array $hasPreferences = [];

    /** @var array<string, list<Note>> node key → notes found while expanding it */
    private array $notes = [];

    /** @var array<string, true> */
    private readonly array $frameworkDispatched;

    /**
     * @param list<string> $frameworkDispatched interface method keys not lifted to (FrameworkAdapter::frameworkDispatchedMethods())
     */
    public function __construct(
        private readonly IndexReader $reader,
        public readonly Snapshot $snapshot,
        public readonly string $side,
        array $frameworkDispatched = [],
    ) {
        $this->frameworkDispatched = array_fill_keys($frameworkDispatched, true);
    }

    /**
     * @return list<Hop> sorted
     */
    public function predecessors(SymbolId $node): array
    {
        if (isset($this->predecessors[$node->key])) {
            return $this->predecessors[$node->key];
        }
        $hops = [];
        foreach ($this->reader->callersOf($this->snapshot, $node->key) as $edge) {
            if (\in_array($edge->kind, self::STRUCTURAL, true)) {
                continue;
            }
            // A plugin's class-level binding (Type → Plugin) stands for its method-level edges
            // (Type::m → Plugin::aroundM). Following it would reach every method of Type, so it is
            // used only for a plugin whose methods are unknown.
            if ('plugin' === $edge->kind && 'class' === self::nodeType($node->key) && $this->hasMethodLevelPluginEdges($node)) {
                continue;
            }
            $hops[] = self::hop($edge->source, $node, $edge);
        }
        $hops = match (self::nodeType($node->key)) {
            'method' => [...$hops, ...$this->methodRules($node), ...$this->createdBy($node)],
            'member' => [...$hops, ...$this->createdBy($node)],
            'class' => [...$hops, ...$this->classRules($node)],
            default => $hops,
        };
        usort($hops, static fn(Hop $a, Hop $b): int => strcmp($a->sortKey(), $b->sortKey()));

        return $this->predecessors[$node->key] = $hops;
    }

    /** @var array<string, list<IndexedEdge>> class key → `creates_block` edges to it */
    private array $creatingTemplates = [];

    /**
     * Templates that create a block of the member's class: rendering them may run the member.
     *
     * @return list<Hop>
     */
    private function createdBy(SymbolId $member): array
    {
        $class = substr($member->key, 0, (int) strpos($member->key, '::'));
        $this->creatingTemplates[$class] ??= $this->reader->callersOf($this->snapshot, $class, ['creates_block']);
        $hops = [];
        foreach ($this->creatingTemplates[$class] as $edge) {
            $hops[] = self::hop($edge->source, $member, $edge);
        }

        return $hops;
    }

    /** @var array<string, list<EntryPoint>> class key → layout entry points creating that class */
    private array $layoutByClass = [];

    /**
     * Entry points targeting the node. A layout entry point targets a class: a page that creates
     * the class may run any of its methods, so it is returned for each method of exactly that
     * class, with the method as its target (the path then starts at the method the trace reached).
     *
     * @return list<EntryPoint>
     */
    public function entryPointsAt(SymbolId $node): array
    {
        $entryPoints = $this->reader->entryPoints($this->snapshot, null, $node->key);
        $separator = strpos($node->key, '::');
        if (false === $separator || !str_ends_with($node->key, '()')) {
            return $entryPoints;
        }
        $class = substr($node->key, 0, $separator);
        $this->layoutByClass[$class] ??= $this->reader->entryPoints($this->snapshot, 'layout', $class);
        foreach ($this->layoutByClass[$class] as $ep) {
            $entryPoints[] = new EntryPoint($ep->id, $ep->kind, $ep->area, $node, $ep->strength, $ep->via, $ep->module, $ep->location);
        }

        return $entryPoints;
    }

    /**
     * Dynamic constructs inside a symbol (computed method or event names, callables), plus notes
     * found while expanding it.
     *
     * @return list<Note>
     */
    public function notesFor(SymbolId $node): array
    {
        $notes = $this->notes[$node->key] ?? [];
        if ('method' === self::nodeType($node->key) || 'function' === self::nodeType($node->key)) {
            foreach ($this->reader->unresolvedIn($this->snapshot, $node->key) as $u) {
                if (\in_array($u->reason->value, self::DYNAMIC_REASONS, true)) {
                    $notes[] = new Note($u->source->display, $u->reason->value, $u->expression, $u->location, $this->side);
                }
            }
        }

        return $notes;
    }

    /**
     * Unresolved `->name()` call sites anywhere in the snapshot, for a traced method's name.
     *
     * @return array{total: int, sites: list<\QaImpact\Index\IndexedUnresolved>}|null null when the node is not a method
     */
    public function possibleCallers(SymbolId $node): ?array
    {
        if ('method' !== self::nodeType($node->key)) {
            return null;
        }
        $member = substr($node->key, (int) strrpos($node->key, '::') + 2, -2);

        return $this->possibleCallers[$member] ??= $this->reader->unresolvedCallsTo($this->snapshot, $member, self::POSSIBLE_CALLER_SAMPLE);
    }

    /** @var array<string, bool> */
    private array $declares = [];

    public function declares(string $key): bool
    {
        return $this->declares[$key] ??= $this->reader->declares($this->snapshot, $key);
    }

    public static function nodeType(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'event:') => 'event',
            str_starts_with($key, 'file:') => 'file',
            str_starts_with($key, 'layout:') => 'layout',
            str_contains($key, '::') && str_ends_with($key, '()') => 'method',
            str_ends_with($key, '()') => 'function',
            str_contains($key, '::') => 'member',
            default => 'class',
        };
    }

    /**
     * @return list<Hop>
     */
    private function methodRules(SymbolId $method): array
    {
        $separator = (int) strrpos($method->display, '::');
        $classDisplay = substr($method->display, 0, $separator);
        $name = substr($method->display, $separator + 2, -2);
        $class = SymbolId::classLike($classDisplay);
        $hops = [];

        // A constructor is not dispatched: `new T()` runs T's constructor, never a subclass's. Only
        // subclasses that inherit it are followed.
        if ('__construct' === strtolower($name)) {
            return $this->inheritedBy($class, $method, $name);
        }

        // Interfaces (and other types) bound to this class, or to a virtual type of it, by di.xml.
        $preferred = [];
        foreach ($this->aliases($class) as [$alias, $virtual]) {
            foreach ($this->reader->callersOf($this->snapshot, $alias->key, ['di_preference']) as $edge) {
                $preferred[$edge->source->key] = true;
                $via = 'preference ' . $edge->source->display . ' → ' . $alias->display . (null === $virtual ? '' : ' (' . $virtual . ')');
                $hops[] = new Hop(SymbolId::method($edge->source->display, $name), $method, 'di_preference', Strength::Inferred, $edge->area, $via, $edge->location);
            }
        }

        // Supertypes without preferences: callers typed against them may run this class's method.
        foreach ($this->reader->edgesFrom($this->snapshot, $class->key, ['extends', 'implements']) as $edge) {
            if ($this->hasPreferences($edge->target->key)) {
                if (!isset($preferred[$edge->target->key])) {
                    $this->notes[$method->key][] = new Note($method->display, 'implementation_not_preferred', \sprintf(
                        '%s %s %s, but di.xml prefers another class for it in every area; injections through <argument> are not traced',
                        $class->display,
                        $edge->kind,
                        $edge->target->display,
                    ), $edge->location, $this->side);
                }
                continue;
            }
            $lifted = SymbolId::method($edge->target->display, $name);
            if (isset($this->frameworkDispatched[$lifted->key])) {
                // The adapter links this implementation to its real callers; the framework's generic dispatcher would reach every one.
                continue;
            }
            $hops[] = new Hop($lifted, $method, $edge->kind, Strength::Inferred, '*', $class->display . ' ' . $edge->kind . ' ' . $edge->target->display, $edge->location);
        }

        return [...$hops, ...$this->inheritedBy($class, $method, $name)];
    }

    /**
     * Subclasses that inherit the method: callers typed against them run this code.
     *
     * @return list<Hop>
     */
    private function inheritedBy(SymbolId $class, SymbolId $method, string $name): array
    {
        $hops = [];
        foreach ($this->reader->callersOf($this->snapshot, $class->key, ['extends']) as $edge) {
            $inherited = SymbolId::method($edge->source->display, $name);
            if (!$this->reader->declares($this->snapshot, $inherited->key)) {
                $hops[] = new Hop($inherited, $method, 'inherited', Strength::Inferred, '*', $edge->source->display . ' inherits ' . $name . '() from ' . $class->display, $edge->location);
            }
        }

        return $hops;
    }

    /**
     * A changed class or binding affects every method of the class, and the types bound to it.
     *
     * @return list<Hop>
     */
    private function classRules(SymbolId $class): array
    {
        $hops = [];
        foreach ($this->reader->methodsOf($this->snapshot, $class->key) as $method) {
            $hops[] = new Hop($method->id, $class, 'member', Strength::Inferred, '*', 'method of ' . $class->display, $method->location);
        }
        foreach ($this->reader->callersOf($this->snapshot, $class->key, ['di_preference', 'virtual_type']) as $edge) {
            $hops[] = self::hop($edge->source, $class, $edge, Strength::Inferred);
        }

        return $hops;
    }

    /**
     * The class itself and the virtual types based on it (transitively).
     *
     * @return list<array{SymbolId, ?string}> [alias, explanation]
     */
    private function aliases(SymbolId $class): array
    {
        $aliases = [[$class, null]];
        $seen = [$class->key => true];
        for ($i = 0; $i < \count($aliases) && $i < 20; ++$i) {
            foreach ($this->reader->callersOf($this->snapshot, $aliases[$i][0]->key, ['virtual_type']) as $edge) {
                if (!isset($seen[$edge->source->key])) {
                    $seen[$edge->source->key] = true;
                    $aliases[] = [$edge->source, 'virtual type of ' . $class->display];
                }
            }
        }

        return $aliases;
    }

    private function hasMethodLevelPluginEdges(SymbolId $pluginClass): bool
    {
        foreach ($this->reader->methodsOf($this->snapshot, $pluginClass->key) as $method) {
            if ([] !== $this->reader->callersOf($this->snapshot, $method->id->key, ['plugin'])) {
                return true;
            }
        }

        return false;
    }

    private function hasPreferences(string $typeKey): bool
    {
        return $this->hasPreferences[$typeKey] ??= [] !== $this->reader->edgesFrom($this->snapshot, $typeKey, ['di_preference']);
    }

    private static function hop(SymbolId $from, SymbolId $to, IndexedEdge $edge, ?Strength $strength = null): Hop
    {
        return new Hop($from, $to, $edge->kind, $strength ?? $edge->strength, $edge->area, $edge->via, $edge->location);
    }

    /** The entry point itself as the first hop of a path. */
    public static function entryHop(EntryPoint $ep): Hop
    {
        return new Hop(SymbolId::fromStored($ep->id, $ep->id), $ep->target, 'entry_point', $ep->strength, $ep->area, $ep->via, new SourceLocation($ep->location->rev, $ep->location->path, $ep->location->startLine));
    }
}
