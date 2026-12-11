<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use QaImpact\TestCases\Writer;
use QaImpact\TestCases\WriterReply;

/**
 * A model that answers with the texts it was given, in turn, and remembers what it was asked.
 */
final class FakeWriter implements Writer
{
    /** @var list<array{system: string, user: string, schema: array<string, mixed>}> */
    public array $requests = [];

    /**
     * @param list<string|\Throwable> $answers
     */
    public function __construct(private array $answers) {}

    /**
     * A valid answer with one test case of each type for each entry point.
     *
     * @param list<string> $entryPoints
     */
    public static function answer(array $entryPoints, string $summary = 'Prices changed.'): string
    {
        $cases = [];
        foreach ($entryPoints as $id) {
            foreach (['happy', 'negative', 'edge'] as $type) {
                $cases[] = [
                    'title' => \sprintf('%s check of %s', $type, $id),
                    'type' => $type,
                    'priority' => 'high',
                    'entry_points' => [$id],
                    'related_files' => [],
                    'preconditions' => ['A simple product with SKU 24-MB01'],
                    'steps' => ['Add the product to the cart', 'Open the cart'],
                    'expected_result' => 'The cart shows the discounted price',
                    'test_data' => '',
                    'assumptions' => [],
                ];
            }
        }

        return json_encode(['summary' => $summary, 'test_cases' => $cases], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    public function provider(): string
    {
        return 'anthropic';
    }

    public function write(string $system, string $user, array $schema): WriterReply
    {
        $this->requests[] = ['system' => $system, 'user' => $user, 'schema' => $schema];
        $answer = array_shift($this->answers) ?? throw new \LogicException('No more answers.');
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return new WriterReply($answer, 'claude-opus-5-5', 1000, 500);
    }
}
