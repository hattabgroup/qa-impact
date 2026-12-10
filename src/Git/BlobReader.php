<?php

declare(strict_types=1);

namespace QaImpact\Git;

use QaImpact\Exception\InvalidInputException;

/**
 * Reads file contents at any revision through one long-lived `git cat-file --batch`
 * process. Nothing is checked out and the working tree is never touched.
 *
 * Object names are either a full blob SHA (as recorded in a FileChange) or "<rev>:<path>".
 */
final class BlobReader
{
    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $stdin;

    /** @var resource|null */
    private $stdout;

    /**
     * @param array<string, string> $outsideGit blob SHA → absolute path of contents Git does not have (see ChangeSet::$outsideGit)
     */
    public function __construct(
        private readonly string $repositoryRoot,
        private readonly array $outsideGit = [],
    ) {}

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return string|null the blob content, or null when the object does not exist or is not a blob
     */
    public function read(string $object): ?string
    {
        if ('' === $object || str_contains($object, "\n") || str_contains($object, "\0")) {
            throw new \InvalidArgumentException('Object names for git cat-file --batch must be non-empty and contain no newline or NUL.');
        }

        if (isset($this->outsideGit[$object])) {
            $content = @file_get_contents($this->outsideGit[$object]);

            return false === $content ? null : $content;
        }

        [$stdin, $stdout] = $this->pipes();

        if (false === fwrite($stdin, $object . "\n") || !fflush($stdin)) {
            $this->fail('could not write to git cat-file');
        }

        $header = fgets($stdout);
        if (false === $header) {
            $this->fail('git cat-file ended unexpectedly');
        }
        $header = rtrim($header, "\n");

        // "<name> missing" / "<name> ambiguous" (the name itself may contain spaces).
        if (str_ends_with($header, ' missing') || str_ends_with($header, ' ambiguous')) {
            return null;
        }

        if (1 !== preg_match('/^([0-9a-f]{40}(?:[0-9a-f]{24})?) (\w+) (\d+)$/', $header, $m)) {
            $this->fail(\sprintf('unexpected git cat-file header "%s"', $header));
        }
        $size = (int) $m[3];

        $content = '';
        while (\strlen($content) < $size) {
            $chunk = fread($stdout, max(1, min(1 << 20, $size - \strlen($content))));
            if (false === $chunk || ('' === $chunk && feof($stdout))) {
                $this->fail('git cat-file ended in the middle of an object');
            }
            $content .= $chunk;
        }
        fread($stdout, 1); // the LF that terminates every object

        return 'blob' === $m[2] ? $content : null;
    }

    public function close(): void
    {
        if (\is_resource($this->stdin)) {
            fclose($this->stdin);
        }
        if (\is_resource($this->stdout)) {
            fclose($this->stdout);
        }
        if (\is_resource($this->process)) {
            proc_close($this->process);
        }
        $this->process = $this->stdin = $this->stdout = null;
    }

    /**
     * @return array{resource, resource}
     */
    private function pipes(): array
    {
        if (\is_resource($this->process) && \is_resource($this->stdin) && \is_resource($this->stdout)) {
            return [$this->stdin, $this->stdout];
        }

        $process = proc_open(
            ['git', '--no-pager', '-C', $this->repositoryRoot, 'cat-file', '--batch'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            GitRunner::environment(),
        );
        if (false === $process) {
            throw new InvalidInputException('The git executable could not be started. Install Git and make sure it is on PATH.');
        }

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];

        return [$pipes[0], $pipes[1]];
    }

    private function fail(string $reason): never
    {
        $this->close();

        throw new \RuntimeException(\sprintf('Reading objects from %s failed: %s.', $this->repositoryRoot, $reason));
    }
}
