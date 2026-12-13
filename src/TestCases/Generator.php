<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

use QaImpact\Cli\Application;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Exception\TransientException;
use QaImpact\Result\PartialReason;
use QaImpact\Store\StoredReport;

/**
 * Writes the test cases for one stored report: the report's digest and the system prompt go to
 * the model, and its answer is checked. An answer that fails the checks is asked for once more,
 * with what was wrong. The prompt is the same for every framework, with notes on each framework
 * the report's analysis read (`resources/prompts/test-cases/<adapter>.md`).
 */
final readonly class Generator
{
    public const string PROMPT = __DIR__ . '/../../resources/prompts/test-cases.md';
    public const string FRAMEWORK_NOTES = __DIR__ . '/../../resources/prompts/test-cases';
    /** What the QA team tests, per adapter; a report without a known adapter tests "a web application" */
    private const array APPLICATIONS = ['magento' => 'a Magento 2 store', 'laravel' => 'a Laravel application'];
    /** The partial reasons that name a changed file no entry point reaches */
    private const array UNTRACED = [PartialReason::UNTRACED_VIEW_FILE, PartialReason::UNTRACED_FILE];
    private const int MAX_ERRORS_SHOWN = 10;

    /**
     * @param \Closure(): \DateTimeImmutable|null $now
     */
    public function __construct(
        private Writer $writer,
        private ?\Closure $now = null,
    ) {}

    /**
     * @param array<mixed> $document the report's qa-impact.json
     *
     * @return array<string, mixed> the test-cases.json document
     */
    public function generate(StoredReport $report, array $document): array
    {
        $digest = ReportDigest::from($report, $document);
        if ([] === $digest->entryPoints && [] === array_filter((array) $digest->data['partial_reasons'], static fn(mixed $r): bool => \is_array($r) && \in_array($r['type'], self::UNTRACED, true))) {
            throw new InvalidInputException('The report reaches no entry point and lists no untraced file: there is nothing to write test cases for.');
        }
        $system = self::systemPrompt($digest->frameworks);
        $user = "Write the test cases for this QA Impact report.\n\n" . $digest->json();
        $schema = TestCaseSet::outputSchema();

        $attempts = 0;
        $inputTokens = $outputTokens = 0;
        $rejected = [];
        do {
            ++$attempts;
            $reply = $this->writer->write($system, [] === $rejected ? $user : $user . "\n\nA previous answer was rejected for these reasons. Write the whole answer again without them:\n- " . implode("\n- ", $rejected), $schema);
            $inputTokens += $reply->inputTokens ?? 0;
            $outputTokens += $reply->outputTokens ?? 0;
            $parsed = TestCaseSet::parse($reply->text, $digest->entryPoints);
            $rejected = \array_slice($parsed['errors'], 0, self::MAX_ERRORS_SHOWN);
        } while ([] !== $rejected && $attempts < 2);
        if ([] !== $rejected) {
            throw new TransientException("The model's answer did not pass the checks, twice: " . implode(' ', $rejected));
        }

        $covered = [];
        foreach ($parsed['cases'] as $case) {
            foreach ((array) $case['entry_points'] as $id) {
                $covered[(string) $id] = true;
            }
        }

        return [
            'schema_version' => TestCaseSet::SCHEMA_VERSION,
            'report' => ['project' => $report->project, 'id' => $report->id, 'result_sha256' => $report->resultSha256],
            'generator' => [
                'tool' => 'qa-impact',
                'tool_version' => Application::VERSION,
                'provider' => $this->writer->provider(),
                'model' => $reply->model,
                'generated_at' => (null === $this->now ? new \DateTimeImmutable() : ($this->now)())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'attempts' => $attempts,
                'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
            ],
            'summary' => $parsed['summary'],
            'test_cases' => $parsed['cases'],
            'entry_points_without_cases' => array_values(array_filter($digest->entryPoints, static fn(string $id): bool => !isset($covered[$id]))),
            'entry_points_not_sent' => $digest->omitted,
        ];
    }

    /**
     * @param list<string> $frameworks the adapters of the report
     */
    public static function systemPrompt(array $frameworks): string
    {
        $applications = [];
        $notes = '';
        foreach ($frameworks as $framework) {
            if (isset(self::APPLICATIONS[$framework])) {
                $applications[] = self::APPLICATIONS[$framework];
            }
            $file = self::FRAMEWORK_NOTES . '/' . $framework . '.md';
            if (1 === preg_match('/^[a-z][a-z0-9_]*$/', $framework) && is_file($file)) {
                $notes .= "\n" . (string) file_get_contents($file);
            }
        }

        return strtr((string) file_get_contents(self::PROMPT), [
            '{{application}}' => [] === $applications ? 'a web application' : implode(' and ', $applications),
            '{{framework_notes}}' => $notes,
        ]);
    }
}
