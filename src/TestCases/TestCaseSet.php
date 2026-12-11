<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

/**
 * The test cases a model wrote for one report: the JSON Schema the model must answer with, and
 * the checks its answer must pass before it is saved (resources/schema/qa-test-cases.v1.json).
 */
final class TestCaseSet
{
    public const string SCHEMA_VERSION = '1.0';
    public const array TYPES = ['happy', 'negative', 'edge'];
    public const array PRIORITIES = ['high', 'medium', 'low'];

    /**
     * The schema of the model's answer. Every property is required and no other is allowed, as
     * strict structured outputs (Anthropic and OpenAI) need.
     *
     * @return array<string, mixed>
     */
    public static function outputSchema(): array
    {
        $strings = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['summary', 'test_cases'],
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'What the release changes and where testing should focus, in two or three sentences.'],
                'test_cases' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['title', 'type', 'priority', 'entry_points', 'related_files', 'preconditions', 'steps', 'expected_result', 'test_data', 'assumptions'],
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'type' => ['type' => 'string', 'enum' => self::TYPES],
                            'priority' => ['type' => 'string', 'enum' => self::PRIORITIES],
                            'entry_points' => $strings + ['description' => 'Entry point ids from the report, such as ep:rest:POST:/V1/carts/mine/items.'],
                            'related_files' => $strings + ['description' => 'Files from the report the case checks; required when entry_points is empty.'],
                            'preconditions' => $strings,
                            'steps' => $strings,
                            'expected_result' => ['type' => 'string'],
                            'test_data' => ['type' => 'string', 'description' => 'Data to use, or an empty string.'],
                            'assumptions' => $strings + ['description' => 'Anything the report does not say that the case had to guess.'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Checks the model's answer.
     *
     * @param list<string> $entryPoints the entry point ids sent to the model
     *
     * @return array{cases: list<array<string, mixed>>, summary: string, errors: list<string>}
     */
    public static function parse(string $answer, array $entryPoints): array
    {
        $answer = trim($answer);
        // Some providers wrap JSON mode answers in a Markdown fence.
        if (1 === preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $answer, $m)) {
            $answer = $m[1];
        }
        $data = json_decode($answer, true);
        if (!\is_array($data)) {
            return ['cases' => [], 'summary' => '', 'errors' => ['The answer is not a JSON object.']];
        }
        $errors = [];
        $summary = \is_string($data['summary'] ?? null) ? trim($data['summary']) : '';
        $rows = $data['test_cases'] ?? null;
        if (!\is_array($rows) || [] === $rows) {
            return ['cases' => [], 'summary' => $summary, 'errors' => ['test_cases must be a non-empty list.']];
        }
        $known = array_flip($entryPoints);
        $cases = [];
        foreach (array_values($rows) as $n => $row) {
            $at = \sprintf('test_cases[%d]', $n);
            if (!\is_array($row)) {
                $errors[] = $at . ' is not an object.';
                continue;
            }
            $case = [
                'id' => \sprintf('TC-%03d', $n + 1),
                'title' => self::text($row['title'] ?? null),
                'type' => self::text($row['type'] ?? null),
                'priority' => self::text($row['priority'] ?? null),
                'entry_points' => self::strings($row['entry_points'] ?? null),
                'related_files' => self::strings($row['related_files'] ?? null),
                'preconditions' => self::strings($row['preconditions'] ?? null),
                'steps' => self::strings($row['steps'] ?? null),
                'expected_result' => self::text($row['expected_result'] ?? null),
                'test_data' => self::text($row['test_data'] ?? null),
                'assumptions' => self::strings($row['assumptions'] ?? null),
            ];
            foreach (['title', 'expected_result'] as $field) {
                if ('' === $case[$field]) {
                    $errors[] = \sprintf('%s.%s is missing.', $at, $field);
                }
            }
            if (!\in_array($case['type'], self::TYPES, true)) {
                $errors[] = \sprintf('%s.type must be one of %s.', $at, implode(', ', self::TYPES));
            }
            if (!\in_array($case['priority'], self::PRIORITIES, true)) {
                $errors[] = \sprintf('%s.priority must be one of %s.', $at, implode(', ', self::PRIORITIES));
            }
            if ([] === $case['steps']) {
                $errors[] = $at . '.steps is empty.';
            }
            if ([] === $case['entry_points'] && [] === $case['related_files']) {
                $errors[] = $at . ' names no entry point and no related file.';
            }
            $unknown = array_values(array_filter($case['entry_points'], static fn(string $id): bool => !isset($known[$id])));
            if ([] !== $unknown) {
                $errors[] = \sprintf('%s.entry_points names %s, which the report does not list; use the ids exactly as given.', $at, implode(', ', $unknown));
            }
            $cases[] = $case;
        }

        return ['cases' => $cases, 'summary' => $summary, 'errors' => $errors];
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn(mixed $v): string => \is_string($v) ? trim($v) : '', $value), static fn(string $v): bool => '' !== $v));
    }
}
