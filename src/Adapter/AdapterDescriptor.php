<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Php\PhpAnalysisFeatures;

/**
 * What an adapter adds to the analysis, for the parts of the core that must not name a framework:
 * entry point kinds (labels, order, scenario selectors), the edge kinds it derives and their roles,
 * its areas, and what it calls a component (ADR 0002).
 *
 * File rules, PHP-layer features and partial reasons join this description when the core reads
 * them from it (v0.2 stages L1.4–L1.8).
 */
final readonly class AdapterDescriptor
{
    /** Scenario selector keys that are not entry point kinds; no adapter may use them as one. */
    public const array RESERVED_KINDS = ['entry_point', 'event', 'symbol', 'view', 'module'];

    /** @var array<string, EntryPointKind> */
    public array $entryPointKinds;

    /** @var array<string, EdgeKind> */
    public array $edgeKinds;

    /**
     * @param list<EntryPointKind> $entryPointKinds
     * @param list<EdgeKind>       $edgeKinds
     * @param list<string>         $areas            where code and configuration apply, e.g. Magento's "frontend"; "*" (every area) is implied
     */
    public function __construct(
        public string $adapter,
        array $entryPointKinds,
        array $edgeKinds,
        public array $areas,
        /** What a component is called in reports and catalogs, e.g. "module" */
        public string $componentNoun,
        /** A component name, as a scenario catalog's `module:` selector accepts it (`*` allowed), e.g. `^[A-Za-z0-9*]+_[A-Za-z0-9_*]+$`; used between `/` delimiters, so a `/` is written `\/` */
        public string $componentPattern,
        /** e.g. "Acme_Cart" */
        public string $componentExample,
        /**
         * Issue codes that are hints for testers, not analysis problems: when the trace visits the
         * symbol an issue names (its subject, a symbol key), the issue becomes a note on that
         * symbol, e.g. "a policy guards this method".
         *
         * @var list<string>
         */
        public array $hintIssueCodes = [],
        /** PHP-layer features the framework needs, e.g. named closures for route closures */
        public PhpAnalysisFeatures $phpFeatures = new PhpAnalysisFeatures(),
        /**
         * How a scenario catalog's `view:` selector names a view file: path globs with `{name}`, the
         * name with dots as slashes, e.g. Laravel's `resources/views/{name}.blade.php`. Those with
         * `{namespace}` are for a namespaced name (`blog::post`), the others for a plain one. Without
         * any, a `view:` selector takes a path.
         *
         * @var list<string>
         */
        public array $viewPaths = [],
    ) {
        $kinds = [];
        foreach ($entryPointKinds as $kind) {
            if (\in_array($kind->id, self::RESERVED_KINDS, true)) {
                throw new \InvalidArgumentException(\sprintf('%s declares the entry point kind "%s", a name scenario catalogs keep for another selector.', $adapter, $kind->id));
            }
            $kinds[$kind->id] = isset($kinds[$kind->id]) ? throw new \InvalidArgumentException(\sprintf('%s declares the entry point kind "%s" twice.', $adapter, $kind->id)) : $kind;
        }
        $edges = [];
        foreach ($edgeKinds as $edge) {
            $edges[$edge->id] = isset($edges[$edge->id]) ? throw new \InvalidArgumentException(\sprintf('%s declares the edge kind "%s" twice.', $adapter, $edge->id)) : $edge;
        }
        if (\in_array('*', $areas, true)) {
            throw new \InvalidArgumentException(\sprintf('%s lists "*" as an area; it stands for every area and is implied.', $adapter));
        }
        $this->entryPointKinds = $kinds;
        $this->edgeKinds = $edges;
    }
}
