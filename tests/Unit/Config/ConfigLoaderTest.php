<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Config\ConfigLoader;
use QaImpact\Config\ConfigSchema;
use QaImpact\Config\TargetRepository;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Tests\Support\TempDirectory;

#[CoversClass(ConfigLoader::class)]
#[CoversClass(ConfigSchema::class)]
#[CoversClass(TargetRepository::class)]
final class ConfigLoaderTest extends TestCase
{
    private const string TOOL_ROOT = '/opt/qa-impact';

    private string $repo;
    private ConfigLoader $loader;

    protected function setUp(): void
    {
        $this->repo = TempDirectory::createGitRepository();
        $this->loader = new ConfigLoader(self::TOOL_ROOT);
    }

    protected function tearDown(): void
    {
        TempDirectory::cleanup();
    }

    public function testDefaultsWithoutConfigFile(): void
    {
        $config = $this->loader->load($this->repo, '/', ['HOME' => '/home/qa']);

        self::assertSame($this->repo, $config->repository->root);
        self::assertSame(self::TOOL_ROOT, $config->toolRoot);
        self::assertNull($config->configFile);
        self::assertSame(['magento'], $config->get('adapters'));
        self::assertSame(8, $config->get('analysis.max_depth'));
        self::assertSame('all', $config->get('index.vendor'));
        self::assertSame('/home/qa/.cache/qa-impact/' . sha1($this->repo), $config->cacheDir());
        self::assertSame('default', $config->source('analysis.max_depth'));
    }

    public function testCacheDirDefaultHonoursXdgAndIsOutsideTargetRepository(): void
    {
        $config = $this->loader->load($this->repo, '/', ['XDG_CACHE_HOME' => '/var/cache/ci', 'HOME' => '/home/qa']);

        self::assertSame('/var/cache/ci/qa-impact/' . sha1($this->repo), $config->cacheDir());
        self::assertFalse(str_starts_with($config->cacheDir(), $this->repo . '/'), 'Cache must live outside the target repository.');
    }

    public function testRepositoryResolvesToTopLevelFromSubdirectoryAndRelativePath(): void
    {
        mkdir($this->repo . '/app/code', 0o777, true);

        $config = $this->loader->load('app/code', $this->repo, []);

        self::assertSame($this->repo, $config->repository->root);
    }

    public function testPrecedenceFlagOverEnvOverFileOverDefault(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', <<<'YAML'
            version: 1
            analysis:
              max_depth: 4
              max_fanout: 50
            index:
              vendor: xml-only
            adapters: [magento]
            YAML);

        $config = $this->loader->load(
            $this->repo,
            '/',
            ['QA_IMPACT_ANALYSIS_MAX_DEPTH' => '5', 'QA_IMPACT_INDEX_VENDOR' => 'none'],
            sets: ['analysis.max_depth' => '6'],
        );

        self::assertSame(6, $config->get('analysis.max_depth'));
        self::assertSame('flag --set analysis.max_depth', $config->source('analysis.max_depth'));
        self::assertSame('none', $config->get('index.vendor'));
        self::assertSame('env QA_IMPACT_INDEX_VENDOR', $config->source('index.vendor'));
        self::assertSame(50, $config->get('analysis.max_fanout'));
        self::assertSame('file ' . $this->repo . '/qa-impact.yml', $config->source('analysis.max_fanout'));
        self::assertSame([], $config->get('scenarios.catalogs'));
        self::assertSame('default', $config->source('scenarios.catalogs'));
    }

    public function testCacheDirFlagWinsAndRelativePathsResolveAgainstCwd(): void
    {
        $config = $this->loader->load(
            $this->repo,
            '/work',
            ['QA_IMPACT_CACHE_DIR' => '/from-env'],
            cacheDirFlag: '.qa-impact-cache',
        );

        self::assertSame('/work/.qa-impact-cache', $config->cacheDir());
        self::assertSame('flag --cache-dir', $config->source('cache_dir'));
    }

    public function testCacheDirFromFileIsRelativeToTheFile(): void
    {
        $configDir = TempDirectory::create();
        file_put_contents($configDir . '/custom.yml', "cache_dir: cache\n");

        $config = $this->loader->load($this->repo, '/', [], configPath: $configDir . '/custom.yml');

        self::assertSame($configDir . '/custom.yml', $config->configFile);
        self::assertSame($configDir . '/cache', $config->cacheDir());
    }

    public function testListFromEnvIsCommaSeparated(): void
    {
        // Catalog paths from the environment are relative to the working directory.
        $config = $this->loader->load($this->repo, '/work', ['QA_IMPACT_SCENARIOS_CATALOGS' => 'qa/checkout.yml, /abs/catalog.yml']);

        self::assertSame(['/work/qa/checkout.yml', '/abs/catalog.yml'], $config->get('scenarios.catalogs'));
    }

    public function testCatalogPathsFromFileAreRelativeToTheFile(): void
    {
        $configDir = TempDirectory::create();
        file_put_contents($configDir . '/qa-impact.yml', "scenarios:\n  catalogs: [qa/checkout.yml]\n");

        $config = $this->loader->load($this->repo, '/', [], configPath: $configDir . '/qa-impact.yml');

        self::assertSame([$configDir . '/qa/checkout.yml'], $config->get('scenarios.catalogs'));
    }

    public function testMissingRepositoryIsAnInputError(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionCode(ExitCode::InvalidInput->value);
        $this->expectExceptionMessage('Target repository not found or not a Git repository: /nonexistent');

        $this->loader->load('/nonexistent', '/', []);
    }

    public function testDirectoryThatIsNotAGitRepositoryIsAnInputError(): void
    {
        $plain = TempDirectory::create();

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Target repository not found or not a Git repository: ' . $plain);

        $this->loader->load($plain, '/', []);
    }

    public function testExplicitConfigFileMustExist(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Configuration file not found or not readable: missing.yml');

        $this->loader->load($this->repo, $this->repo, [], configPath: 'missing.yml');
    }

    public function testUnknownKeyInFileIsRejected(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', "analysis:\n  max_detph: 3\n");

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Unknown configuration key "analysis.max_detph"');

        $this->loader->load($this->repo, '/', []);
    }

    public function testWrongTypeIsRejected(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', "analysis:\n  max_depth: deep\n");

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Configuration key "analysis.max_depth" in file ' . $this->repo . '/qa-impact.yml must be an integer, got string.');

        $this->loader->load($this->repo, '/', []);
    }

    public function testInvalidEnumFromEnvIsRejected(): void
    {
        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('must be one of [all, xml-only, none], got "some"');

        $this->loader->load($this->repo, '/', ['QA_IMPACT_INDEX_VENDOR' => 'some']);
    }

    public function testUnsupportedFileVersionIsRejected(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', "version: 2\n");

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Unsupported configuration version 2');

        $this->loader->load($this->repo, '/', []);
    }

    public function testInvalidYamlIsAnInputError(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', "analysis: [unclosed\n");

        $this->expectException(InvalidInputException::class);
        $this->expectExceptionMessage('Invalid YAML in ' . $this->repo . '/qa-impact.yml');

        $this->loader->load($this->repo, '/', []);
    }

    public function testEmptyConfigFileMeansDefaults(): void
    {
        file_put_contents($this->repo . '/qa-impact.yml', '');

        $config = $this->loader->load($this->repo, '/', []);

        self::assertSame($this->repo . '/qa-impact.yml', $config->configFile);
        self::assertSame(8, $config->get('analysis.max_depth'));
    }
}
