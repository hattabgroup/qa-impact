<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento;

use QaImpact\Adapter\AdapterFiles;
use QaImpact\Adapter\Magento\Derivation\WidgetDerivation;
use QaImpact\Index\Derived\Component;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexReader;
use QaImpact\Index\Snapshot;
use QaImpact\Php\SymbolId;

/**
 * Magento's file rules: where module code lives, which files are templates and scripts rather than
 * configuration, and what a module's or theme's view files are.
 */
final class MagentoFiles implements AdapterFiles
{
    private const array CODE_DIRECTORIES = ['app/code/', 'app/design/', 'app/i18n/', 'lib/internal/'];

    private const array EXTENSIONS = ['phtml', 'xml', 'graphqls', 'json', 'js', 'html', 'less', 'css'];

    private const array EXCLUDES = [
        'generated/', 'var/', 'pub/static/', 'pub/media/', 'node_modules/', 'dev/tests/',
        'vendor/*/*/Test/', 'vendor/*/*/tests/', 'vendor/bin/',
        // Sources Magento's Composer installer copies into the project root (setup/, app/etc/di.xml …).
        'vendor/magento/magento2-base/', 'vendor/magento/magento2-ee-base/',
    ];

    /** Front-end edges a widget's template reaches its scripts and templates through. */
    private const array WIDGET_PATH = [WidgetDerivation::KIND, 'template', 'js_component', 'js_dependency', 'requirejs_mixin', 'ko_template'];

    public function indexedExtensions(): array
    {
        return self::EXTENSIONS;
    }

    public function defaultExcludes(): array
    {
        return self::EXCLUDES;
    }

    /** XML, GraphQL schemas, requirejs-config.js, and the registration.php files that tell which module owns which directory. */
    public function isVendorConfiguration(string $path): bool
    {
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        return 'xml' === $extension || 'graphqls' === $extension || \in_array(basename($path), ['registration.php', 'requirejs-config.js'], true);
    }

    public function notPhpSuffixes(): array
    {
        return [];
    }

    public function codeDirectories(): array
    {
        return self::CODE_DIRECTORIES;
    }

    /** Read for the blocks and scripts it loads, a template or a script is not configuration; requirejs-config.js is. */
    public function isComponentLevel(string $path, Component $owner): bool
    {
        $lower = strtolower($path);

        return str_ends_with($lower, '.phtml') || (str_ends_with($lower, '.js') && 'requirejs-config.js' !== basename($path));
    }

    /** Templates, layout and scripts of a module are `module_level` files, as in result schema 1.1. */
    public function isView(string $path): bool
    {
        return false;
    }

    /** Magento's configuration is traced (the XML extractors), so no file is untraced as a whole. */
    public function untracedFile(string $path): ?string
    {
        return null;
    }

    /**
     * View files are templates, layout, JavaScript, styles and UI components of a module's `view/`
     * or of a theme's `web/` and `<Vendor_Module>/` folders. Such a file is shown by some page or
     * admin screen; when the trace cannot say which, the report must not read as "nothing to test".
     */
    public function untracedViewFile(IndexReader $reader, Snapshot $snapshot, string $path, ?Component $owner): ?string
    {
        if (null === $owner) {
            return null;
        }
        $relative = substr($path, \strlen($owner->root) + 1);
        // A theme's view files are its `web/` and `<Vendor_Module>/` folders (not i18n/, etc/, media/ …).
        $view = 'theme' === $owner->type ? 1 === preg_match('#^(web/|[A-Za-z0-9]+_[A-Za-z0-9]+/)#', $relative) : 'module' === $owner->type && str_starts_with($relative, 'view/');
        if (!$view) {
            return null;
        }
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $widget = $owner->isActive() ? self::widgetOf($reader, $snapshot, SymbolId::file($path)->key) : null;
        if (null !== $widget) {
            $what = (SymbolId::file($path)->key === $widget->target->key ? 'it is the ' : 'it is loaded by the ') . $widget->via;

            return \sprintf('Changed view file reaches no entry point: %s. Editors place widgets in CMS pages, CMS blocks or widget instances, which are in the database. Test the pages that show this widget.', $what);
        }
        $what = match (true) {
            !$owner->isActive() => \sprintf('it belongs to %s, which is not enabled or not in use', $owner->name),
            'phtml' === $extension => 'no layout file, block class or other template the index knows renders this template',
            str_contains($relative, '/layout/') && 'xml' === $extension => 'no page loads this layout file',
            str_contains($relative, '/ui_component/') => \sprintf('no layout file the index knows loads this UI component (<uiComponent name="%s"/>); one loaded by another UI component or by PHP is not traced', basename($path, '.xml')),
            \in_array($extension, ['less', 'css'], true) && 1 === preg_match('#(^|/)_?email[^/]*$#', $path) => 'e-mail styles are compiled into transactional e-mails, not pages. Send the e-mails that use them',
            'js' === $extension => 'no template, layout file or RequireJS configuration the index knows loads this script',
            'html' === $extension => 'no layout file or script the index knows uses this Knockout template',
            \in_array($extension, ['less', 'css', 'scss'], true) => 'no theme style source and no <head> asset the index knows includes these styles',
            default => 'this kind of view file is not traced to pages',
        };

        return \sprintf('Changed view file reaches no entry point: %s. Find the pages or admin screens that show it and test them by hand.', $what);
    }

    /**
     * The widget whose template renders a file, directly or through the scripts and templates it
     * loads (a few front-end edges back), or null.
     */
    private static function widgetOf(IndexReader $reader, Snapshot $snapshot, string $key): ?IndexedEdge
    {
        $queue = [$key];
        $seen = [$key => true];
        for ($i = 0; $i < \count($queue) && $i < 50; ++$i) {
            foreach ($reader->callersOf($snapshot, $queue[$i], self::WIDGET_PATH) as $edge) {
                if (WidgetDerivation::KIND === $edge->kind) {
                    return $edge;
                }
                if (str_starts_with($edge->source->key, 'file:') && !isset($seen[$edge->source->key])) {
                    $seen[$edge->source->key] = true;
                    $queue[] = $edge->source->key;
                }
            }
        }

        return null;
    }
}
