<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Git;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QaImpact\Change\ChangeStatus;
use QaImpact\Change\FileChange;
use QaImpact\Change\Hunk;
use QaImpact\Change\LineRange;
use QaImpact\Git\DiffParser;

#[CoversClass(DiffParser::class)]
#[CoversClass(FileChange::class)]
#[CoversClass(Hunk::class)]
#[CoversClass(LineRange::class)]
final class DiffParserTest extends TestCase
{
    private const string A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string Z = '0000000000000000000000000000000000000000';

    private DiffParser $parser;

    protected function setUp(): void
    {
        $this->parser = new DiffParser();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotedPaths(): iterable
    {
        yield 'quote and tab' => ['"a/q\"t\tab.txt"', "a/q\"t\tab.txt"];
        yield 'octal utf-8' => ['"a/\303\274n\303\257.txt"', 'a/ünï.txt'];
        yield 'backslash and newline' => ['"a/x\\\\y\nz"', "a/x\\y\nz"];
    }

    #[DataProvider('quotedPaths')]
    public function testUnquote(string $quoted, string $expected): void
    {
        self::assertSame($expected, DiffParser::unquote($quoted));
    }

    public function testPatchPathVariants(): void
    {
        self::assertNull(DiffParser::patchPath('/dev/null', 'a/'));
        self::assertSame('sp ace.txt', DiffParser::patchPath("a/sp ace.txt\t", 'a/'));
        self::assertSame("q\"t\tab.txt", DiffParser::patchPath('"b/q\"t\tab.txt"', 'b/'));
        self::assertSame("q\"t and space.txt", DiffParser::patchPath("\"a/q\\\"t and space.txt\"\t", 'a/'), 'quoted path with a space gets a TAB after the closing quote');
        self::assertSame('src/A.php', DiffParser::patchPath('b/src/A.php', 'b/'));
    }

    public function testRawParsing(): void
    {
        $raw = ':000000 100644 ' . self::Z . ' ' . self::B . " A\0new.txt\0"
            . ':100644 100644 ' . self::A . ' ' . self::B . " R087\0old name.txt\0new name.txt\0"
            . ':100644 000000 ' . self::A . ' ' . self::Z . " D\0gone.txt\0";

        $entries = $this->parser->parseRaw($raw);

        self::assertCount(3, $entries);
        self::assertSame(ChangeStatus::Added, $entries[0]['status']);
        self::assertNull($entries[0]['oldPath']);
        self::assertNull($entries[0]['oldBlob']);
        self::assertNull($entries[0]['oldMode']);
        self::assertSame(ChangeStatus::Renamed, $entries[1]['status']);
        self::assertSame(87, $entries[1]['similarity']);
        self::assertSame(['old name.txt', 'new name.txt'], [$entries[1]['oldPath'], $entries[1]['newPath']]);
        self::assertSame(ChangeStatus::Deleted, $entries[2]['status']);
        self::assertNull($entries[2]['newPath']);
    }

    public function testNumstatParsingIncludingRenameAndBinary(): void
    {
        $stats = $this->parser->parseNumstat("-\t-\tlogo.png\0" . "2\t1\t\0old.txt\0new.txt\0" . "3\t0\tq\"t\tab.txt\0");

        self::assertSame(['added' => null, 'deleted' => null, 'binary' => true], $stats['logo.png']);
        self::assertSame(['added' => 2, 'deleted' => 1, 'binary' => false], $stats["old.txt\0new.txt"]);
        self::assertSame(['added' => 3, 'deleted' => 0, 'binary' => false], $stats["q\"t\tab.txt"]);
    }

    public function testHunkHeadersWithDefaultsAndFunctionContext(): void
    {
        $patch = <<<'PATCH'
            diff --git a/f.txt b/f.txt
            index 1..2 100644
            --- a/f.txt
            +++ b/f.txt
            @@ -3 +3 @@ function total()
            -c
            +C
            @@ -8,0 +9,2 @@ h
            +I
            +J
            @@ -20,3 +21,0 @@
            -x
            -y
            -z
            PATCH;

        $hunks = $this->parser->parsePatch($patch)[DiffParser::blockKey('f.txt', 'f.txt')];

        self::assertEquals([new Hunk(3, 1, 3, 1), new Hunk(8, 0, 9, 2), new Hunk(20, 3, 21, 0)], $hunks);
        self::assertNull($hunks[1]->oldRange(), 'pure insertion has no old range; its old start is the anchor');
        self::assertEquals(new LineRange(9, 10), $hunks[1]->newRange());
        self::assertEquals(new LineRange(20, 22), $hunks[2]->oldRange());
        self::assertNull($hunks[2]->newRange(), 'pure deletion has no new range');
    }

    public function testBodyLinesThatLookLikeHeadersAreNotMisread(): void
    {
        // A removed line "-- x" prints as "--- x"; an added "++ y" prints as "+++ y"; a removed
        // "@@ z" prints as "-@@ z"; and a body line may even read "-diff --git".
        $patch = <<<'PATCH'
            diff --git a/f.sql b/f.sql
            index 1..2 100644
            --- a/f.sql
            +++ b/f.sql
            @@ -1,3 +1,2 @@
            --- x
            -diff --git a/evil b/evil
            -@@ -1 +1 @@
            +++ y
            +ok
            \ No newline at end of file
            PATCH;

        $blocks = $this->parser->parsePatch($patch);

        self::assertSame([DiffParser::blockKey('f.sql', 'f.sql')], array_keys($blocks));
        self::assertEquals([new Hunk(1, 3, 1, 2)], $blocks[DiffParser::blockKey('f.sql', 'f.sql')]);
    }

    public function testTypeChangeJoinsDeletionAndCreationBlocks(): void
    {
        $raw = ':100644 120000 ' . self::A . ' ' . self::B . " T\0link.txt\0";
        $numstat = "1\t1\tlink.txt\0";
        $patch = <<<'PATCH'
            diff --git a/link.txt b/link.txt
            deleted file mode 100644
            index 587be6b..0000000
            --- a/link.txt
            +++ /dev/null
            @@ -1 +0,0 @@
            -x
            diff --git a/link.txt b/link.txt
            new file mode 120000
            index 0000000..fc33da5
            --- /dev/null
            +++ b/link.txt
            @@ -0,0 +1 @@
            +moved.txt
            \ No newline at end of file
            PATCH;

        [$change] = $this->parser->parse($raw, $numstat, $patch);

        self::assertSame(ChangeStatus::TypeChanged, $change->status);
        self::assertEquals([new LineRange(1, 1)], $change->oldRanges());
        self::assertEquals([new LineRange(1, 1)], $change->newRanges());
    }

    public function testBinaryAndSubmoduleHaveNoRanges(): void
    {
        $raw = ':000000 100644 ' . self::Z . ' ' . self::B . " A\0logo.png\0"
            . ':160000 160000 ' . self::A . ' ' . self::B . " M\0vendor/lib\0";
        $numstat = "-\t-\tlogo.png\0" . "1\t1\tvendor/lib\0";
        $patch = <<<'PATCH'
            diff --git a/logo.png b/logo.png
            new file mode 100644
            index 0000000..8352675
            Binary files /dev/null and b/logo.png differ
            diff --git a/vendor/lib b/vendor/lib
            index aaaaaaa..bbbbbbb 160000
            --- a/vendor/lib
            +++ b/vendor/lib
            @@ -1 +1 @@
            -Subproject commit aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
            +Subproject commit bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
            PATCH;

        [$binary, $submodule] = $this->parser->parse($raw, $numstat, $patch);

        self::assertTrue($binary->binary);
        self::assertSame([], $binary->hunks);
        self::assertNull($binary->addedLines);
        self::assertTrue($submodule->isSubmodule());
        self::assertSame([], $submodule->hunks);
        self::assertNull($submodule->addedLines);
    }

    public function testMalformedRawOutputIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->parser->parseRaw("garbage\0");
    }

    public function testDanglingEscapeIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        DiffParser::unquote('"abc\"');
    }
}
