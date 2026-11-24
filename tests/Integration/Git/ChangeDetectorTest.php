<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Git;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Change\ChangeSet;
use QaImpact\Change\ChangeStatus;
use QaImpact\Change\ComparisonMode;
use QaImpact\Change\FileChange;
use QaImpact\Change\FileKind;
use QaImpact\Change\LineRange;
use QaImpact\Cli\ExitCode;
use QaImpact\Exception\HistoryUnavailableException;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\ChangeDetector;
use QaImpact\Git\DiffParser;
use QaImpact\Git\GitRunner;
use QaImpact\Git\RevisionResolver;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[CoversClass(ChangeDetector::class)]
#[CoversClass(RevisionResolver::class)]
#[CoversClass(GitRunner::class)]
#[CoversClass(DiffParser::class)]
#[CoversClass(ChangeSet::class)]
final class ChangeDetectorTest extends TestCase
{
    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testAddEditDeleteRenameAndRenameWithEdit(): void
    {
        $repo = TempGitRepo::create()
            ->write('edit.txt', self::lines(1, 10))
            ->write('delete.txt', "bye\n")
            ->write('src/Price.php', self::lines(1, 20))
            ->write('pure/Moved.php', self::lines(100, 110));
        $base = $repo->commit('base');

        $repo->write('edit.txt', str_replace("line 5\n", "line five\n", self::lines(1, 10)) . "line 11\n")
            ->write('added.txt', "hello\nworld\n")
            ->delete('delete.txt')
            ->move('src/Price.php', 'src/Pricing/Price.php')
            ->write('src/Pricing/Price.php', str_replace("line 15\n", "line fifteen\n", self::lines(1, 20)))
            ->move('pure/Moved.php', 'pure/Renamed.php');
        $head = $repo->commit('head');

        $changes = $this->detector($repo)->explicit($base, $head);
        $files = self::byPath($changes);

        self::assertSame(ComparisonMode::Explicit, $changes->mode);
        self::assertSame($base, $changes->base->commit);
        self::assertSame($head, $changes->head->commit);
        self::assertSame(['added.txt', 'delete.txt', 'edit.txt', 'pure/Renamed.php', 'src/Pricing/Price.php'], array_keys($files));

        $added = $files['added.txt'];
        self::assertSame(ChangeStatus::Added, $added->status);
        self::assertNull($added->oldPath);
        self::assertSame([], $added->oldRanges());
        self::assertEquals([new LineRange(1, 2)], $added->newRanges());
        self::assertSame(2, $added->addedLines);

        $deleted = $files['delete.txt'];
        self::assertSame(ChangeStatus::Deleted, $deleted->status);
        self::assertNull($deleted->newPath);
        self::assertNull($deleted->newBlob);
        self::assertEquals([new LineRange(1, 1)], $deleted->oldRanges());
        self::assertSame([], $deleted->newRanges());

        $edited = $files['edit.txt'];
        self::assertSame(ChangeStatus::Modified, $edited->status);
        self::assertEquals([new LineRange(5, 5)], $edited->oldRanges());
        self::assertEquals([new LineRange(5, 5), new LineRange(11, 11)], $edited->newRanges());
        self::assertSame(10, $edited->hunks[1]->oldStart, 'pure insertion keeps its old-side anchor (after line 10)');
        self::assertSame(0, $edited->hunks[1]->oldLines);

        $pure = $files['pure/Renamed.php'];
        self::assertSame(ChangeStatus::Renamed, $pure->status);
        self::assertSame('pure/Moved.php', $pure->oldPath);
        self::assertSame(100, $pure->similarity);
        self::assertSame([], $pure->hunks);

        $renamedEdited = $files['src/Pricing/Price.php'];
        self::assertSame(ChangeStatus::Renamed, $renamedEdited->status);
        self::assertSame('src/Price.php', $renamedEdited->oldPath);
        self::assertGreaterThanOrEqual(50, $renamedEdited->similarity);
        self::assertLessThan(100, $renamedEdited->similarity);
        self::assertEquals([new LineRange(15, 15)], $renamedEdited->oldRanges());
        self::assertEquals([new LineRange(15, 15)], $renamedEdited->newRanges());
        self::assertNotNull($renamedEdited->oldBlob);
        self::assertNotNull($renamedEdited->newBlob);
    }

    public function testEmptyDiffBetweenIdenticalRevisions(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $sha = $repo->commit('only');
        $repo->tag('v1');

        $changes = $this->detector($repo)->explicit('v1', 'HEAD');

        self::assertTrue($changes->isEmpty());
        self::assertSame($sha, $changes->base->commit);
        self::assertSame($sha, $changes->head->commit);
    }

