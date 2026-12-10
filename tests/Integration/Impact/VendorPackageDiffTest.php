<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Impact;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Ci\MrAttribution;
use QaImpact\Config\ConfigSchema;
use QaImpact\Git\ChangeDetector;
use QaImpact\Git\GitRunner;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Result\AnalysisResult;
use QaImpact\Result\JsonWriter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;
use QaImpact\Vendor\PackageArchive;
use QaImpact\Vendor\PackageSource;

/**
 * vendor.diff_packages: when composer.lock upgrades, installs or removes a package, the code
 * inside it is compared like the project's own code. The old version comes from the package
 * archive (saved by an earlier run) or from the package's Git clone in vendor/; nothing else.
 *
 * Fixture: project module Acme_Shop with cron jobs price_total (Price::total()) and stock_check
 * (Stock::check()); package acme/module-promo (Acme_Promo) with cron job promo_refresh calling
 * Rule::applies(). Version 2.0.0 changes Rule::applies() and adds a plugin on Price::total().
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class VendorPackageDiffTest extends TestCase
{
    private const string PACKAGE = 'vendor/acme/module-promo';
    private const string V1 = '1111111111111111111111111111111111111111';
    private const string V2 = '2222222222222222222222222222222222222222';

    public function testAnUpgradeIsComparedWithTheVersionAnEarlierRunArchived(): void
    {
        $repo = self::project();
        $cache = TempDirectory::create('qa-impact-cache-');
        $repo->write('composer.lock', self::lock(['1.0.0', self::V1]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        self::installPromo($repo, 1);
        // The run that analysed v1 archived the installed 1.0.0.
        self::assertSame(1, PackageSource::forRepository($repo->path, self::settings($cache))->archiveInstalled());
        self::assertSame(0, PackageSource::forRepository($repo->path, self::settings($cache))->archiveInstalled(), 'archived once');

        $repo->write('composer.lock', self::lock(['2.0.0', self::V2]))->commit('composer update acme/module-promo');
        $repo->tag('v2');
        self::installPromo($repo, 2);

        $doc = self::analyze($repo, 'v1', 'v2', $cache);

        self::assertSame(['complete', [], 'with_vendor'], [$doc['status'], $doc['partial_reasons'], $doc['coverage']['configuration_compared']]);
        self::assertSame(['indexed', 'indexed'], [$doc['coverage']['vendor']['base'], $doc['coverage']['vendor']['head']]);
        self::assertSame(
            [['composer.lock', 'M'], [self::PACKAGE . '/Model/Rule.php', 'M'], [self::PACKAGE . '/Plugin/PriceDiscount.php', 'A'], [self::PACKAGE . '/etc/di.xml', 'A']],
            array_map(static fn(array $c): array => [$c['path'], $c['status']], $doc['changes']),
        );
        self::assertSame(['Acme\Promo\Model\Rule::applies()'], array_column(array_filter($doc['changed_symbols'], static fn(array $s): bool => 'body_changed' === $s['change']), 'symbol'));
        self::assertSame(['ep:cron:price_total', 'ep:cron:promo_refresh'], array_values(array_unique(array_column($doc['entry_points'], 'id'))), 'the changed method and the new plugin; stock_check is untouched');
    }

    public function testAnUpgradeIsComparedWithTheOldCommitOfThePackagesGitClone(): void
    {
        $package = self::packageRepository();
        $repo = self::project();
        $repo->write('composer.lock', self::lock(['1.0.0', $package['1.0.0']]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        $repo->write('composer.lock', self::lock(['2.0.0', $package['2.0.0']]))->commit('composer update acme/module-promo');
        $repo->tag('v2');
        // Composer's source install: a clone at the new commit, which still has the old one.
        $repo->git('clone', '--quiet', $package['path'], self::PACKAGE);
        (new GitRunner($repo->path . '/' . self::PACKAGE))->mustRun(['checkout', '--quiet', $package['2.0.0']]);

        $doc = self::analyze($repo, 'v1', 'v2', TempDirectory::create('qa-impact-cache-'));

        self::assertSame(['complete', []], [$doc['status'], $doc['partial_reasons']]);
        self::assertSame(['ep:cron:price_total', 'ep:cron:promo_refresh'], array_values(array_unique(array_column($doc['entry_points'], 'id'))));
    }

    public function testAnUpgradeWhoseOldVersionIsNowhereStaysPartialAndSaysWhy(): void
    {
        $repo = self::project();
        $repo->write('composer.lock', self::lock(['1.0.0', self::V1]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        $repo->write('composer.lock', self::lock(['2.0.0', self::V2]))->commit('composer update acme/module-promo');
        $repo->tag('v2');
        self::installPromo($repo, 2);
        $cache = TempDirectory::create('qa-impact-cache-');

        $doc = self::analyze($repo, 'v1', 'v2', $cache);

        self::assertSame('partial', $doc['status']);
        self::assertSame(['composer.lock'], array_column($doc['changes'], 'path'), 'nothing to compare the new version with');
        self::assertSame(['vendor_packages_skipped'], array_column($doc['partial_reasons'], 'code'));
        self::assertStringContainsString('vendor.diff_packages names acme/module-promo, but this version is neither in the package archive nor in a Git clone in vendor/', $doc['partial_reasons'][0]['message']);
        self::assertTrue((new PackageArchive($cache . '/packages'))->has('acme/module-promo', '2.0.0#' . self::V2), 'the installed 2.0.0 is archived for the next upgrade');
    }

    public function testWithoutTheSettingAnUpgradeIsHandledAsBefore(): void
    {
        $repo = self::project();
        $cache = TempDirectory::create('qa-impact-cache-');
        $repo->write('composer.lock', self::lock(['1.0.0', self::V1]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        self::installPromo($repo, 1);
        PackageSource::forRepository($repo->path, self::settings($cache))->archiveInstalled();
        $repo->write('composer.lock', self::lock(['2.0.0', self::V2]))->commit('composer update acme/module-promo');
        $repo->tag('v2');
        self::installPromo($repo, 2);

        $doc = self::analyze($repo, 'v1', 'v2', $cache, []);

        self::assertSame(['composer.lock'], array_column($doc['changes'], 'path'));
        self::assertSame(['partial', 'indexed', 'without_vendor'], [$doc['coverage']['vendor']['base'], $doc['coverage']['vendor']['head'], $doc['coverage']['configuration_compared']]);
        self::assertSame(['vendor_packages_skipped'], array_column($doc['partial_reasons'], 'code'));
        self::assertStringNotContainsString('vendor.diff_packages', $doc['partial_reasons'][0]['message']);
    }

    public function testAnInstallListsThePackagesFilesAsAdded(): void
    {
        $repo = self::project();
        $repo->write('composer.lock', self::lock())->commit('no packages');
        $repo->tag('v1');
        $repo->write('composer.lock', self::lock(['2.0.0', self::V2]))->commit('composer require acme/module-promo');
        $repo->tag('v2');
        self::installPromo($repo, 2);

        $doc = self::analyze($repo, 'v1', 'v2', TempDirectory::create('qa-impact-cache-'));

        self::assertSame(['complete', []], [$doc['status'], $doc['partial_reasons']]);
        self::assertSame(['A'], array_values(array_unique(array_column(array_filter($doc['changes'], static fn(array $c): bool => str_starts_with($c['path'], 'vendor/')), 'status'))));
        self::assertContains(self::PACKAGE . '/Model/Rule.php', array_column($doc['changes'], 'path'));
        self::assertSame(['ep:cron:price_total', 'ep:cron:promo_refresh'], array_values(array_unique(array_column($doc['entry_points'], 'id'))));
    }

    public function testARemovalIsComparedWithTheArchivedVersion(): void
    {
        $repo = self::project();
        $cache = TempDirectory::create('qa-impact-cache-');
        $repo->write('composer.lock', self::lock(['1.0.0', self::V1]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        self::installPromo($repo, 1);
        PackageSource::forRepository($repo->path, self::settings($cache))->archiveInstalled();
        $repo->write('composer.lock', self::lock())->commit('composer remove acme/module-promo');
        $repo->tag('v2');
        self::removeDirectory($repo->path . '/' . self::PACKAGE);

        $doc = self::analyze($repo, 'v1', 'v2', $cache);

        self::assertSame(['complete', []], [$doc['status'], $doc['partial_reasons']]);
        self::assertSame(['D'], array_values(array_unique(array_column(array_filter($doc['changes'], static fn(array $c): bool => str_starts_with($c['path'], 'vendor/')), 'status'))));
        self::assertContains('ep:cron:promo_refresh', array_column($doc['entry_points'], 'id'), 'the package\'s cron job is gone');
    }

    public function testInADeploymentThePackagesFilesBelongToTheMergeRequestThatChangedComposerLock(): void
    {
        $repo = self::project();
        $cache = TempDirectory::create('qa-impact-cache-');
        $repo->write('composer.lock', self::lock(['1.0.0', self::V1]))->commit('composer require acme/module-promo');
        $repo->tag('v1');
        self::installPromo($repo, 1);
        PackageSource::forRepository($repo->path, self::settings($cache))->archiveInstalled();
        $repo->write('composer.lock', self::lock(['2.0.0', self::V2]))->commit("composer update acme/module-promo\n\nSee merge request shop/site!7");
        $repo->write('app/code/Acme/Shop/Model/Stock.php', str_replace('return true;', 'return false;', $repo->read('app/code/Acme/Shop/Model/Stock.php')))->commit('stock');
        $repo->tag('v2');
        self::installPromo($repo, 2);

        $result = self::analysisOf($repo, ChangeDetector::forRepository($repo->path)->deployment('v1', 'v2'), $cache);
        $deliveries = (new MrAttribution(new GitRunner($repo->path)))->attribute($result->changeSet);

        $files = array_column(array_map(static fn($d): array => ['id' => $d->id, 'files' => $d->files], $deliveries), 'files', 'id');
        self::assertSame(['composer.lock', self::PACKAGE . '/Model/Rule.php', self::PACKAGE . '/Plugin/PriceDiscount.php', self::PACKAGE . '/etc/di.xml'], $files['mr:shop/site!7']);
        self::assertSame(['app/code/Acme/Shop/Model/Stock.php'], $files['direct-push']);

        $document = json_decode(JsonWriter::encode($result), true);
        \assert(\is_array($document));
        self::assertStringContainsString("### Composer packages (1)\n\nFiles that differ inside packages composer.lock installed, upgraded or removed.", (new MarkdownRenderer())->render($document));
        self::assertStringContainsString('- `acme/module-promo`: 3 file(s)', (new MarkdownRenderer())->render($document));
    }

    /** Acme_Shop: cron jobs price_total and stock_check, plus the module list (Acme_Promo enabled). */
    private static function project(): TempGitRepo
    {
        $m = 'app/code/Acme/Shop';
        $class = static fn(string $name, string $method, string $return): string => "<?php\n\nnamespace Acme\\Shop\\Model;\n\nclass {$name}\n{\n    public function {$method}(): mixed\n    {\n        return {$return};\n    }\n}\n";
        $cron = static fn(string $name, string $model, string $method): string => "<?php\n\nnamespace Acme\\Shop\\Cron;\n\nclass {$name}\n{\n    public function __construct(private \\Acme\\Shop\\Model\\{$model} \$model)\n    {\n    }\n\n    public function execute(): void\n    {\n        \$this->model->{$method}();\n    }\n}\n";
        $repo = TempGitRepo::create();
        $repo->write('.gitignore', "/vendor/\n")
            ->write('composer.json', "{}\n")
            ->write('app/etc/config.php', "<?php\nreturn ['modules' => ['Acme_Shop' => 1, 'Acme_Promo' => 1]];\n")
            ->write("{$m}/registration.php", AcmeGreetingFixture::registration('MODULE', 'Acme_Shop'))
            ->write("{$m}/etc/module.xml", AcmeGreetingFixture::module('Acme_Shop'))
            ->write("{$m}/etc/crontab.xml", self::crontab(['price_total' => 'Acme\Shop\Cron\PriceTotal', 'stock_check' => 'Acme\Shop\Cron\StockCheck']))
            ->write("{$m}/Model/Price.php", $class('Price', 'total', '1.0'))
            ->write("{$m}/Model/Stock.php", $class('Stock', 'check', 'true'))
            ->write("{$m}/Cron/PriceTotal.php", $cron('PriceTotal', 'Price', 'total'))
            ->write("{$m}/Cron/StockCheck.php", $cron('StockCheck', 'Stock', 'check'))
            ->commit('Acme_Shop');
        // Another installed package, at the same version throughout.
        $repo->write('vendor/other/library/src/Util.php', "<?php\n\nnamespace Other\\Library;\n\nclass Util\n{\n}\n");

        return $repo;
    }

    /**
     * acme/module-promo at 1.0.0 or 2.0.0, relative path → content.
     *
     * @return array<string, string>
     */
    private static function promoFiles(int $major): array
    {
        $files = [
            'registration.php' => AcmeGreetingFixture::registration('MODULE', 'Acme_Promo'),
            'etc/module.xml' => AcmeGreetingFixture::module('Acme_Promo'),
            'etc/crontab.xml' => self::crontab(['promo_refresh' => 'Acme\Promo\Cron\Refresh']),
            'Model/Rule.php' => "<?php\n\nnamespace Acme\\Promo\\Model;\n\nclass Rule\n{\n    public function applies(): bool\n    {\n        return " . (1 === $major ? 'true' : 'false') . ";\n    }\n}\n",
            'Cron/Refresh.php' => "<?php\n\nnamespace Acme\\Promo\\Cron;\n\nclass Refresh\n{\n    public function __construct(private \\Acme\\Promo\\Model\\Rule \$rule)\n    {\n    }\n\n    public function execute(): void\n    {\n        \$this->rule->applies();\n    }\n}\n",
            'README.md' => "Promo {$major}\n",
        ];
        if (2 === $major) {
            $files['etc/di.xml'] = "<?xml version=\"1.0\"?>\n<config>\n    <type name=\"Acme\\Shop\\Model\\Price\"><plugin name=\"promo_price\" type=\"Acme\\Promo\\Plugin\\PriceDiscount\"/></type>\n</config>\n";
            $files['Plugin/PriceDiscount.php'] = "<?php\n\nnamespace Acme\\Promo\\Plugin;\n\nclass PriceDiscount\n{\n    public function afterTotal(\$subject, mixed \$result): mixed\n    {\n        return \$result;\n    }\n}\n";
        }

        return $files;
    }

    /** vendor/acme/module-promo as `composer install` leaves it (a dist install: no .git). */
    private static function installPromo(TempGitRepo $repo, int $major): void
    {
        self::removeDirectory($repo->path . '/' . self::PACKAGE);
        foreach (self::promoFiles($major) as $path => $content) {
            $repo->write(self::PACKAGE . '/' . $path, $content);
        }
    }

    /**
     * The package's own repository with a commit per version.
     *
     * @return array{path: string, '1.0.0': string, '2.0.0': string}
     */
    private static function packageRepository(): array
    {
        $package = TempGitRepo::create();
        $commits = [];
        foreach ([1, 2] as $major) {
            foreach (self::promoFiles($major) as $path => $content) {
                $package->write($path, $content);
            }
            $commits[$major . '.0.0'] = $package->commit('version ' . $major);
        }

        return ['path' => $package->path, '1.0.0' => $commits['1.0.0'], '2.0.0' => $commits['2.0.0']];
    }

    /**
     * composer.lock with other/library and acme/module-promo at [version, commit] (or without it).
     *
     * @param ?array{string, string} $promo
     */
    private static function lock(?array $promo = null): string
    {
        $packages = [['name' => 'other/library', 'version' => '1.0.0', 'dist' => ['type' => 'zip', 'url' => 'https://git.example.com/other/library.zip', 'reference' => 'library-1.0.0']]];
        $packages = null === $promo ? $packages : [...$packages, [
            'name' => 'acme/module-promo',
            'version' => $promo[0],
            'source' => ['type' => 'git', 'url' => 'https://git.example.com/acme/module-promo.git', 'reference' => $promo[1]],
            'dist' => ['type' => 'zip', 'url' => 'https://git.example.com/acme/module-promo.zip', 'reference' => $promo[1]],
        ]];

        return json_encode(['packages' => $packages], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** @param array<string, string> $jobs job name → class */
    private static function crontab(array $jobs): string
    {
        $lines = array_map(static fn(string $job, string $class): string => "        <job name=\"{$job}\" instance=\"{$class}\" method=\"execute\"><schedule>* * * * *</schedule></job>", array_keys($jobs), $jobs);

        return "<?xml version=\"1.0\"?>\n<config>\n    <group id=\"default\">\n" . implode("\n", $lines) . "\n    </group>\n</config>\n";
    }

    /** @param list<string> $diffPackages */
    private static function settings(string $cache, array $diffPackages = ['acme/*']): IndexSettings
    {
        $defaults = ConfigSchema::definitions()['index.exclude']['default'];
        \assert(\is_array($defaults));

        return new IndexSettings(array_values(array_map('strval', $defaults)), 'all', 1024 * 1024, [new MagentoAdapter()], $diffPackages, $cache . '/packages');
    }

    /** @param list<string> $diffPackages */
    private static function analysisOf(TempGitRepo $repo, \QaImpact\Change\ChangeSet $changes, string $cache, array $diffPackages = ['acme/*']): AnalysisResult
    {
        $service = new IndexService($repo->path, $cache, self::settings($cache, $diffPackages));

        return (new ImpactAnalyzer($service))->analyze($changes, generatedAt: 0);
    }

    /**
     * @param list<string> $diffPackages
     *
     * @return array<string, mixed>
     */
    private static function analyze(TempGitRepo $repo, string $base, string $head, string $cache, array $diffPackages = ['acme/*']): array
    {
        $doc = json_decode(JsonWriter::encode(self::analysisOf($repo, ChangeDetector::forRepository($repo->path)->explicit($base, $head), $cache, $diffPackages)), true);
        \assert(\is_array($doc));

        return $doc;
    }

    private static function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
