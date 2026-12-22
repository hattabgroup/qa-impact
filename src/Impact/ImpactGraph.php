<?php

declare(strict_types=1);

namespace QaImpact\Impact;

use QaImpact\Adapter\EdgeRole;
use QaImpact\Adapter\EntryPointKind;
use QaImpact\Adapter\KindRegistry;
use QaImpact\Index\Derived\ComponentMap;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\Derived\Issue;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * The reverse view of one snapshot the tracer walks: for a node, the hops whose `from` may run it.
 *
 * Besides stored edges (calls, interceptions, subscriptions, dispatches, generated classes), it
 * applies polymorphism rules. Edge kinds are named by their role in the adapters' descriptors
 * (Magento's in brackets):
 *
 *   C::m → I::m  through bindings I → C [di.xml preferences] (per area, through aliases [virtual
 *                types]); never for constructors, which are not dispatched;
 *   C::m → T::m  through extends/implements, but only when T has no binding at all (a bound type is
 *                resolved by its bindings, which keeps an area's own binding from leaking into
 *                other areas);
 *   P::m → D::m  for subclasses D that inherit m without overriding it;
 *   C   → C::m   for a changed class or binding: every method of the class;
 *   view → C::m, C::$p   a view that creates a C object [a template's block, `creates_block`] may run
 *                any member of C, as an entry point that targets the class C [a page whose layout
 *                creates C] does.
 *
 * A supertype with GENERIC_SUBTYPES or more subtypes (direct or not) is generic [DataObject,
 * AbstractModel, AbstractDb, Template, ui_component data providers]: almost every module calls its
 * methods, each on its own objects. Real extension points have far fewer [shipping carriers, totals
 * collectors, payment methods, product types: 7 to 27 in a large store]. A call
 * typed against it reaches C::m only for an object of C, and only C's own component creates those
 * (ADR 0006). The tracer therefore scopes a trace lifted from C into a generic supertype of
 * another component to C's component (dispatchScope(), scopeWhere()).
 */
final class ImpactGraph
{
    /** PHP's structural edges, handled by the rules above with bindings and aliases, never followed as "callers". */
    private const array STRUCTURAL = ['extends', 'implements', 'uses_trait'];

    /** Hops that move within the type hierarchy rather than along a call: they do not use up analysis.max_depth. */
    public const array HIERARCHY_HOPS = ['member', 'inherited', 'implements', 'extends'];

    /** Unresolved constructs inside a traced symbol worth a manual look (computed names, callables). */
    private const array DYNAMIC_REASONS = ['dynamic_method_name', 'variable_class', 'call_user_func', 'dynamic_function', 'dynamic_event_name', 'dynamic_view_name', 'container_resolution'];

    private const int POSSIBLE_CALLER_SAMPLE = 3;

    /** Subtypes (extends, implements, direct or not) from which a supertype is generic; see dispatchScope(). */
    public const int GENERIC_SUBTYPES = 50;

    /** Where evidence lies relative to a dispatch scope (scopeWhere()). */
    public const string SCOPE_HOME = 'home';
    public const string SCOPE_THROUGH = 'through';
    public const string SCOPE_OUTSIDE = 'outside';

    /** @var array<string, array{total: int, sites: list<\QaImpact\Index\IndexedUnresolved>}> member → unresolved calls */
    private array $possibleCallers = [];

    /** @var array<string, list<Hop>> */
    private array $predecessors = [];

    /** @var array<string, bool> */
    private array $hasPreferences = [];

    /** @var array<string, list<Note>> node key → notes found while expanding it */
    private array $notes = [];

    /** @var array<string, list<Issue>>|null subject key → the adapters' hint issues about it, read on first use */
    private ?array $hints = null;

    /** @var array<string, true> */
    private readonly array $frameworkDispatched;

    /** @var array<string, true> edge kinds handled by the rules above */
    private readonly array $notFollowed;

    /** @var list<string> */
    private readonly array $bindings;

    /** @var list<string> */
    private readonly array $aliases;

    /** @var list<string> */
    private readonly array $interceptions;

    /** @var list<string> */
    private readonly array $creates;

    /** @var list<string> entry point kinds that target a class, e.g. Magento's pages */
    private readonly array $classTargets;

    /**
     * @param list<string> $frameworkDispatched interface method keys not lifted to (FrameworkAdapter::frameworkDispatchedMethods())
     */
    public function __construct(
        private readonly IndexReader $reader,
        public readonly Snapshot $snapshot,
        public readonly string $side,
        /** The adapters' edge and entry point kinds; the tracer reads their roles from here too */
        public readonly KindRegistry $kinds,
        array $frameworkDispatched = [],
        /** The snapshot's components; without them (or for code outside every component) no trace is scoped */
        private readonly ?ComponentMap $components = null,
        /** Code no production request runs; ImpactTracer's probe beyond max_depth does not enter it */
        public readonly DevCode $devCode = new DevCode(),
    ) {
        $this->frameworkDispatched = array_fill_keys($frameworkDispatched, true);
        $this->bindings = $kinds->edgeKindsWith(EdgeRole::Binding);
        $this->aliases = $kinds->edgeKindsWith(EdgeRole::Alias);
        $this->interceptions = $kinds->edgeKindsWith(EdgeRole::Interception);
        $this->creates = $kinds->edgeKindsWith(EdgeRole::Creates);
        $this->notFollowed = array_fill_keys([...self::STRUCTURAL, ...$this->bindings, ...$this->aliases], true);
        $this->classTargets = array_values(array_map(static fn(EntryPointKind $k): string => $k->id, array_filter($kinds->entryPointKinds(), static fn(EntryPointKind $k): bool => $k->targetsClass)));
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
            if (isset($this->notFollowed[$edge->kind])) {
                continue;
            }
            // An interception's class-level edge (Type → Plugin) stands for its method-level edges
            // (Type::m → Plugin::aroundM). Following it would reach every method of Type, so it is
            // used only for an interceptor whose methods are unknown.
            if (\in_array($edge->kind, $this->interceptions, true) && 'class' === self::nodeType($node->key) && $this->hasMethodLevelPluginEdges($node)) {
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

    /** @var array<string, list<IndexedEdge>> class key → `creates` edges to it */
    private array $creatingViews = [];

    /**
     * Views that create an object of the member's class (Magento: templates creating a block):
     * rendering them may run the member.
     *
     * @return list<Hop>
     */
    private function createdBy(SymbolId $member): array
    {
        $class = substr($member->key, 0, (int) strpos($member->key, '::'));
        $this->creatingViews[$class] ??= $this->callersOf($class, $this->creates);
        $hops = [];
        foreach ($this->creatingViews[$class] as $edge) {
            $hops[] = self::hop($edge->source, $member, $edge);
        }

        return $hops;
    }

    /** @var array<string, list<EntryPoint>> class key → entry points targeting that class */
    private array $classTargetedBy = [];

    /**
     * Entry points targeting the node. Some kinds target a class (Magento: a page whose layout
     * creates the class): such an entry point may run any of the class's methods, so it is returned
     * for each method of exactly that class, with the method as its target (the path then starts at
     * the method the trace reached).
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
        $this->classTargetedBy[$class] ??= array_merge([], ...array_map(fn(string $kind): array => $this->reader->entryPoints($this->snapshot, $kind, $class), $this->classTargets));
        foreach ($this->classTargetedBy[$class] as $ep) {
            $entryPoints[] = new EntryPoint($ep->id, $ep->kind, $ep->area, $node, $ep->strength, $ep->via, $ep->module, $ep->location);
        }

        return $entryPoints;
    }

    /**
     * Dynamic constructs inside a symbol (computed method, event or view names, callables, container
     * lookups), the adapters' hints about it (AdapterDescriptor::$hintIssueCodes), plus notes found
     * while expanding it.
     *
     * @return list<Note>
     */
    public function notesFor(SymbolId $node): array
    {
        $notes = $this->notes[$node->key] ?? [];
        foreach ($this->hintsFor($node->key) as $issue) {
            $notes[] = new Note($node->display, $issue->code, $issue->message, new SourceLocation($this->snapshot->commit, $issue->path, max(1, $issue->line)), $this->side);
        }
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
     * Whether the graph links the node to anything: a hop that may run it, or an entry point that
     * targets it (e.g. a page file). A changed file is a seed only then.
     */
    public function isLinked(SymbolId $node): bool
    {
        return [] !== $this->predecessors($node) || [] !== $this->entryPointsAt($node);
    }

    /**
     * @return list<Issue>
     */
    private function hintsFor(string $key): array
    {
        if (null === $this->hints) {
            $this->hints = [];
            foreach ($this->kinds->hintIssueCodes() as $code) {
                foreach ($this->reader->issues($this->snapshot, $code) as $issue) {
                    // A hint without a file cannot cite its evidence.
                    if ('' !== $issue->path) {
                        $this->hints[$issue->subject][] = $issue;
                    }
                }
            }
        }

        return $this->hints[$key] ?? [];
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

    /** @var array<string, bool> type key → whether it is generic */
    private array $generic = [];

    /** @var array<string, ?string> type key → the component that declares it */
    private array $componentOfType = [];

    /** @var array<string, array<string, true>> type key → the components that declare its supertypes */
    private array $supertypeComponents = [];

    /**
     * The class a trace lifted from $subclass into $supertype is scoped to, or null when it is not:
     * when $supertype is generic and declared outside $subclass's component. Only $subclass's own
     * component creates its objects; other components call the generic supertype's methods on
     * objects of their own.
     */
    public function dispatchScope(string $subclass, string $supertype): ?string
    {
        if (null === $this->components) {
            return null;
        }
        $home = $this->componentOfType(strtolower($subclass));
        if (null === $home || !$this->isGeneric(strtolower($supertype)) || $this->componentOfType(strtolower($supertype)) === $home) {
            return null;
        }

        return $subclass;
    }

    /**
     * Where evidence at $path lies for a trace scoped to $scope: in the scope class's own component
     * (SCOPE_HOME, which ends the scope); in a component declaring one of its supertypes, or in no
     * component (SCOPE_THROUGH: that code handles the object and stays scoped); anywhere else
     * (SCOPE_OUTSIDE: not followed).
     */
    public function scopeWhere(string $scope, string $path): string
    {
        $component = $this->components?->ownerOf($path)?->name;
        $key = strtolower($scope);

        return match (true) {
            $component === $this->componentOfType($key) => self::SCOPE_HOME,
            null === $component || isset($this->supertypeComponents($key)[$component]) => self::SCOPE_THROUGH,
            default => self::SCOPE_OUTSIDE,
        };
    }

    /** Whether GENERIC_SUBTYPES types or more extend or implement the type, directly or not. */
    public function isGeneric(string $typeKey): bool
    {
        if (isset($this->generic[$typeKey])) {
            return $this->generic[$typeKey];
        }
        $queue = [$typeKey];
        $seen = [$typeKey => true];
        for ($i = 0; $i < \count($queue) && \count($seen) <= self::GENERIC_SUBTYPES; ++$i) {
            foreach ($this->reader->callersOf($this->snapshot, $queue[$i], ['extends', 'implements']) as $edge) {
                if (!isset($seen[$edge->source->key])) {
                    $seen[$edge->source->key] = true;
                    $queue[] = $edge->source->key;
                }
            }
        }

        return $this->generic[$typeKey] = \count($seen) > self::GENERIC_SUBTYPES;
    }

    /** @var array<string, ?SourceLocation> */
    private array $declarations = [];

    /** Where the symbol is declared, when the index has it (not for magic or generated methods). */
    public function declarationOf(SymbolId $node): ?SourceLocation
    {
        if (!\array_key_exists($node->key, $this->declarations)) {
            $this->declarations[$node->key] = ($this->reader->findSymbol($this->snapshot, $node->key)[0] ?? null)?->location;
        }

        return $this->declarations[$node->key];
    }

    public function componentOfType(string $typeKey): ?string
    {
        if (!\array_key_exists($typeKey, $this->componentOfType)) {
            $declaration = $this->reader->findSymbol($this->snapshot, $typeKey)[0] ?? null;
            $this->componentOfType[$typeKey] = null === $declaration ? null : $this->components?->ownerOf($declaration->location->path)?->name;
        }

        return $this->componentOfType[$typeKey];
    }

    /**
     * @return array<string, true>
     */
    private function supertypeComponents(string $typeKey): array
    {
        if (isset($this->supertypeComponents[$typeKey])) {
            return $this->supertypeComponents[$typeKey];
        }
        $components = [];
        $queue = [$typeKey];
        $seen = [$typeKey => true];
        for ($i = 0; $i < \count($queue) && $i < 100; ++$i) {
            foreach ($this->reader->edgesFrom($this->snapshot, $queue[$i], ['extends', 'implements']) as $edge) {
                if (isset($seen[$edge->target->key])) {
                    continue;
                }
                $seen[$edge->target->key] = true;
                $queue[] = $edge->target->key;
                $component = $this->componentOfType($edge->target->key);
                if (null !== $component) {
                    $components[$component] = true;
                }
            }
        }

        return $this->supertypeComponents[$typeKey] = $components;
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

        // Interfaces (and other types) bound to this class, or to an alias of it (Magento: di.xml).
        $preferred = [];
        foreach ($this->aliasesOf($class) as [$alias, $virtual]) {
            foreach ($this->callersOf($alias->key, $this->bindings) as $edge) {
                $preferred[$edge->source->key] = true;
                // Magento's di_preference reads as "preference"; other kinds by name ("container binding", "facade").
                $label = 'di_preference' === $edge->kind ? 'preference' : str_replace('_', ' ', $edge->kind);
                $via = $label . ' ' . $edge->source->display . ' → ' . $alias->display . (null === $virtual ? '' : ' (' . $virtual . ')');
                $hops[] = new Hop(SymbolId::method($edge->source->display, $name), $method, $edge->kind, Strength::Inferred, $edge->area, $via, $edge->location);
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
        foreach ($this->callersOf($class->key, [...$this->bindings, ...$this->aliases]) as $edge) {
            $hops[] = self::hop($edge->source, $class, $edge, Strength::Inferred);
        }

        return $hops;
    }

    /**
     * The class itself and the aliases based on it, transitively (Magento: virtual types).
     *
     * @return list<array{SymbolId, ?string}> [alias, explanation]
     */
    private function aliasesOf(SymbolId $class): array
    {
        $aliases = [[$class, null]];
        $seen = [$class->key => true];
        for ($i = 0; $i < \count($aliases) && $i < 20; ++$i) {
            foreach ($this->callersOf($aliases[$i][0]->key, $this->aliases) as $edge) {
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
            if ([] !== $this->callersOf($method->id->key, $this->interceptions)) {
                return true;
            }
        }

        return false;
    }

    private function hasPreferences(string $typeKey): bool
    {
        return $this->hasPreferences[$typeKey] ??= [] !== $this->bindings && [] !== $this->reader->edgesFrom($this->snapshot, $typeKey, $this->bindings);
    }

    /**
     * Edges of these kinds to the node; none when no adapter declares such a kind (the reader
     * would read an empty list as "any kind").
     *
     * @param list<string> $kinds
     *
     * @return list<IndexedEdge>
     */
    private function callersOf(string $key, array $kinds): array
    {
        return [] === $kinds ? [] : $this->reader->callersOf($this->snapshot, $key, $kinds);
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
