<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * Keeps the N most recently used complete snapshots and deletes everything else: older snapshots,
 * interrupted builds, and fact sets no remaining snapshot references. Callers must hold the BuildLock.
 */
final class GarbageCollector
{
    public function __construct(private readonly IndexDatabase $database) {}

    /**
     * @return array{snapshots: int, fact_sets: int, kept: int}
     */
    public function collect(int $keep, bool $vacuum = false): array
    {
        $result = $this->database->transaction(function () use ($keep): array {
            $kept = array_map(
                static fn(array $row): int => (int) $row['id'],
                $this->database->all("SELECT id FROM snapshot WHERE status = 'complete' ORDER BY last_used_at DESC, id DESC LIMIT ?", [max(0, $keep)]),
            );
            // (`NOT IN (NULL)` would match nothing, so "keep none" needs its own statement.)
            $snapshots = [] === $kept
                ? $this->database->execute('DELETE FROM snapshot')
                : $this->database->execute('DELETE FROM snapshot WHERE id NOT IN (' . implode(', ', array_fill(0, \count($kept), '?')) . ')', $kept);
            $factSets = $this->database->execute(
                'DELETE FROM fact_set WHERE id NOT IN (SELECT fact_set_id FROM snapshot_file WHERE fact_set_id IS NOT NULL)
                 AND id NOT IN (SELECT fact_set_id FROM snapshot_derived)',
            );

            return ['snapshots' => $snapshots, 'fact_sets' => $factSets, 'kept' => \count($kept)];
        });

        if ($vacuum) {
            $this->database->pdo->exec('VACUUM');
        }

        return $result;
    }
}
