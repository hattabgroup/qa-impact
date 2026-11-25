<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento;

use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Magento\Derivation\DiDerivation;
use QaImpact\Adapter\Magento\Derivation\EntryPointDerivation;
use QaImpact\Adapter\Magento\Derivation\EventDerivation;
use QaImpact\Adapter\Magento\Derivation\GeneratedClassMapper;
use QaImpact\Adapter\Magento\Derivation\ModuleDiscovery;
use QaImpact\Adapter\Magento\Extractor\CrontabXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\DiXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\EventsXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\GraphqlSchemaExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleConfigExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\QueueConsumerXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\RegistrationExtractor;
use QaImpact\Adapter\Magento\Extractor\RoutesXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\WebapiXmlExtractor;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;

/**
 * Magento 2.4 (2.4.7, 2.4.8, 2.4.9). See docs/support-matrix.md for what is resolved, partial or
 * reported as unresolved.
 */
final class MagentoAdapter implements FrameworkAdapter
{
    public function id(): string
    {
        return 'magento';
    }

    public function version(): string
    {
        return '1';
    }

    public function fileExtractors(): array
    {
        return [
            new RegistrationExtractor(),
            new ModuleConfigExtractor(),
            new ModuleXmlExtractor(),
            new DiXmlExtractor(),
            new WebapiXmlExtractor(),
            new EventsXmlExtractor(),
            new CrontabXmlExtractor(),
            new RoutesXmlExtractor(),
            new QueueConsumerXmlExtractor(),
            new GraphqlSchemaExtractor(),
        ];
    }

    public function environmentFiles(): array
    {
        return [ModuleConfigExtractor::PATH];
    }

    public function derive(SnapshotView $view): DerivedFacts
    {
        $discovery = new ModuleDiscovery();
        $modules = $discovery->discover($view);
        if ([] === $modules->components) {
            return new DerivedFacts(issues: $discovery->issues === [] ? [] : array_values(array_filter($discovery->issues, static fn($i): bool => 'module_config_missing' !== $i->code)));
        }

        $di = new DiDerivation($view, $modules);
        $di->derive();
        $events = new EventDerivation($view, $modules, $di);
        $events->derive();
        $entryPoints = new EntryPointDerivation($view, $modules, $di);
        $entryPoints->derive();
        $generated = new GeneratedClassMapper($view);
        $generated->derive();

        return new DerivedFacts(
            [...$di->edges, ...$events->edges, ...$generated->edges],
            $entryPoints->entryPoints,
            $modules->components,
            [...$discovery->issues, ...$di->issues, ...$entryPoints->issues],
        );
    }
}
