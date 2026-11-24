<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Creates throw-away directories (optionally initialised as Git repositories) for tests.
 * Stage 2 extends this into a commit-by-commit TempGitRepo builder.
 */
final class TempDirectory
{
    /** @var list<string> */
    private static array $created = [];

    public static function create(string $prefix = 'qa-impact-test-'): string
    {
        $base = rtrim(sys_get_temp_dir(), '/') . '/' . $prefix . bin2hex(random_bytes(6));
        if (!mkdir($base, 0o777, true) && !is_dir($base)) {
            throw new \RuntimeException('Cannot create temp dir ' . $base);
        }
        $real = realpath($base);
        \assert(false !== $real);
        self::$created[] = $real;

        return $real;
    }

    public static function createGitRepository(): string
    {
        $dir = self::create('qa-impact-repo-');
        $process = new Process(['git', 'init', '--quiet', $dir]);
        $process->mustRun();

        return $dir;
    }

    public static function cleanup(): void
    {
        foreach (self::$created as $dir) {
            self::remove($dir);
        }
        self::$created = [];
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                self::remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
