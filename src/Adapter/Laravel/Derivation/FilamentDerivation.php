<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\Derived\EntryPoint;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\SourceLocation;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Filament at the "Detected" level (v0.2 stage L7.2). What each panel serves (FilamentPanels) is an
 * entry point, `ep:filament:<panel>:<FQCN>`: its resources, pages, widgets and clusters, and each
 * resource's pages, relation managers and widgets. The entry point targets the class, so a change in
 * any of the class's methods reaches it (forms and tables are not traced deeper).
 *
 * - `filament_resource`: a resource page → its resource, with the Creates role: the page shows the
 *   resource's form and table, so a change in any member of the resource, or in what one calls,
 *   reaches every page of the resource.
 *
 * A class the snapshot doesn't declare (Filament's own `Dashboard` or `Login`) is not an entry point:
 * no change in the repository reaches it.
 */
final class FilamentDerivation
{
    public const string KIND = 'filament';
    public const string RESOURCE = 'filament_resource';

    private const array NOUNS = ['resources' => 'resource', 'pages' => 'page', 'widgets' => 'widget', 'clusters' => 'cluster', 'relations' => 'relation manager'];

    public static function derive(SnapshotView $view, FilamentPanels $panels): DerivedFacts
    {
        /** @var array<string, EntryPoint> $entryPoints */
        $entryPoints = [];
        /** @var array<string, DerivedEdge> $edges */
        $edges = [];
        foreach ($panels->panels as $panel) {
            foreach ($panel['members'] as $member) {
                if (null !== $member['location']) {
                    $via = \sprintf('%s of the %s panel, %s', self::NOUNS[$member['kind']] ?? $member['kind'], $panel['id'], $member['via']);
                    self::entryPoint($entryPoints, $view, $panel['id'], $member['class'], $via, $member['location']);
                }
                foreach ($member['parts'] as $part) {
                    $short = substr($member['class'], (int) strrpos('\\' . $member['class'], '\\'));
                    $via = match ($part['kind']) {
                        'pages' => \sprintf("%s page '%s' of %s, %s", $panel['id'], $part['name'], $short, $part['path']),
                        default => \sprintf('%s %s of %s', $panel['id'], self::NOUNS[$part['kind']], $short),
                    };
                    self::entryPoint($entryPoints, $view, $panel['id'], $part['class'], $via, $part['location']);
                    if ('pages' === $part['kind']) {
                        $edge = new DerivedEdge(SymbolId::classLike($part['class']), SymbolId::classLike($member['class']), self::RESOURCE, Strength::Proven, \sprintf("'%s' => %s::route('%s')", $part['name'], substr($part['class'], (int) strrpos('\\' . $part['class'], '\\')), $part['path']), '*', $part['declared'][0], $part['declared'][1]);
                        $edges[$edge->source->key . "\0" . $edge->target->key] ??= $edge;
                    }
                }
            }
        }
        ksort($entryPoints, \SORT_STRING);
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), array_values($entryPoints), [], $panels->issues);
    }

    /**
     * @param array<string, EntryPoint> $entryPoints
     * @param array{string, int}         $location
     */
    private static function entryPoint(array &$entryPoints, SnapshotView $view, string $panel, string $class, string $via, array $location): void
    {
        $id = \sprintf('ep:%s:%s:%s', self::KIND, $panel, $class);
        $entryPoints[$id] ??= new EntryPoint($id, self::KIND, '*', SymbolId::classLike($class), Strength::Proven, $via, '', new SourceLocation($view->commit, $location[0], $location[1]));
    }
}
