<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Builds throw-away Git repositories commit by commit.
 *
 * Commits are deterministic: fixed author/committer, a fixed clock that advances one
 * second per git invocation, and the user's Git config is ignored. The same sequence of calls
 * therefore yields the same commit SHAs on every machine, which keeps golden files stable.
 */
final class TempGitRepo
{
    private const int EPOCH = 1767225600; // 2026-01-01T00:00:00Z

    private int $clock = 0;

    private function __construct(public readonly string $path) {}

    public static function create(): self
    {
        $repo = new self(TempDirectory::create('qa-impact-git-'));
        $repo->git('init', '--quiet', '--initial-branch=main', '.');

        return $repo;
    }

    public function write(string $path, string $content): self
    {
        $full = $this->path . '/' . $path;
        if (!is_dir(\dirname($full))) {
            mkdir(\dirname($full), 0o777, true);
        }
        if (is_link($full)) {
            unlink($full);
        }
        file_put_contents($full, $content);

        return $this;
    }

    public function read(string $path): string
    {
        $content = file_get_contents($this->path . '/' . $path);
        \assert(false !== $content);

        return $content;
    }

    public function delete(string $path): self
    {
        unlink($this->path . '/' . $path);

        return $this;
    }

    public function move(string $from, string $to): self
    {
        $target = $this->path . '/' . $to;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o777, true);
        }
        rename($this->path . '/' . $from, $target);

        return $this;
    }

    public function chmod(string $path, int $mode): self
    {
        chmod($this->path . '/' . $path, $mode);

        return $this;
    }

    public function symlink(string $target, string $link): self
    {
        $full = $this->path . '/' . $link;
        if (file_exists($full) || is_link($full)) {
            unlink($full);
        }
        symlink($target, $full);

        return $this;
    }

    /** Stages a gitlink (submodule entry) without needing a real submodule repository. */
    public function addGitlink(string $path, string $commit): self
    {
        $this->git('update-index', '--add', '--cacheinfo', '160000,' . $commit . ',' . $path);

        return $this;
    }

    /**
     * Commits the working tree (or only what is staged) and returns the commit SHA.
     */
    public function commit(string $message, bool $stageAll = true): string
    {
        if ($stageAll) {
            $this->git('add', '--all');
        }
        $this->git('commit', '--quiet', '--allow-empty', '--no-verify', '-m', $message);

        return $this->head();
    }

    public function head(): string
    {
        return trim($this->git('rev-parse', 'HEAD'));
    }

    public function tag(string $name): self
    {
        $this->git('tag', $name);

        return $this;
    }

    public function branch(string $name, ?string $startPoint = null): self
    {
        $this->git('branch', $name, ...(null === $startPoint ? [] : [$startPoint]));

        return $this;
    }

    public function checkout(string $name): self
    {
        $this->git('checkout', '--quiet', $name);

        return $this;
    }

    /** Creates a merge commit (always, even when a fast-forward is possible). */
    public function merge(string $revision, string $message): string
    {
        $this->git('merge', '--quiet', '--no-ff', '--no-edit', '-m', $message, $revision);

        return $this->head();
    }

    /** Clones this repository through file:// so --depth is honoured. */
    public function shallowClone(int $depth, ?string $branch = null, bool $singleBranch = true): self
    {
        $clone = new self(TempDirectory::create('qa-impact-clone-'));
        $args = ['clone', '--quiet', '--depth=' . $depth, $singleBranch ? '--single-branch' : '--no-single-branch'];
        if (null !== $branch) {
            $args[] = '--branch=' . $branch;
        }
        $clone->gitIn(\dirname($clone->path), ...[...$args, 'file://' . $this->path, $clone->path]);

        return $clone;
    }

    public function git(string ...$args): string
    {
        return $this->gitIn($this->path, ...$args);
    }

    private function gitIn(string $cwd, string ...$args): string
    {
        $time = (self::EPOCH + $this->clock++) . ' +0000';
        $process = new Process(['git', ...$args], $cwd, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'QA Impact Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.invalid',
            'GIT_AUTHOR_DATE' => $time,
            'GIT_COMMITTER_NAME' => 'QA Impact Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.invalid',
            'GIT_COMMITTER_DATE' => $time,
            'LC_ALL' => 'C',
        ]);
        $process->setTimeout(60);
        $process->mustRun();

        return $process->getOutput();
    }
}
