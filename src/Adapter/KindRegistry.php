<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

/**
 * The entry point kinds, edge kinds and areas of several adapters together. Reports, scenario
 * catalogs and the tracer read kinds from here instead of naming a framework (ADR 0002).
 *
 * Entry point ids are global (`ep:<kind>:…`), so two adapters may not declare the same entry point
 * kind. They may share an edge kind only with the same role.
 */
final class KindRegistry
{
    private static ?self $builtIn = null;

    /** @var array<string, EntryPointKind> */
    private array $entryPointKinds = [];

    /** @var array<string, EdgeKind> */
    private array $edgeKinds = [];

    /** @var list<string> */
    private array $areas = [];

    /** @var list<string> */
    private array $hintIssueCodes = [];

    /**
     * @param list<AdapterDescriptor> $descriptors
     */
    public function __construct(public readonly array $descriptors)
    {
        $owners = [];
        foreach ($descriptors as $descriptor) {
            foreach ($descriptor->entryPointKinds as $id => $kind) {
                if (isset($this->entryPointKinds[$id])) {
                    throw new \InvalidArgumentException(\sprintf('The adapters %s and %s both declare the entry point kind "%s".', $owners[$id], $descriptor->adapter, $id));
                }
                $this->entryPointKinds[$id] = $kind;
                $owners[$id] = $descriptor->adapter;
            }
            foreach ($descriptor->edgeKinds as $id => $edge) {
                $known = $this->edgeKinds[$id] ?? null;
                if (null !== $known && $known != $edge) {
                    throw new \InvalidArgumentException(\sprintf('The adapter %s declares the edge kind "%s" differently from another adapter.', $descriptor->adapter, $id));
                }
                $this->edgeKinds[$id] = $edge;
            }
            $this->hintIssueCodes = array_values(array_unique([...$this->hintIssueCodes, ...$descriptor->hintIssueCodes]));
            foreach ($descriptor->areas as $area) {
                if (!\in_array($area, $this->areas, true)) {
                    $this->areas[] = $area;
                }
            }
        }
        uasort($this->entryPointKinds, static fn(EntryPointKind $a, EntryPointKind $b): int => [$a->rank, $a->id] <=> [$b->rank, $b->id]);
    }

    /**
     * @param list<FrameworkAdapter> $adapters
     */
    public static function of(array $adapters): self
    {
        return new self(array_map(static fn(FrameworkAdapter $adapter): AdapterDescriptor => $adapter->descriptor(), $adapters));
    }

    /** Every adapter this tool ships, so a stored report of any framework can be read. */
    public static function builtIn(): self
    {
        return self::$builtIn ??= self::of(AdapterRegistry::create(AdapterRegistry::NAMES));
    }

    public function entryPointKind(string $id): ?EntryPointKind
    {
        return $this->entryPointKinds[$id] ?? null;
    }

    /**
     * @return list<EntryPointKind> in report order
     */
    public function entryPointKinds(): array
    {
        return array_values($this->entryPointKinds);
    }

    public function edgeKind(string $id): ?EdgeKind
    {
        return $this->edgeKinds[$id] ?? null;
    }

    /**
     * @return list<string> edge kind ids with one of the roles, sorted
     */
    public function edgeKindsWith(EdgeRole ...$roles): array
    {
        $ids = array_keys(array_filter($this->edgeKinds, static fn(EdgeKind $edge): bool => \in_array($edge->role, $roles, true)));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string> edge kind ids compared between revisions as configuration, sorted
     */
    public function configurationEdgeKinds(): array
    {
        $ids = array_keys(array_filter($this->edgeKinds, static fn(EdgeKind $edge): bool => $edge->comparedAsConfiguration));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<string> issue codes the adapters declare as hint notes (AdapterDescriptor::$hintIssueCodes)
     */
    public function hintIssueCodes(): array
    {
        return $this->hintIssueCodes;
    }

    /**
     * @return list<string> every area of every adapter, without "*"
     */
    public function areas(): array
    {
        return $this->areas;
    }
}
