<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Magento generates some classes at compile time (never read from generated/). Calls into them are
 * linked to the class they stand for, by naming convention (inferred), only when the generated
 * class is not declared in the code base itself:
 *
 *   XFactory::create()      → X::__construct()
 *   X\Proxy::m()            → X::m()
 *   X\Interceptor::m()      → X::m()
 *
 * The edge cites the first call site that needed the mapping.
 */
final class GeneratedClassMapper
{
    /** @var list<DerivedEdge> */
    public array $edges = [];

    public function __construct(private readonly SnapshotView $view) {}

    public function derive(): void
    {
        $sites = $this->view->firstEdgePerTargetLike(['%factory::create()', '%\proxy::%', '%\interceptor::%']);
        $classKeys = array_map(static fn(array $s): string => substr($s['dst_key'], 0, (int) strpos($s['dst_key'], '::')), $sites);
        $declared = $this->view->declared($classKeys);

        foreach ($sites as $site) {
            $separator = (int) strpos($site['dst_key'], '::');
            $classKey = substr($site['dst_key'], 0, $separator);
            if (isset($declared[$classKey])) {
                continue;
            }
            $classDisplay = substr($site['dst_display'], 0, (int) strpos($site['dst_display'], '::'));
            $method = substr($site['dst_display'], (int) strpos($site['dst_display'], '::') + 2, -2);

            if (str_ends_with($classKey, 'factory') && \strlen($classKey) > 7 && !str_ends_with($classKey, '\factory')) {
                $target = SymbolId::method(substr($classDisplay, 0, -7), '__construct');
                $via = 'generated factory (Magento code generation)';
            } elseif (str_ends_with($classKey, '\proxy')) {
                $target = SymbolId::method(substr($classDisplay, 0, -6), $method);
                $via = 'generated proxy (Magento code generation)';
            } elseif (str_ends_with($classKey, '\interceptor')) {
                $target = SymbolId::method(substr($classDisplay, 0, -12), $method);
                $via = 'generated interceptor (Magento code generation)';
            } else {
                continue;
            }
            $this->edges[] = new DerivedEdge(SymbolId::fromStored($site['dst_key'], $site['dst_display']), $target, 'generated', Strength::Inferred, $via, '*', $site['path'], $site['line']);
        }
    }
}
