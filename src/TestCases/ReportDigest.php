<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

use QaImpact\Store\StoredReport;

/**
 * What the model reads: the parts of a stored report a tester needs, without the analysis'
 * bookkeeping. Large reports are cut down to stay within what a model reads and answers well;
 * whatever is left out is recorded, never dropped silently.
 */
final readonly class ReportDigest
{
    /** Entry points sent to the model; the strongest and nearest first. */
    public const int MAX_ENTRY_POINTS = 60;
    /** Longer evidence paths keep their first and last steps. */
    public const int MAX_STEPS = 8;
    private const int MAX_FILES = 300;
    private const int MAX_COMMITS = 100;

    /**
     * @param array<string, mixed> $data        the digest, as sent to the model
     * @param list<string>         $entryPoints the ids of the entry points sent
     * @param list<string>         $omitted     the ids of the entry points left out (MAX_ENTRY_POINTS)
     * @param list<string>         $frameworks  the adapters the analysis ran (`tool.adapters`), e.g. magento, laravel
     */
    private function __construct(
        public array $data,
        public array $entryPoints,
        public array $omitted,
        public array $frameworks,
    ) {}

    /**
     * @param array<mixed> $document the report's qa-impact.json
     */
    public static function from(StoredReport $report, array $document): self
    {
        $entryPoints = self::rows($document['entry_points'] ?? null);
        usort($entryPoints, static fn(array $a, array $b): int => [self::strengthRank($a), self::int($a['hops'] ?? null)] <=> [self::strengthRank($b), self::int($b['hops'] ?? null)]);
        $sent = \array_slice($entryPoints, 0, self::MAX_ENTRY_POINTS);
        $omitted = array_map(static fn(array $e): string => self::text($e['id'] ?? null), \array_slice($entryPoints, self::MAX_ENTRY_POINTS));
        $shortened = false;

        $changes = self::rows($document['changes'] ?? null);
        $commits = $report->commits;
        $adapters = \is_array($document['tool'] ?? null) && \is_array($document['tool']['adapters'] ?? null) ? $document['tool']['adapters'] : [];
        $frameworks = array_values(array_filter(array_map(static fn(mixed $name): string => (string) $name, array_keys($adapters)), static fn(string $name): bool => '' !== $name));
        $data = [
            'project' => $report->project,
            'frameworks' => $frameworks,
            'report' => $report->id,
            'environment' => $report->environment,
            'status' => $report->status,
            'commits' => array_map(static fn(array $c): string => substr($c['sha'], 0, 10) . ' ' . $c['subject'], \array_slice($commits, 0, self::MAX_COMMITS)),
            'merge_requests' => array_map(static fn(array $d): array => [
                'merge_request' => $d['merge_request'] ?? null,
                'title' => self::text($d['title'] ?? null),
                'files' => \array_slice(self::strings($d['files'] ?? null), 0, 50),
                'entry_points' => self::strings($d['entry_points'] ?? null),
            ], self::rows(\is_array($document['deployment'] ?? null) ? ($document['deployment']['deliveries'] ?? null) : null)),
            'changed_files' => array_map(static fn(array $c): string => self::text($c['status'] ?? null) . ' ' . self::text($c['path'] ?? null), \array_slice($changes, 0, self::MAX_FILES)),
            'changed_symbols' => array_map(static fn(array $s): string => self::text($s['symbol'] ?? null) . ' (' . str_replace('_', ' ', self::text($s['change'] ?? null)) . ')', \array_slice(self::rows($document['changed_symbols'] ?? null), 0, self::MAX_FILES)),
            'configuration_changes' => array_map(static fn(array $c): array => [
                'change' => self::text($c['change'] ?? null),
                'kind' => self::text($c['kind'] ?? null),
                'source' => self::text($c['source'] ?? null),
                'target' => self::text($c['target'] ?? null),
                'via' => $c['via'] ?? null,
                'areas' => self::strings($c['areas'] ?? null),
            ], self::rows($document['config_changes'] ?? null)),
            'entry_points' => array_map(static function (array $e) use (&$shortened): array {
                $paths = self::rows($e['paths'] ?? null);
                usort($paths, static fn(array $a, array $b): int => self::int($a['hops'] ?? null) <=> self::int($b['hops'] ?? null));
                $steps = array_map(self::step(...), self::rows($paths[0]['steps'] ?? null));
                if (\count($steps) > self::MAX_STEPS) {
                    $half = intdiv(self::MAX_STEPS, 2);
                    $steps = [...\array_slice($steps, 0, $half), \sprintf('… %d more step(s) …', \count($steps) - 2 * $half), ...\array_slice($steps, -$half)];
                    $shortened = true;
                }

                return [
                    'id' => self::text($e['id'] ?? null),
                    'kind' => self::text($e['kind'] ?? null),
                    'area' => self::text($e['area'] ?? null),
                    'handler' => self::text($e['target'] ?? null),
                    'module' => $e['module'] ?? null,
                    'evidence' => self::text($e['strength'] ?? null),
                    'changed_code_reached' => self::text($paths[0]['seed'] ?? null),
                    'path_from_entry_point_to_change' => $steps,
                ];
            }, $sent),
            'existing_qa_scenarios' => array_map(static fn(array $s): array => [
                'title' => self::text($s['title'] ?? null),
                'priority' => self::text($s['priority'] ?? null),
                'steps' => self::strings($s['steps'] ?? null),
                'entry_points' => array_values(array_unique(array_map(static fn(array $m): string => self::text($m['finding'] ?? null), self::rows($s['matched_by'] ?? null)))),
            ], self::rows($document['scenarios'] ?? null)),
            'partial_reasons' => array_map(static fn(array $r): array => [
                'type' => self::text($r['code'] ?? null),
                'message' => self::text($r['message'] ?? null),
                'file' => $r['path'] ?? null,
            ], self::rows($document['partial_reasons'] ?? null)),
        ];
        $data['limits'] = [
            'entry_points_in_report' => \count($entryPoints),
            'entry_points_sent' => \count($sent),
            'changed_files_in_report' => \count($changes),
            'commits_in_report' => \count($commits),
            'long_paths_shortened' => $shortened,
        ];

        return new self($data, array_map(static fn(array $e): string => self::text($e['id'] ?? null), $sent), $omitted, $frameworks);
    }

    public function json(): string
    {
        return json_encode($this->data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $step
     */
    private static function step(array $step): string
    {
        $via = self::text($step['via'] ?? null);
        $at = self::text($step['path'] ?? null);
        $line = $step['line'] ?? null;

        return \sprintf(
            '%s → %s [%s%s]%s',
            self::text($step['from'] ?? null),
            self::text($step['to'] ?? null),
            str_replace('_', ' ', self::text($step['kind'] ?? null)),
            '' === $via ? '' : ', ' . $via,
            '' === $at ? '' : ' at ' . $at . (\is_int($line) ? ':' . $line : ''),
        );
    }

    /**
     * @param array<mixed> $entryPoint
     */
    private static function strengthRank(array $entryPoint): int
    {
        return match ($entryPoint['strength'] ?? null) {
            'proven' => 0,
            'inferred' => 1,
            default => 2,
        };
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $value): array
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

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : \PHP_INT_MAX;
    }
}
