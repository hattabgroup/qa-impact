<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Index;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Index\CanonicalDump;
use QaImpact\Index\GarbageCollector;
use QaImpact\Index\IndexBuilder;
use QaImpact\Index\IndexDatabase;
use QaImpact\Index\IndexedEdge;
use QaImpact\Index\IndexReader;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Index\Migrator;
use QaImpact\Index\SourceLister;
use QaImpact\Index\SourceListing;
use QaImpact\Tests\Support\AcmePricingFixture;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

#[RequiresPhpExtension('pdo_sqlite')]
#[CoversClass(IndexBuilder::class)]
#[CoversClass(IndexService::class)]
#[CoversClass(IndexReader::class)]
#[CoversClass(CanonicalDump::class)]
#[CoversClass(GarbageCollector::class)]
#[CoversClass(SourceLister::class)]
#[CoversClass(IndexDatabase::class)]
#[CoversClass(Migrator::class)]
final class IndexBuilderTest extends TestCase
{
    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testFullBuildIndexesSymbolsAndEdgesWithEvidence(): void
    {
        $repo = AcmePricingFixture::create();
        $service = self::service($repo);

        $result = $service->build($service->resolve('v2'));

        self::assertFalse($result->reusedSnapshot);
        self::assertSame(2, $result->files, 'README.md is not an indexed file type');
        self::assertSame(2, $result->parsed);
        self::assertSame(0, $result->reused);

        $reader = $service->reader();
        $callers = $reader->callersOf($result->snapshot, 'acme\pricing\calculator::total()');
        self::assertSame([['Acme\Pricing\Cart::checkout()', 'call', 'inferred', 'property $calculator', 'src/Pricing/Cart.php', 16]], self::edges($callers));
        self::assertSame($result->snapshot->commit, $callers[0]->location->rev);

        $declared = $reader->findSymbol($result->snapshot, 'acme\pricing\calculator::total()');
        self::assertCount(1, $declared);
        self::assertSame('src/Pricing/Calculator.php:11-19', $declared[0]->location->path . ':' . $declared[0]->location->lines());
    }

    public function testWarmBuildOfUnchangedRevisionParsesNothing(): void
    {
        $repo = AcmePricingFixture::create();
        $service = self::service($repo);
        $first = $service->build($service->resolve('v2'));

        $second = $service->build($service->resolve('v2'));

        self::assertTrue($second->reusedSnapshot);
        self::assertSame(0, $second->parsed);
        self::assertSame($first->snapshot->id, $second->snapshot->id);
        self::assertSame([$first->symbols, $first->edges], [$second->symbols, $second->edges]);
    }

    /**
     * @return iterable<string, array{callable(TempGitRepo): void, int}>
     */
    public static function changes(): iterable
    {
        yield 'edit' => [static function (TempGitRepo $repo): void {
            $repo->write(AcmePricingFixture::CALCULATOR, str_replace('max(0.0, $item)', 'abs($item)', AcmePricingFixture::CALCULATOR_V2));
        }, 1];
        yield 'rename' => [static function (TempGitRepo $repo): void {
            $repo->move(AcmePricingFixture::CART, 'src/Checkout/Cart.php');
        }, 1];
        yield 'delete' => [static function (TempGitRepo $repo): void {
            $repo->delete(AcmePricingFixture::CART);
        }, 0];
    }

    /**
     * @param callable(TempGitRepo): void $change
     */
    #[DataProvider('changes')]
    public function testIncrementalBuildEqualsCleanRebuild(callable $change, int $expectedParsed): void
    {
        $repo = AcmePricingFixture::create();
        $change($repo);
        $repo->commit('v3');

        $incremental = self::service($repo);
        $incremental->build($incremental->resolve('v2'));
        $after = $incremental->build($incremental->resolve('HEAD'));

        $clean = self::service($repo);
        $fresh = $clean->build($clean->resolve('HEAD'));

        self::assertSame($expectedParsed, $after->parsed, 'only new content is parsed');
        self::assertSame(
            (new CanonicalDump($clean->database()))->lines($fresh->snapshot),
            (new CanonicalDump($incremental->database()))->lines($after->snapshot),
        );
    }

    public function testDeletedFileLeavesNoStaleEdgesInLaterSnapshots(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->delete(AcmePricingFixture::CART);
        $repo->commit('v3 drops the cart');
        $service = self::service($repo);

        $before = $service->build($service->resolve('v2'))->snapshot;
        $after = $service->build($service->resolve('HEAD'))->snapshot;

        $reader = $service->reader();
        self::assertCount(1, $reader->callersOf($before, 'acme\pricing\calculator::total()'), 'v2 keeps its own relationships');
        self::assertSame([], $reader->callersOf($after, 'acme\pricing\calculator::total()'));
    }

