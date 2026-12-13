<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Git\ChangeDetector;
use QaImpact\Impact\ImpactAnalyzer;
use QaImpact\Index\IndexService;
use QaImpact\Index\IndexSettings;
use QaImpact\Result\AnalysisResult;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempDirectory;
use QaImpact\Tests\Support\TempGitRepo;

/**
 * One fixture per Laravel capability (v0.2 stage L8.2), each on both skeletons: Laravel 11+
 * (`modern`) and 10 and earlier (`classic`). A fixture in tests/Fixtures/laravel/<capability>/ has:
 *
 *   v1/            files written on top of the skeleton for the base commit
 *   modern/        files only the modern skeleton gets (bootstrap/app.php, routes/console.php …)
 *   classic/       files only the classic skeleton gets (Kernels, EventServiceProvider …)
 *   v2/            files written for the head commit
 *   expected.txt   the result for v1..v2: its status, then each entry point reached and its strength
 *
 * The same application gives the same result on both structures; a fixture where it can't has an
 * `expected-classic.txt`. All of it is written for these tests: no code is copied from public apps.
 *
 * To rewrite the expected files on purpose, run with QA_IMPACT_UPDATE_FIXTURES=1 and review the diff.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelFixturesTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../Fixtures/laravel';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        $capabilities = array_map('basename', glob(self::FIXTURES . '/*', \GLOB_ONLYDIR) ?: []);
        sort($capabilities);
        foreach ($capabilities as $capability) {
            foreach (['modern', 'classic'] as $skeleton) {
                yield $capability . ' on ' . $skeleton => [$capability, $skeleton];
            }
        }
    }

    public function testEveryCapabilityHasAFixture(): void
    {
        self::assertSame(
            ['blade', 'console', 'container', 'events', 'filament', 'inertia', 'jobs', 'livewire', 'mail', 'middleware', 'models', 'routes', 'untraced'],
            array_values(array_unique(array_map(static fn(array $case): string => $case[0], iterator_to_array(self::cases())))),
        );
    }

    #[DataProvider('cases')]
    public function testTheResultMatchesTheExpectedOne(string $capability, string $skeleton): void
    {
        $dir = self::FIXTURES . '/' . $capability;
        $repo = 'modern' === $skeleton ? LaravelSkeleton::modern() : LaravelSkeleton::classic();
        self::copy($repo, $dir . '/v1');
        self::copy($repo, $dir . '/' . $skeleton);
        $base = $repo->commit('v1');
        self::copy($repo, $dir . '/v2');
        $head = $repo->commit('v2');

        $service = new IndexService($repo->path, TempDirectory::create('qa-impact-cache-'), new IndexSettings(null, 'all', 1024 * 1024, [new LaravelAdapter()]));
        $actual = self::describe((new ImpactAnalyzer($service))->analyze(ChangeDetector::forRepository($repo->path)->explicit($base, $head), generatedAt: 0));

        $expected = is_file($dir . '/expected-' . $skeleton . '.txt') ? $dir . '/expected-' . $skeleton . '.txt' : $dir . '/expected.txt';
        if ('1' === getenv('QA_IMPACT_UPDATE_FIXTURES')) {
            file_put_contents($expected, $actual);
        }
        self::assertFileExists($expected, 'No expected result for ' . $capability . '; see the class comment.');
        self::assertSame((string) file_get_contents($expected), $actual, \sprintf('%s on the %s skeleton', $capability, $skeleton));
    }

    private static function copy(TempGitRepo $repo, string $from): void
    {
        if (!is_dir($from)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $repo->write(substr($file->getPathname(), \strlen($from) + 1), (string) file_get_contents($file->getPathname()));
        }
    }

    /** `status: complete`, or `status: partial (code, …)`, then `<entry point id>  <strongest evidence>` per line. */
    private static function describe(AnalysisResult $result): string
    {
        $codes = array_values(array_unique(array_map(static fn(object $r): string => $r->code, $result->partialReasons)));
        sort($codes);
        $lines = ['status: ' . ($result->isPartial() ? 'partial (' . implode(', ', $codes) . ')' : 'complete')];
        $strengths = [];
        foreach ($result->reached as $reached) {
            $id = $reached->entryPoint->id;
            if (!isset($strengths[$id]) || $reached->strength()->rank() < $strengths[$id]->rank()) {
                $strengths[$id] = $reached->strength();
            }
        }
        ksort($strengths, \SORT_STRING);
        foreach ($strengths as $id => $strength) {
            $lines[] = $id . '  ' . $strength->value;
        }

        return implode("\n", $lines) . "\n";
    }
}
