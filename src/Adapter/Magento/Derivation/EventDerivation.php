<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Effective observers per area: `event:<name>` → `Observer::execute()`. Dispatch sites
 * (`->dispatch('<name>')`) are per-file PHP edges into the same `event:<name>` pseudo-symbol.
 */
final class EventDerivation
{
    /** @var list<DerivedEdge> */
    public array $edges = [];

    public function __construct(
        private readonly SnapshotView $view,
        private readonly ModuleMap $modules,
        private readonly DiDerivation $di,
    ) {}

    public function derive(): void
    {
        $declarations = Declaration::inMergeOrder($this->view->configFacts(['observer']), $this->modules, 'events.xml');
        /** @var array<string, array<string, array{event: string, name: string, instance: string, disabled: bool, decl: Declaration, last: Declaration}>> $perArea */
        $perArea = Declaration::effectivePerArea(
            $declarations,
            static fn(Declaration $d): ?string => '' === $d->fact->name ? null : $d->fact->subject . "\0" . $d->fact->name,
            static function (?array $previous, Declaration $d): array {
                $merged = $previous ?? ['event' => $d->fact->subject, 'name' => $d->fact->name, 'instance' => '', 'disabled' => false, 'decl' => $d, 'last' => $d];
                $merged['last'] = $d;
                if ('' !== $d->fact->value) {
                    $merged['instance'] = $d->fact->value;
                    $merged['decl'] = $d;
                }
                if (\array_key_exists('disabled', $d->fact->data)) {
                    $merged['disabled'] = true === $d->fact->data['disabled'];
                }

                return $merged;
            },
            Area::AREAS,
        );

        $effective = [];
        foreach ($perArea as $area => $observers) {
            foreach ($observers as $key => $observer) {
                if (!$observer['disabled'] && '' !== $observer['instance']) {
                    $effective[$area][$key] = $observer;
                }
            }
        }

        foreach (AreaCompressor::rows($effective, static fn(array $o): string => $o['instance'] . "\0" . DiDerivation::declarationId($o['decl']) . "\0" . DiDerivation::declarationId($o['last'])) as ['value' => $observer, 'areas' => $areas]) {
            $d = $observer['decl'];
            foreach ($areas as $area) {
                [$class, $virtual] = $this->di->resolveClass($observer['instance'], $area);
                $via = 'observer ' . $observer['name'] . (null === $virtual ? '' : ' (' . $virtual . ')');
                $this->edges[] = new DerivedEdge(SymbolId::event($observer['event']), SymbolId::method($class, 'execute'), 'observer', Strength::Proven, DiDerivation::inherited($via, $observer['last'], $area), $area, $d->path, $d->fact->line);
            }
        }
    }
}