    public function testParseErrorsAndNonPhpFilesAndExclusions(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->write('src/Broken.php', "<?php\nclass {\n")
            ->write('etc/di.xml', "<config/>\n")
            ->write('generated/code/Acme/Factory.php', "<?php\nclass Factory {}\n");
        $repo->commit('v3');
        // An adapter adds .xml to the indexed files and excludes generated/.
        $service = self::service($repo, [new FakeAdapter()]);

        $result = $service->build($service->resolve('HEAD'));

        self::assertSame(4, $result->files, 'Calculator, Cart, Broken and di.xml; generated/ is excluded');
        self::assertSame(3, $result->extracted, 'di.xml is listed but has no extractor yet');
        self::assertSame(1, $result->parseErrorFiles);
        self::assertSame([['path' => 'src/Broken.php', 'line' => 2, 'message' => $service->reader()->parseErrors($result->snapshot)[0]['message']]], $service->reader()->parseErrors($result->snapshot));
    }

    public function testInterruptedBuildIsDiscardedByTheNextBuild(): void
    {
        $repo = AcmePricingFixture::create();
        $service = self::service($repo);
        $service->database()->execute("INSERT INTO snapshot (commit_sha, input_hash, content_hash, status, vendor_state, created_at, last_used_at) VALUES ('dead', 'x', 'y', 'building', 'none', 1, 1)");

        $service->build($service->resolve('v2'));

        self::assertSame([], $service->database()->all("SELECT id FROM snapshot WHERE status = 'building'"));
    }

    public function testGarbageCollectionKeepsRecentSnapshotsAndTheirFacts(): void
    {
        $repo = AcmePricingFixture::create();
        $service = self::service($repo);
        $service->build($service->resolve('v1'));
        $v2 = $service->build($service->resolve('v2'));

        $result = $service->collectGarbage(1, true);

        self::assertSame(['snapshots' => 1, 'fact_sets' => 1, 'kept' => 1], $result, 'v1 Calculator facts go; shared Cart facts stay');
        self::assertCount(1, $service->reader()->callersOf($v2->snapshot, 'acme\pricing\calculator::total()'));
        self::assertSame(['snapshots' => 1, 'fact_sets' => 2, 'kept' => 0], $service->collectGarbage(0, false));
    }

    public function testIndexFromNewerSchemaIsRejected(): void
    {
        $cache = TempDirectory::create();
        IndexDatabase::open($cache)->execute("UPDATE meta SET value = '99' WHERE key = 'schema_version'");

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('created by a newer QA Impact (schema 99; this version supports 4)');

        IndexDatabase::open($cache);
    }

    public function testUntrackedVendorIsIndexedOnlyWhenComposerLockMatches(): void
    {
        $repo = AcmePricingFixture::create();
        $repo->write('composer.json', "{}\n")->write('composer.lock', "{\"packages\": []}\n");
        $repo->write('.gitignore', "/vendor/*\n!/vendor/.htaccess\n")->write('vendor/.htaccess', "Deny from all\n");
        $repo->commit('add composer files (and a tracked vendor/.htaccess, as Magento projects do)');
        $repo->write('vendor/acme/lib/src/Helper.php', "<?php\nnamespace AcmeLib;\nclass Helper { public function run(): void { (new \\Acme\\Pricing\\Calculator())->total([]); } }\n")
            ->write('vendor/acme/lib/Test/HelperTest.php', "<?php\nclass HelperTest {}\n")
            ->write('vendor/acme/lib/src/Empty.php', ''); // 0-byte files exist in real vendor trees
        $service = self::service($repo, [new FakeAdapter([], ['vendor/*/*/Test/'])]);

        $indexed = $service->build($service->resolve('HEAD'));
        self::assertSame(SourceListing::VENDOR_INDEXED, $indexed->snapshot->vendorState);
        self::assertSame(4, $indexed->extracted, 'the adapter excludes vendor Test/ directories by default; the empty file is indexed');
        $callers = $service->reader()->callersOf($indexed->snapshot, 'acme\pricing\calculator::total()');
        self::assertContains('vendor/acme/lib/src/Helper.php', array_map(static fn(IndexedEdge $e): string => $e->location->path, $callers));

        $statCacheBefore = $service->database()->all('SELECT * FROM file_stat_cache ORDER BY path');
        $again = $service->build($service->resolve('HEAD'));
        self::assertTrue($again->reusedSnapshot, 'unchanged vendor files are recognised from the stat cache');
        self::assertSame($statCacheBefore, $service->database()->all('SELECT * FROM file_stat_cache ORDER BY path'));

        // Older revision: composer.lock differs from the one vendor/ was installed from.
        $repo->write('composer.lock', "{\"packages\": [\"acme/lib\"]}\n");
        $repo->commit('lock changes');
        $repo->write('composer.lock', "{\"packages\": []}\n"); // on disk: the old lock again
        $unavailable = $service->build($service->resolve('HEAD'));
        self::assertSame(SourceListing::VENDOR_UNAVAILABLE, $unavailable->snapshot->vendorState);
        self::assertSame(2, $unavailable->extracted);
    }