    public function testEmptyDiffBetweenDifferentCommitsWithSameTree(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $base = $repo->commit('one');
        $head = $repo->commit('empty commit');

        self::assertNotSame($base, $head);
        self::assertTrue($this->detector($repo)->explicit($base, $head)->isEmpty());
    }

    public function testBinaryModeChangeTypeChangeAndSubmodule(): void
    {
        $repo = TempGitRepo::create()
            ->write('run.sh', "echo hi\n")
            ->write('link.txt', "plain file\n");
        $base = $repo->commit('base');

        $repo->write('logo.png', "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR")
            ->chmod('run.sh', 0o755)
            ->symlink('run.sh', 'link.txt');
        $repo->git('add', '--all');
        $repo->addGitlink('vendor/lib', str_repeat('c', 40));
        $head = $repo->commit('head', stageAll: false);

        $files = self::byPath($this->detector($repo)->explicit($base, $head));

        self::assertTrue($files['logo.png']->binary);
        self::assertSame([], $files['logo.png']->hunks);
        self::assertNull($files['logo.png']->addedLines);

        self::assertTrue($files['run.sh']->modeChanged());
        self::assertSame(['100644', '100755'], [$files['run.sh']->oldMode, $files['run.sh']->newMode]);
        self::assertSame([], $files['run.sh']->hunks);

        self::assertSame(ChangeStatus::TypeChanged, $files['link.txt']->status);
        self::assertSame(FileKind::File, $files['link.txt']->oldKind());
        self::assertSame(FileKind::Symlink, $files['link.txt']->newKind());

        self::assertSame(ChangeStatus::Added, $files['vendor/lib']->status);
        self::assertTrue($files['vendor/lib']->isSubmodule());
        self::assertSame([], $files['vendor/lib']->hunks);
    }

    public function testPathsWithSpacesUnicodeQuotesAndTabs(): void
    {
        $names = ['docs/My File.txt', 'src/Ünïcödé.php', "odd/q\"uote\tand tab.txt", 'odd/back\\slash.txt', 'numbers/10', 'numbers/9'];
        $repo = TempGitRepo::create();
        foreach ($names as $name) {
            $repo->write($name, "one\n");
        }
        $base = $repo->commit('base');
        foreach ($names as $name) {
            $repo->write($name, "one\ntwo\n");
        }
        $head = $repo->commit('head');

        $changes = $this->detector($repo)->explicit($base, $head);
        $paths = array_map(static fn(FileChange $f): string => $f->path(), $changes->files);

        $expected = $names;
        sort($expected, \SORT_STRING);
        self::assertSame($expected, $paths, 'byte-order sort; "numbers/10" before "numbers/9"');
        foreach ($changes->files as $file) {
            self::assertEquals([new LineRange(2, 2)], $file->newRanges(), $file->path());
        }
    }

    public function testRemovedLinesThatLookLikeDiffHeaders(): void
    {
        $repo = TempGitRepo::create()->write('schema.sql', "-- comment\n++ plus\nkeep\n");
        $base = $repo->commit('base');
        $repo->write('schema.sql', "keep\n");
        $head = $repo->commit('head');

        [$file] = $this->detector($repo)->explicit($base, $head)->files;

        self::assertEquals([new LineRange(1, 2)], $file->oldRanges());
        self::assertSame([], $file->newRanges());
    }

    public function testMergeRequestUsesMergeBaseAndIgnoresTargetOnlyChanges(): void
    {
        $repo = TempGitRepo::create()->write('shared.txt', self::lines(1, 5));
        $fork = $repo->commit('fork point');
        $repo->branch('feature');

        $repo->write('target-only.txt', "main moved on\n");
        $repo->commit('main advances');

        $repo->checkout('feature')->write('feature.txt', "feature work\n");
        $featureHead = $repo->commit('feature work');

        $changes = $this->detector($repo)->mergeRequest('main', 'feature');

        self::assertSame(ComparisonMode::MergeRequest, $changes->mode);
        self::assertSame($fork, $changes->base->commit);
        self::assertSame($featureHead, $changes->head->commit);
        self::assertSame('main', $changes->target?->ref);
        self::assertSame(['feature.txt'], array_keys(self::byPath($changes)));

        // The explicit pair main..feature, by contrast, also shows main's own change (as a deletion).
        $explicit = $this->detector($repo)->explicit('main', 'feature');
        self::assertSame(['feature.txt', 'target-only.txt'], array_keys(self::byPath($explicit)));
    }

    public function testCrissCrossMergeBaseIsAnInputError(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('root');
        $repo->branch('x')->branch('y');
        $repo->checkout('x')->write('x.txt', "x\n");
        $x1 = $repo->commit('x1');
        $repo->checkout('y')->write('y.txt', "y\n");
        $y1 = $repo->commit('y1');
        $repo->checkout('x')->merge($y1, 'x merges y1');
        $repo->checkout('y')->merge($x1, 'y merges x1');

        try {
            $this->detector($repo)->mergeRequest('x', 'y');
            self::fail('Expected an InvalidInputException.');
        } catch (InvalidInputException $e) {
            self::assertSame(ExitCode::InvalidInput->value, $e->getCode());
            self::assertStringContainsString('2 merge bases (criss-cross merge)', $e->getMessage());
            self::assertStringContainsString('pass --base=<commit> --head=y explicitly', $e->getMessage());
        }
    }

