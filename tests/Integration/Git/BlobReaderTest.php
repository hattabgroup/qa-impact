<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Git;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Git\BlobReader;
use QaImpact\Git\ChangeDetector;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[CoversClass(BlobReader::class)]
final class BlobReaderTest extends TestCase
{
    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testReadsBothSidesOfAChangeWithoutCheckout(): void
    {
        $repo = TempGitRepo::create()->write('src/Ünï code.php', "<?php // old\n");
        $base = $repo->commit('base');
        $repo->write('src/Ünï code.php', "<?php // new\n");
        $head = $repo->commit('head');
        $repo->write('src/Ünï code.php', "<?php // uncommitted\n");

        [$change] = ChangeDetector::forRepository($repo->path)->explicit($base, $head)->files;
        $reader = new BlobReader($repo->path);

        self::assertNotNull($change->oldBlob);
        self::assertNotNull($change->newBlob);
        self::assertSame("<?php // old\n", $reader->read($change->oldBlob));
        self::assertSame("<?php // new\n", $reader->read($change->newBlob));
        self::assertSame("<?php // old\n", $reader->read($base . ':src/Ünï code.php'));
        self::assertSame("<?php // uncommitted\n", $repo->read('src/Ünï code.php'), 'working tree untouched');
    }

    public function testBinaryAndLargeContentRoundTripExactly(): void
    {
        $binary = random_bytes(4096) . "\n\0\n";
        $large = str_repeat("0123456789abcdef\n", 200_000); // ~3.4 MB, larger than one read chunk
        $repo = TempGitRepo::create()->write('bin.dat', $binary)->write('big.txt', $large);
        $sha = $repo->commit('blobs');

        $reader = new BlobReader($repo->path);

        self::assertSame($binary, $reader->read($sha . ':bin.dat'));
        self::assertSame($large, $reader->read($sha . ':big.txt'));
        self::assertSame($binary, $reader->read($sha . ':bin.dat'), 'process stays in sync after large reads');
    }

    public function testMissingObjectsAndNonBlobsReturnNullAndKeepTheProcessUsable(): void
    {
        $repo = TempGitRepo::create()->write('dir/a.txt', "a\n");
        $sha = $repo->commit('one');
        $reader = new BlobReader($repo->path);

        self::assertNull($reader->read($sha . ':does/not/exist.txt'));
        self::assertNull($reader->read(str_repeat('f', 40)));
        self::assertNull($reader->read($sha . ':dir'), 'a tree is not a blob');
        self::assertNull($reader->read($sha), 'a commit is not a blob');
        self::assertSame("a\n", $reader->read($sha . ':dir/a.txt'));

        $reader->close();
        self::assertSame("a\n", $reader->read($sha . ':dir/a.txt'), 'restarts after close()');
    }

    public function testNewlineInObjectNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new BlobReader(TempDirectory::create()))->read("HEAD:a\nHEAD:b");
    }
}
