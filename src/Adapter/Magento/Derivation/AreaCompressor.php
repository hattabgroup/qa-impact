<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Adapter\Magento\Area;

/**
 * Turns "effective value per area" into rows: a value effective in every area becomes one row with
 * area "*", any other value one row per area where it is effective.
 */
final class AreaCompressor
{
    /**
     * @template T
     *
     * @param array<string, array<string, T>> $perArea  area → key → value
     * @param callable(T): string             $identity values with the same identity are the same fact
     *
     * @return list<array{key: string, value: T, areas: list<string>}> ordered by key, then identity
     */
    public static function rows(array $perArea, callable $identity): array
    {
        $grouped = [];
        foreach (Area::AREAS as $area) {
            foreach ($perArea[$area] ?? [] as $key => $value) {
                $id = $identity($value);
                $grouped[(string) $key][$id]['value'] = $value;
                $grouped[(string) $key][$id]['areas'][] = $area;
            }
        }
        ksort($grouped, \SORT_STRING);

        $rows = [];
        foreach ($grouped as $key => $byIdentity) {
            ksort($byIdentity, \SORT_STRING);
            foreach ($byIdentity as $group) {
                $rows[] = [
                    'key' => $key,
                    'value' => $group['value'],
                    'areas' => \count($group['areas']) === \count(Area::AREAS) ? [Area::ALL] : $group['areas'],
                ];
            }
        }

        return $rows;
    }
}
