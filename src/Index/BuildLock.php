<?php

declare(strict_types=1);

namespace QaImpact\Index;

use QaImpact\Exception\TransientException;

/**
 * Exclusive writer lock on `<cache_dir>/index.lock` (flock). Readers do not lock: they only
 * see complete snapshots. The operating system releases the lock if the process dies.
 */
final class BuildLock
{
    public const string FILE_NAME = 'index.lock';

    /** @var resource|null */
    private $handle;

    private function __construct(private readonly string $path) {}

    public static function acquire(string $directory, float $timeoutSeconds): self
    {
        $lock = new self(rtrim($directory, '/') . '/' . self::FILE_NAME);
        $handle = fopen($lock->path, 'c');
        if (false === $handle) {
            throw new TransientException(\sprintf('Cannot open the index lock %s.', $lock->path));
        }

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (!flock($handle, \LOCK_EX | \LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                throw new TransientException(\sprintf(
                    'Another QA Impact process is writing the index in %s (waited %s s). Retry later, or raise --lock-timeout.',
                    $directory,
                    rtrim(rtrim(number_format($timeoutSeconds, 1, '.', ''), '0'), '.'),
                ));
            }
            usleep(100_000);
        }

        $lock->handle = $handle;

        return $lock;
    }

    public function release(): void
    {
        if (\is_resource($this->handle)) {
            flock($this->handle, \LOCK_UN);
            fclose($this->handle);
        }
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
