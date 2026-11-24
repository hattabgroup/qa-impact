<?php

declare(strict_types=1);

namespace QaImpact\Config;

use QaImpact\Exception\InvalidInputException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;

/**
 * The Git repository being analysed. It is always resolved from an explicit
 * path (or the working directory), never from the tool's own installation directory.
 */
final readonly class TargetRepository
{
    private function __construct(
        public string $root,
        public string $requestedPath,
    ) {}

    /**
     * @param string $path absolute or relative to $cwd
     */
    public static function resolve(string $path, string $cwd): self
    {
        $absolute = self::absolutize($path, $cwd);
        $real = realpath($absolute);

        if (false === $real || !is_dir($real)) {
            throw self::notFound($path);
        }

        $process = new Process(['git', '-C', $real, 'rev-parse', '--show-toplevel'], env: ['LC_ALL' => 'C', 'GIT_CONFIG_NOSYSTEM' => '1']);
        $process->setTimeout(30);

        try {
            $process->run();
        } catch (ProcessStartFailedException $e) {
            throw new InvalidInputException('The git executable could not be started. Install Git and make sure it is on PATH.', $e);
        }

        $root = trim($process->getOutput());
        if (!$process->isSuccessful() || '' === $root) {
            throw self::notFound($path);
        }

        $realRoot = realpath($root);

        return new self(false === $realRoot ? $root : $realRoot, $path);
    }

    public static function absolutize(string $path, string $cwd): string
    {
        if ('' === $path) {
            return $cwd;
        }

        return str_starts_with($path, '/') ? $path : rtrim($cwd, '/') . '/' . $path;
    }

    private static function notFound(string $path): InvalidInputException
    {
        return new InvalidInputException(\sprintf('Target repository not found or not a Git repository: %s', $path));
    }
}
