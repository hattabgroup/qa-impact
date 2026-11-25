<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\TransientException;

/**
 * The SQLite connection for one index file, opened in WAL mode with foreign keys enforced.
 */
final class IndexDatabase
{
    public const string FILE_NAME = 'index.sqlite';

    private function __construct(
        public readonly \PDO $pdo,
        public readonly string $path,
    ) {}

    /**
     * Opens (creating if needed) the index in $directory and brings its schema up to date.
     */
    public static function open(string $directory): self
    {
        if (!\extension_loaded('pdo_sqlite')) {
            throw new InvalidInputException('The pdo_sqlite PHP extension is required for the index. Install it (e.g. `apt install php8.3-sqlite3`) or run QA Impact in its Docker image.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create the cache directory %s.', $directory));
        }

        $path = rtrim($directory, '/') . '/' . self::FILE_NAME;
        try {
            $pdo = new \PDO('sqlite:' . $path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_TIMEOUT => 10,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $pdo->exec('PRAGMA foreign_keys = ON');
        } catch (\PDOException $e) {
            throw new TransientException(\sprintf('Cannot open the index %s: %s', $path, $e->getMessage()), $e);
        }

        $database = new self($pdo, $path);
        (new Migrator())->migrate($database);

        return $database;
    }

    /**
     * Runs $work in a transaction; rolls back and rethrows on any failure.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<int|string, scalar|null> $params
     *
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll();
    }

    /**
     * @param array<int|string, scalar|null> $params
     *
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        /** @var array<string, mixed>|null */
        return false === $row ? null : $row;
    }

    /**
     * @param array<int|string, scalar|null> $params
     */
    public function scalar(string $sql, array $params = []): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchColumn();
    }

    /**
     * @param array<int|string, scalar|null> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }
}
