<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Cli;

use PHPUnit\Framework\TestCase;
use QaImpact\Cli\ExitCode;
use QaImpact\Tests\Support\TempDirectory;
use Symfony\Component\Process\Process;

/**
 * report:render --format=summary and --format=comment (v0.2 stage L9.3): the short report for a CI job
 * summary and a pull request comment, on the laravel-shop example's result. Set
 * QA_IMPACT_UPDATE_FIXTURES=1 to rewrite the expected summary after an intended change.
 */
final class ReportRenderSummaryTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin/qa-impact';
    private const string RESULT = __DIR__ . '/../../../examples/laravel-shop/expected/qa-impact.json';
    private const string EXPECTED = __DIR__ . '/../../Fixtures/report/laravel-shop-summary.md';

    public function testTheSummaryHasTheHeaderTheScenariosAndTheEntryPointsWithoutAScenario(): void
    {
        $summary = $this->cli(['report:render', self::RESULT, '--format=summary'])->getOutput();

        if ('1' === getenv('QA_IMPACT_UPDATE_FIXTURES')) {
            file_put_contents(self::EXPECTED, $summary);
        }
        self::assertStringEqualsFile(self::EXPECTED, $summary);
        self::assertStringNotContainsString('<details>', $summary, 'no evidence');
    }

    public function testTheCommentIsTheSummaryAfterAMarkerWithTheResultHash(): void
    {
        $comment = $this->cli(['report:render', self::RESULT, '--format=comment', '--marker=apps/shop'])->getOutput();

        [$marker, $summary] = explode("\n", $comment, 2);
        self::assertMatchesRegularExpression('/^<!-- qa-impact:apps\/shop result:[0-9a-f]{64} -->$/', $marker);
        self::assertStringEqualsFile(self::EXPECTED, $summary);
        self::assertStringStartsWith('<!-- qa-impact:qa-impact result:', $this->cli(['report:render', self::RESULT, '--format=comment'])->getOutput(), 'the default marker');

        // The hash leaves out when the analysis ran, and follows what it found.
        $result = self::example();
        $result['run']['generated_at'] = '2027-01-01T00:00:00Z';
        self::assertSame($marker, $this->firstLine($result, '--marker=apps/shop'), 'another run of the same change');
        $result['uncovered_entry_points'] = \array_slice($result['uncovered_entry_points'], 1);
        self::assertNotSame($marker, $this->firstLine($result, '--marker=apps/shop'), 'a different result');
    }

    public function testLongListsAreCutAndAPartialResultSaysWhy(): void
    {
        $result = self::example();
        $result['status'] = 'partial';
        $result['partial_reasons'] = [['code' => 'max_depth_reached', 'message' => 'The trace stopped at depth 1.']];
        $result['uncovered_entry_points'] = array_map(static fn(int $n): string => 'ep:command:shop:task-' . $n, range(1, 60));

        $summary = $this->render($result, '--format=summary');

        self::assertStringContainsString('**Status: PARTIAL**', $summary);
        self::assertStringContainsString('> - `max_depth_reached` The trace stopped at depth 1.', $summary);
        self::assertStringContainsString('### Entry points without a scenario (60)', $summary);
        self::assertStringContainsString('| command `shop:task-50` |', $summary);
        self::assertStringNotContainsString('shop:task-51', $summary);
        self::assertStringContainsString('… and 10 more entry point(s) in the full report.', $summary);
    }

    public function testAnUnknownFormatOrAnInvalidMarkerIsBadInput(): void
    {
        self::assertStringContainsString('use markdown, html, summary, comment', $this->cli(['report:render', self::RESULT, '--format=pdf'], ExitCode::InvalidInput->value)->getErrorOutput());
        self::assertStringContainsString('Invalid --marker "a -->"', $this->cli(['report:render', self::RESULT, '--format=comment', '--marker=a -->'], ExitCode::InvalidInput->value)->getErrorOutput());
    }

    /**
     * @return array<string, mixed>
     */
    private static function example(): array
    {
        $result = json_decode((string) file_get_contents(self::RESULT), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function render(array $result, string ...$options): string
    {
        $path = TempDirectory::create() . '/qa-impact.json';
        file_put_contents($path, json_encode($result, \JSON_THROW_ON_ERROR));

        return $this->cli(['report:render', $path, ...array_values($options)])->getOutput();
    }

    /**
     * @param array<string, mixed> $result
     */
    private function firstLine(array $result, string $marker): string
    {
        return explode("\n", $this->render($result, '--format=comment', $marker), 2)[0];
    }

    /**
     * @param list<string> $args
     */
    private function cli(array $args, int $expectedExit = 0): Process
    {
        $process = new Process([\PHP_BINARY, self::BIN, ...$args]);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }
}
