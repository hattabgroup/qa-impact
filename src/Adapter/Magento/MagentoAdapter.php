<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento;

use QaImpact\Adapter\AdapterDescriptor;
use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Magento\Derivation\DiDerivation;
use QaImpact\Adapter\Magento\Derivation\EntryPointDerivation;
use QaImpact\Adapter\Magento\Derivation\EventDerivation;
use QaImpact\Adapter\Magento\Derivation\FrontendDerivation;
use QaImpact\Adapter\Magento\Derivation\GeneratedClassMapper;
use QaImpact\Adapter\Magento\Derivation\LayoutDerivation;
use QaImpact\Adapter\Magento\Derivation\ModuleDiscovery;
use QaImpact\Adapter\Magento\Derivation\RequireJsResolver;
use QaImpact\Adapter\Magento\Derivation\TemplateDerivation;
use QaImpact\Adapter\Magento\Derivation\TemplateResolver;
use QaImpact\Adapter\Magento\Derivation\WidgetDerivation;
use QaImpact\Adapter\Magento\Extractor\ConsoleCommandExtractor;
use QaImpact\Adapter\Magento\Extractor\CrontabXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\DiXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\EventsXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\FrontendComponentExtractor;
use QaImpact\Adapter\Magento\Extractor\GraphqlSchemaExtractor;
use QaImpact\Adapter\Magento\Extractor\JsModuleExtractor;
use QaImpact\Adapter\Magento\Extractor\LayoutXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleConfigExtractor;
use QaImpact\Adapter\Magento\Extractor\ModuleXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\PhpJsLayoutExtractor;
use QaImpact\Adapter\Magento\Extractor\PhpTemplateExtractor;
use QaImpact\Adapter\Magento\Extractor\PhtmlBlockExtractor;
use QaImpact\Adapter\Magento\Extractor\QueueConsumerXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\RegistrationExtractor;
use QaImpact\Adapter\Magento\Extractor\RequireJsConfigExtractor;
use QaImpact\Adapter\Magento\Extractor\RoutesXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\UiComponentXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\WebapiXmlExtractor;
use QaImpact\Adapter\Magento\Extractor\WidgetXmlExtractor;
use QaImpact\Adapter\RepositoryTree;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Php\SymbolId;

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
        return '5';
    }

    /**
     * A Magento project has app/etc/config.php or bin/magento; a module or theme repository has a
     * registration.php that calls ComponentRegistrar::register.
     */
    public function detect(RepositoryTree $tree): bool
    {
        if ($tree->has('app/etc/config.php') || $tree->has('bin/magento')) {
            return true;
        }
        foreach ($tree->paths() as $path) {
            if ('registration.php' === basename($path) && str_contains((string) $tree->read($path), 'ComponentRegistrar::register')) {
                return true;
            }
        }

        return false;
    }

    public function descriptor(): AdapterDescriptor
    {
        return MagentoDescriptor::create();
    }

    public function files(): AdapterFiles
    {
        return new MagentoFiles();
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
            new LayoutXmlExtractor(),
            new UiComponentXmlExtractor(),
            new PhpTemplateExtractor(),
            new ConsoleCommandExtractor(),
            new PhpJsLayoutExtractor(),
            new PhtmlBlockExtractor(),
            new FrontendComponentExtractor(),
            new RequireJsConfigExtractor(),
            new JsModuleExtractor(),
            new WidgetXmlExtractor(),
        ];
    }

    public function frameworkDispatchedMethods(): array
    {
        return [
            // Observers run for the events events.xml binds them to (event:<name> edges).
            SymbolId::method('Magento\\Framework\\Event\\ObserverInterface', 'execute')->key,
            // Resolvers run for the fields schema.graphqls binds them to (ep:graphql:<Type>.<field>).
            SymbolId::method('Magento\\Framework\\GraphQl\\Query\\ResolverInterface', 'resolve')->key,
            SymbolId::method('Magento\\Framework\\GraphQl\\Query\\Resolver\\BatchResolverInterface', 'resolve')->key,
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
        $templateFiles = new TemplateResolver($view, $modules);
        $phpTemplates = new TemplateDerivation($view, $modules, $templateFiles);
        $phpTemplates->derive();
        $layout = new LayoutDerivation($view, $modules, $di, $templateFiles, $phpTemplates);
        $layout->derive();
        $frontend = new FrontendDerivation($view, new RequireJsResolver($view, $modules), $templateFiles, $layout);
        $frontend->derive();
        $widgets = new WidgetDerivation($view, $modules, $templateFiles);
        $widgets->derive();
        $generated = new GeneratedClassMapper($view);
        $generated->derive();

        return new DerivedFacts(
            [...$di->edges, ...$events->edges, ...$generated->edges, ...$layout->edges, ...$phpTemplates->edges, ...$frontend->edges, ...$widgets->edges],
            [...$entryPoints->entryPoints, ...$layout->entryPoints],
            $modules->components,
            [...$discovery->issues, ...$di->issues, ...$entryPoints->issues],
        );
    }
}
