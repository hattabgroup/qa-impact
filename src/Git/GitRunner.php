<?php

declare(strict_types=1);

namespace QaImpact\Git;

use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\TransientException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs read-only git commands against one repository with a controlled environment.
 *
 * Determinism comes from pinning every output-affecting option on the command line
 * (callers pass them explicitly), not from ignoring the user's Git config: global and
 * system config must still apply so settings such as safe.directory keep working in CI.
 */
final class GitRunner
{
    public const float DEFAULT_TIMEOUT = 300.0;

    /**
     * Environment for every git invocation. `false` unsets a variable inherited from the caller.
     *
     * @var array<string, string|false>
     */
    private const array ENV = [
        'LC_ALL' => 'C',
        'LANG' => 'C',
        'GIT_PAGER' => 'cat',
        'GIT_TERMINAL_PROMPT' => '0',
        'GIT_OPTIONAL_LOCKS' => '0',   // never take the index lock or refresh the index
        'GIT_NO_LAZY_FETCH' => '1',    // never fetch missing objects from a promisor remote
        'GIT_EXTERNAL_DIFF' => false,
        // When the tool is started from a git hook these point at the *calling* repository.
        'GIT_DIR' => false,
        'GIT_WORK_TREE' => false,
        'GIT_INDEX_FILE' => false,
        'GIT_OBJECT_DIRECTORY' => false,
        'GIT_ALTERNATE_OBJECT_DIRECTORIES' => false,
        'GIT_NAMESPACE' => false,
        'GIT_COMMON_DIR' => false,
    ];

    public function __construct(
        public readonly string $directory,
        private readonly float $timeout = self::DEFAULT_TIMEOUT,
    ) {}

    /**
     * The complete environment for a git child process (for callers that use proc_open directly).
     *
     * @return array<string, string>
     */
    public static function environment(): array
    {
        $env = getenv();
        foreach (self::ENV as $name => $value) {
            if (false === $value) {
                unset($env[$name]);
            } else {
                $env[$name] = $value;
            }
        }

        return $env;
    }

    /**
     * Runs git and returns the result, whatever the exit code.
     *
     * @param list<string> $args arguments after `git`
     */
    public function run(array $args): GitResult
    {
        $process = new Process(
            ['git', '--no-pager', '-C', $this->directory, '-c', 'core.quotepath=off', ...$args],
            env: self::ENV,
            timeout: $this->timeout,
        );

        try {
            $process->run();
        } catch (ProcessStartFailedException $e) {
            throw new InvalidInputException('The git executable could not be started. Install Git and make sure it is on PATH.', $e);
        } catch (ProcessTimedOutException $e) {
            throw new TransientException(\sprintf('git %s timed out after %d seconds.', implode(' ', $args), (int) $this->timeout), $e);
        }

        $exitCode = $process->getExitCode() ?? 1;
        $stderr = $process->getErrorOutput();

        if (0 !== $exitCode && str_contains($stderr, 'detected dubious ownership')) {
            throw new InvalidInputException(\sprintf(
                'Git refuses to read %s because it is owned by another user. If you trust it, run: git config --global --add safe.directory %s',
                $this->directory,
                $this->directory,
            ));
        }

        return new GitResult($args, $exitCode, $process->getOutput(), $stderr);
    }

    /**
     * Runs git and returns stdout; any non-zero exit code throws.
     *
     * @param list<string> $args
     */
    public function mustRun(array $args): string
    {
        $result = $this->run($args);
        if (!$result->isSuccessful()) {
            throw new GitCommandException($result);
        }

        return $result->stdout;
    }
}