    public function testOnlyVendorPackagesAtTheRevisionsVersionAreIndexedWhenComposerLockDiffers(): void
    {
        $lock = static fn(string $otherVersion): string => json_encode(['packages' => [
            ['name' => 'acme/lib', 'version' => '1.0.0', 'source' => ['reference' => 'aaa']],
            ['name' => 'acme/other', 'version' => $otherVersion, 'source' => ['reference' => 'ref-' . $otherVersion]],
            ['name' => 'acme/removed', 'version' => '1.0.0', 'source' => ['reference' => 'ccc']],
        ]], \JSON_PRETTY_PRINT) . "\n";
        $repo = AcmePricingFixture::create();
        $repo->write('composer.json', "{}\n")->write('composer.lock', $lock('1.0.0'))->write('.gitignore', "/vendor/\n");
        $repo->commit('composer files');
        // Installed later: acme/other was upgraded and acme/removed is gone.
        $repo->write('composer.lock', $lock('2.0.0'));
        $calls = "{ public function run(): void { (new \\Acme\\Pricing\\Calculator())->total([]); } }\n";
        $repo->write('vendor/acme/lib/src/Helper.php', "<?php\nnamespace AcmeLib;\nclass Helper " . $calls)
            ->write('vendor/acme/other/src/Other.php', "<?php\nnamespace AcmeOther;\nclass Other " . $calls)
            ->write('vendor/composer/autoload_real.php', "<?php\nclass ComposerAutoloaderInit {}\n");
        $service = self::service($repo);

        $partial = $service->build($service->resolve('HEAD'));

        self::assertSame(SourceListing::VENDOR_PARTIAL, $partial->snapshot->vendorState);
        self::assertSame([
            ['name' => 'acme/other', 'version' => '1.0.0', 'installed' => '2.0.0', 'inert' => true],
            ['name' => 'acme/removed', 'version' => '1.0.0', 'installed' => null, 'inert' => true],
        ], $partial->snapshot->vendorSkipped, 'untyped packages are libraries');
        $callers = array_map(static fn(IndexedEdge $e): string => $e->location->path, $service->reader()->callersOf($partial->snapshot, 'acme\pricing\calculator::total()'));
        self::assertContains('vendor/acme/lib/src/Helper.php', $callers);
        self::assertNotContains('vendor/acme/other/src/Other.php', $callers, 'a package at another version is not this revision\'s code');
        self::assertSame(3, $partial->extracted, 'two Acme Pricing files and acme/lib; files outside any package (vendor/composer) are left out');
        self::assertSame($partial->snapshot->vendorSkipped, $service->build($service->resolve('HEAD'))->snapshot->vendorSkipped, 'stored with the snapshot');

        // Another installed lock: the same files are indexed, but what was skipped differs, so it is another snapshot.
        $repo->write('composer.lock', $lock('3.0.0'));
        $other = $service->build($service->resolve('HEAD'));
        self::assertNotSame($partial->snapshot->id, $other->snapshot->id);
        self::assertSame(['2.0.0', '3.0.0'], [$partial->snapshot->vendorSkipped[0]['installed'], $other->snapshot->vendorSkipped[0]['installed']]);
    }

    public function testAnInstalledLockThatDiffersOnlyInItsContentHashIsThisRevisionsVendor(): void
    {
        $lock = static fn(string $hash): string => json_encode(['content-hash' => $hash, 'packages' => [
            ['name' => 'acme/lib', 'version' => '1.0.0', 'source' => ['reference' => 'aaa']],
        ]], \JSON_PRETTY_PRINT) . "\n";
        $repo = AcmePricingFixture::create();
        $repo->write('composer.json', "{}\n")->write('composer.lock', $lock('before'))->write('.gitignore', "/vendor/\n");
        $repo->commit('composer files');
        // composer.json was edited afterwards (a script, a repository …): a new content-hash, the same packages.
        $repo->write('composer.lock', $lock('after'))
            ->write('vendor/acme/lib/src/Helper.php', "<?php\nnamespace AcmeLib;\nclass Helper { public function run(): void { (new \\Acme\\Pricing\\Calculator())->total([]); } }\n");
        $service = self::service($repo);

        $build = $service->build($service->resolve('HEAD'));

        self::assertSame(SourceListing::VENDOR_INDEXED, $build->snapshot->vendorState);
        self::assertSame([], $build->snapshot->vendorSkipped);
        self::assertContains('vendor/acme/lib/src/Helper.php', array_map(static fn(IndexedEdge $e): string => $e->location->path, $service->reader()->callersOf($build->snapshot, 'acme\pricing\calculator::total()')));
    }

    /**
     * @param list<FrameworkAdapter> $adapters none: the core's own indexing, PHP files only
     */
    private static function service(TempGitRepo $repo, array $adapters = []): IndexService
    {
        return new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, $adapters));
    }

    /**
     * @param list<IndexedEdge> $edges
     *
     * @return list<array{string, string, string, ?string, string, int}>
     */
    private static function edges(array $edges): array
    {
        return array_map(static fn(IndexedEdge $e): array => [$e->source->display, $e->kind, $e->strength->value, $e->via, $e->location->path, $e->location->startLine], $edges);
    }
}
