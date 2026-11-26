<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Exception\InvalidInputException;

/**
 * Forward-only schema migrations. Each file in schema/ is one version, applied in order
 * inside a transaction; meta.schema_version records the result.
 */
final class Migrator
{
    public const int SCHEMA_VERSION = 4;

    /** @var array<int, string> version → SQL file */
    private const array MIGRATIONS = [
        1 => '001_initial.sql',
        2 => '002_adapters.sql',
        3 => '003_unresolved_member.sql',
        4 => '004_vendor_partial.sql',
    ];

    public function migrate(IndexDatabase $database): void
    {
        $current = $this->currentVersion($database);

        if ($current > self::SCHEMA_VERSION) {
            throw new InvalidInputException(\sprintf(
                'The index %s was created by a newer QA Impact (schema %d; this version supports %d). Upgrade QA Impact, or use another --cache-dir.',
                $database->path,
                $current,
                self::SCHEMA_VERSION,
            ));
        }

        for ($version = $current + 1; $version <= self::SCHEMA_VERSION; ++$version) {
            $sql = file_get_contents(__DIR__ . '/schema/' . self::MIGRATIONS[$version]);
            if (false === $sql) {
                throw new \RuntimeException(\sprintf('Missing schema migration %s.', self::MIGRATIONS[$version]));
            }
            $database->transaction(static function () use ($database, $sql, $version): void {
                $database->pdo->exec($sql);
                $database->execute("INSERT INTO meta (key, value) VALUES ('schema_version', ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value", [(string) $version]);
            });
        }
    }

    private function currentVersion(IndexDatabase $database): int
    {
        $hasMeta = $database->scalar("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = 'meta'");
        if (0 === (int) $hasMeta) {
            return 0;
        }

        return (int) $database->scalar("SELECT value FROM meta WHERE key = 'schema_version'");
    }
}