    public function testUnrelatedHistoriesAreAnInputError(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('main root');
        $repo->git('checkout', '--quiet', '--orphan', 'other');
        $repo->write('b.txt', "b\n");
        $repo->commit('orphan root');

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('main and other have no common history');

        $this->detector($repo)->mergeRequest('main', 'other');
    }

    public function testUnknownRevisionIsAnInputError(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('one');

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Unknown revision "no-such-branch"');

        $this->detector($repo)->explicit('no-such-branch', 'HEAD');
    }

    public function testOptionLikeRevisionIsRejected(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $repo->commit('one');

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Invalid revision "--output=/tmp/x"');

        $this->detector($repo)->explicit('--output=/tmp/x', 'HEAD');
    }

    public function testShallowCloneWithoutTargetBranchIsHistoryUnavailable(): void
    {
        $origin = self::originWithFeatureBranch();
        $clone = $origin->shallowClone(1, branch: 'feature');

        try {
            $this->detector($clone)->mergeRequest('origin/main', 'HEAD');
            self::fail('Expected a HistoryUnavailableException.');
        } catch (HistoryUnavailableException $e) {
            self::assertSame(ExitCode::HistoryUnavailable->value, $e->getCode());
            self::assertStringContainsString('not available in this shallow clone', $e->getMessage());
            self::assertStringContainsString('git fetch --unshallow', $e->getMessage());
        }
    }

    public function testShallowCloneWithoutMergeBaseIsHistoryUnavailable(): void
    {
        $origin = self::originWithFeatureBranch();
        $clone = $origin->shallowClone(1, branch: 'feature', singleBranch: false);

        $this->expectException(HistoryUnavailableException::class);
        $this->expectExceptionMessage('No merge base between origin/main and HEAD in this shallow clone');

        $this->detector($clone)->mergeRequest('origin/main', 'HEAD');
    }

    public function testShallowCloneExplicitPairWorksWhenBothCommitsArePresent(): void
    {
        $origin = self::originWithFeatureBranch();
        $clone = $origin->shallowClone(1, branch: 'feature', singleBranch: false);

        $changes = $this->detector($clone)->explicit('origin/main', 'HEAD');

        self::assertTrue($changes->shallow);
        self::assertSame(['feature.txt', 'main-2.txt'], array_keys(self::byPath($changes)));
    }

    public function testDetectorNeverTouchesWorkingTreeOrIndex(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n");
        $base = $repo->commit('one');
        $repo->write('a.txt', "b\n");
        $head = $repo->commit('two');
        $repo->write('dirty.txt', "uncommitted\n"); // the user's working tree must stay as it is
        $statusBefore = $repo->git('status', '--porcelain'); // may refresh the index itself, so run it first
        clearstatcache();
        $indexBefore = (string) filemtime($repo->path . '/.git/index') . hash_file('sha256', $repo->path . '/.git/index');

        $this->detector($repo)->explicit($base, $head);
        $this->detector($repo)->mergeRequest($base, $head);

        clearstatcache();
        self::assertSame($indexBefore, (string) filemtime($repo->path . '/.git/index') . hash_file('sha256', $repo->path . '/.git/index'));
        self::assertSame($statusBefore, $repo->git('status', '--porcelain'));
        self::assertSame("uncommitted\n", $repo->read('dirty.txt'));
    }

    private function detector(TempGitRepo $repo): ChangeDetector
    {
        return ChangeDetector::forRepository($repo->path);
    }

    /**
     * main: m1 - m2;  feature branches from m1 and adds f1.
     */
    private static function originWithFeatureBranch(): TempGitRepo
    {
        $origin = TempGitRepo::create()->write('main-1.txt', "1\n");
        $origin->commit('m1');
        $origin->branch('feature');
        $origin->write('main-2.txt', "2\n");
        $origin->commit('m2');
        $origin->checkout('feature')->write('feature.txt', "f\n");
        $origin->commit('f1');
        $origin->checkout('main');

        return $origin;
    }

    /**
     * @return array<string, FileChange>
     */
    private static function byPath(ChangeSet $changes): array
    {
        $result = [];
        foreach ($changes->files as $file) {
            $result[$file->path()] = $file;
        }

        return $result;
    }

    private static function lines(int $from, int $to): string
    {
        return implode('', array_map(static fn(int $i): string => "line {$i}\n", range($from, $to)));
    }
}
