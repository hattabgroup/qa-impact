<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

use QaImpact\Report\Labels;

/**
 * The saved test cases as Markdown (to read, and as the dashboard's HTML) and CSV (to import into
 * a spreadsheet or a test management tool). Model text is escaped: it may hold anything.
 */
final class Renderer
{
    private const array TYPE_LABELS = ['happy' => 'Happy path', 'negative' => 'Negative', 'edge' => 'Edge case'];

    /**
     * @param array<string, mixed> $document a test-cases.json document
     */
    public static function markdown(array $document): string
    {
        $report = self::map($document['report'] ?? null);
        $generator = self::map($document['generator'] ?? null);
        $cases = self::list($document['test_cases'] ?? null);

        $out = \sprintf("# Test cases for %s · %s\n\n", self::line(self::text($report['project'] ?? '')), self::line(self::text($report['id'] ?? '')));
        $out .= \sprintf(
            "%d test case(s), written by %s (%s) on %s UTC from the QA Impact report. An AI model wrote them from the report's evidence: check them before you rely on them.\n\n",
            \count($cases),
            self::line(self::text($generator['model'] ?? '')),
            self::line(self::text($generator['provider'] ?? '')),
            str_replace(['T', 'Z'], [' ', ''], substr(self::text($generator['generated_at'] ?? ''), 0, 16)),
        );
        if ('' !== self::text($document['summary'] ?? '')) {
            $out .= self::line(self::text($document['summary'])) . "\n\n";
        }

        foreach (self::groups($cases) as $heading => $group) {
            $out .= '## ' . $heading . "\n\n";
            foreach ($group as $case) {
                $out .= \sprintf("### %s · %s · %s priority: %s\n\n", self::text($case['id'] ?? ''), self::TYPE_LABELS[self::text($case['type'] ?? '')] ?? self::line(self::text($case['type'] ?? '')), ucfirst(self::line(self::text($case['priority'] ?? ''))), self::line(self::text($case['title'] ?? '')));
                if ([] !== self::strings($case['related_files'] ?? null)) {
                    $out .= '**Files:** ' . implode(', ', array_map(self::code(...), self::strings($case['related_files']))) . "\n\n";
                }
                $out .= self::bullets('Preconditions', self::strings($case['preconditions'] ?? null));
                $steps = self::strings($case['steps'] ?? null);
                if ([] !== $steps) {
                    $out .= "**Steps**\n\n";
                    foreach ($steps as $n => $step) {
                        $out .= \sprintf("%d. %s\n", $n + 1, self::line($step));
                    }
                    $out .= "\n";
                }
                $out .= '**Expected result:** ' . self::line(self::text($case['expected_result'] ?? '')) . "\n\n";
                if ('' !== self::text($case['test_data'] ?? '')) {
                    $out .= '**Test data:** ' . self::line(self::text($case['test_data'])) . "\n\n";
                }
                $out .= self::bullets('Assumptions', self::strings($case['assumptions'] ?? null));
            }
        }

        $missing = self::strings($document['entry_points_without_cases'] ?? null);
        if ([] !== $missing) {
            $out .= "## Entry points without a test case\n\nThe model wrote no test case for these entry points of the report. Check them as the report describes.\n\n" . self::entryPointList($missing);
        }
        $omitted = self::strings($document['entry_points_not_sent'] ?? null);
        if ([] !== $omitted) {
            $out .= \sprintf("## Entry points not sent to the model\n\nThe report has more entry points than one request covers well (%d). These, the weakest or farthest from the change, were left out:\n\n", ReportDigest::MAX_ENTRY_POINTS) . self::entryPointList($omitted);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $document a test-cases.json document
     */
    public static function csv(array $document): string
    {
        $out = fopen('php://memory', 'w+');
        \assert(false !== $out);
        // A byte order mark, so Excel reads the file as UTF-8.
        fwrite($out, "\u{FEFF}");
        $row = static fn(array $fields): int|false => fputcsv($out, $fields, ',', '"', '');
        $row(['ID', 'Type', 'Priority', 'Title', 'Entry points', 'Related files', 'Preconditions', 'Steps', 'Expected result', 'Test data', 'Assumptions']);
        foreach (self::list($document['test_cases'] ?? null) as $case) {
            $numbered = array_map(static fn(int $n, string $step): string => ($n + 1) . '. ' . $step, array_keys(self::strings($case['steps'] ?? null)), self::strings($case['steps'] ?? null));
            $row(array_map(self::cell(...), [
                self::text($case['id'] ?? ''),
                self::text($case['type'] ?? ''),
                self::text($case['priority'] ?? ''),
                self::text($case['title'] ?? ''),
                implode("\n", self::strings($case['entry_points'] ?? null)),
                implode("\n", self::strings($case['related_files'] ?? null)),
                implode("\n", self::strings($case['preconditions'] ?? null)),
                implode("\n", $numbered),
                self::text($case['expected_result'] ?? ''),
                self::text($case['test_data'] ?? ''),
                implode("\n", self::strings($case['assumptions'] ?? null)),
            ]));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * Test cases by the entry points they test, in the order they come; happy, negative, then edge.
     *
     * @param list<array<string, mixed>> $cases
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function groups(array $cases): array
    {
        $groups = [];
        foreach ($cases as $case) {
            $entryPoints = self::strings($case['entry_points'] ?? null);
            $heading = [] === $entryPoints ? 'Other checks' : implode(', ', array_map(self::entryPoint(...), $entryPoints));
            $groups[$heading][] = $case;
        }
        foreach ($groups as &$group) {
            usort($group, static fn(array $a, array $b): int => array_search($a['type'] ?? '', TestCaseSet::TYPES, true) <=> array_search($b['type'] ?? '', TestCaseSet::TYPES, true));
        }

        return $groups;
    }

    /**
     * @param list<string> $ids
     */
    private static function entryPointList(array $ids): string
    {
        return implode('', array_map(static fn(string $id): string => '- ' . self::entryPoint($id) . "\n", $ids)) . "\n";
    }

    private static function entryPoint(string $id): string
    {
        // Stored reports may come from any built-in adapter.
        [$kind, $name] = Labels::builtIn()->entryPoint($id);

        return $kind . ' ' . self::code($name);
    }

    /**
     * @param list<string> $items
     */
    private static function bullets(string $label, array $items): string
    {
        if ([] === $items) {
            return '';
        }

        return '**' . $label . "**\n\n" . implode('', array_map(static fn(string $item): string => '- ' . self::line($item) . "\n", $items)) . "\n";
    }

    /** Model text on one Markdown line, with no HTML of its own. */
    private static function line(string $text): string
    {
        return str_replace(["\r\n", "\r", "\n", '<'], [' ', ' ', ' ', '&lt;'], $text);
    }

    private static function code(string $text): string
    {
        $fence = str_contains($text, '`') ? '``' : '`';

        return $fence . str_replace(["\n", "\r"], ' ', $text) . $fence;
    }

    /** A spreadsheet must not run model text as a formula. */
    private static function cell(string $text): string
    {
        return '' !== $text && str_contains('=+-@', $text[0]) ? "'" . $text : $text;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
