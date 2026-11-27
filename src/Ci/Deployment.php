<?php

declare(strict_types=1);

namespace QaImpact\Ci;

use QaImpact\Impact\Seed;

/**
 * A deployed range split by delivery (merge request, merged branch, direct pushes). Each delivery
 * lists the entry points and scenarios that its own files lead to: an entry point reached from a
 * seed in a file the delivery changed belongs to that delivery. A file several deliveries changed
 * counts for each of them.
 */
final readonly class Deployment
{
    /**
     * @param list<Delivery> $deliveries
     */
    public function __construct(
        public ?string $environment,
        public array $deliveries,
    ) {}

    /**
     * @param list<Seed>                 $seeds
     * @param list<array<string, mixed>> $entryPoints JSON rows (`paths[].seed`)
     * @param list<array<string, mixed>> $scenarios   JSON rows (`matched_by[].finding`, `matched_by[].seed`)
     * @param list<string>               $uncovered   entry point ids
     * @param list<string>               $untraced    changed view files that reach no entry point
     *
     * @return array<string, mixed>
     */
    public function toArray(array $seeds, array $entryPoints, array $scenarios, array $uncovered, array $untraced = []): array
    {
        $seedsByPath = [];
        foreach ($seeds as $seed) {
            $seedsByPath[$seed->location->path][$seed->id] = true;
        }
        /** @var array<string, array<string, true>> $entryPointsBySeed */
        $entryPointsBySeed = [];
        foreach ($entryPoints as $row) {
            foreach (\is_array($row['paths'] ?? null) ? $row['paths'] : [] as $path) {
                if (\is_array($path) && \is_string($path['seed'] ?? null) && \is_string($row['id'] ?? null)) {
                    $entryPointsBySeed[$path['seed']][$row['id']] = true;
                }
            }
        }

        $rows = [];
        foreach ($this->deliveries as $delivery) {
            $own = [];
            foreach ($delivery->files as $file) {
                $own += $seedsByPath[$file] ?? [];
            }
            $reached = [];
            foreach (array_keys($own) as $seed) {
                $reached += $entryPointsBySeed[$seed] ?? [];
            }
            $matched = [];
            foreach ($scenarios as $scenario) {
                foreach (\is_array($scenario['matched_by'] ?? null) ? $scenario['matched_by'] : [] as $match) {
                    if (\is_array($match) && (isset($reached[(string) ($match['finding'] ?? '')]) || isset($own[(string) ($match['seed'] ?? '')]))) {
                        $matched[(string) $scenario['id']] = true;
                    }
                }
            }
            $ids = array_map('strval', array_keys($reached));
            sort($ids, \SORT_STRING);
            $rows[] = [
                'id' => $delivery->id,
                'merge_request' => $delivery->mergeRequest,
                'branch' => $delivery->branch,
                'title' => $delivery->title,
                'commits' => $delivery->commits,
                'files' => $delivery->files,
                'entry_points' => $ids,
                // In the order of the scenarios table (priority, strength, id).
                'scenarios' => array_values(array_filter(array_map(static fn(array $s): string => (string) $s['id'], $scenarios), static fn(string $id): bool => isset($matched[$id]))),
                'uncovered_entry_points' => array_values(array_intersect($uncovered, $ids)),
                // Files of this delivery the analysis cannot trace to a page: QA checks them by hand.
                'untraced_view_files' => array_values(array_intersect($delivery->files, $untraced)),
            ];
        }

        return ['environment' => $this->environment, 'deliveries' => $rows];
    }
}
