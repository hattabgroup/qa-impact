<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and validates scenario catalogs (`qa-scenarios.yml`, format version 1; JSON Schema in
 * resources/schema/qa-scenarios.v1.json). Several files are merged; ids are unique across them.
 *
 * Every error is collected and reported at once as `file:line: message`. Errors: invalid YAML, an
 * unknown or missing key, a duplicate id, an unknown or malformed selector, an expected outcome
 * without an approved source. Warnings (the catalog still loads): an active scenario without steps
 * or expected outcomes.
 */
final class CatalogLoader
{
    public const int FORMAT_VERSION = 1;

    private const array SCENARIO_KEYS = ['id', 'title', 'owner', 'priority', 'retired', 'entry_points', 'steps', 'expected', 'tests'];

    /** @var list<CatalogIssue> */
    private array $errors = [];

    /** @var list<CatalogIssue> */
    private array $warnings = [];

    /**
     * @param string|null $displayRoot paths under this directory are shown relative to it
     */
    public function __construct(private readonly ?string $displayRoot = null) {}

    /** The catalogs of `scenarios.catalogs`; an empty catalog when none is configured. */
    public static function fromConfig(Config $config): Catalog
    {
        $paths = $config->get('scenarios.catalogs');
        \assert(\is_array($paths));
        $paths = array_values(array_filter($paths, 'is_string'));

        return [] === $paths ? Catalog::empty() : (new self($config->repository->root))->load($paths);
    }

    /**
     * @param list<string> $paths absolute paths
     *
     * @throws CatalogException when any file has errors
     */
    public function load(array $paths): Catalog
    {
        $this->errors = [];
        $this->warnings = [];
        $scenarios = [];
        $files = [];
        /** @var array<string, array{string, int}> $byId lowercase id → file and line of its first use */
        $byId = [];
        foreach ($paths as $path) {
            $display = $this->display($path);
            $text = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
            if (false === $text) {
                throw new InvalidInputException(\sprintf('Scenario catalog not found or not readable: %s', $path));
            }
            [$loaded, $ids] = $this->parseFile($text, $display);
            $files[] = ['path' => $display, 'sha256' => hash('sha256', $text), 'scenarios' => \count($ids)];
            // Ids are reserved even by a scenario with errors, so a duplicate is never hidden behind them.
            foreach ($ids as [$id, $line]) {
                $key = strtolower($id);
                if (isset($byId[$key])) {
                    $this->error($display, $line, \sprintf('duplicate id; already used at %s:%d', $byId[$key][0], $byId[$key][1]), $id);
                    continue;
                }
                $byId[$key] = [$display, $line];
            }
            $scenarios = [...$scenarios, ...$loaded];
        }

        if ([] !== $this->errors) {
            usort($this->errors, static fn(CatalogIssue $a, CatalogIssue $b): int => strcmp($a->sortKey(), $b->sortKey()));

            throw new CatalogException($this->errors);
        }
        usort($scenarios, static fn(Scenario $a, Scenario $b): int => strcmp($a->id, $b->id));
        usort($this->warnings, static fn(CatalogIssue $a, CatalogIssue $b): int => strcmp($a->sortKey(), $b->sortKey()));

        return new Catalog($scenarios, $files, $this->warnings);
    }

    /**
     * @return array{list<Scenario>, list<array{string, int}>} valid scenarios; every id with its line
     */
    private function parseFile(string $text, string $file): array
    {
        try {
            $data = Yaml::parse($text);
        } catch (ParseException $e) {
            $this->error($file, max(1, $e->getParsedLine()), 'invalid YAML: ' . $e->getMessage());

            return [[], []];
        }
        $lines = new YamlLines($text);
        if (!\is_array($data) || array_is_list($data)) {
            $this->error($file, 1, 'a catalog must be a map with "version: 1" and "scenarios"');

            return [[], []];
        }
        foreach (array_diff(array_keys($data), ['version', 'scenarios']) as $key) {
            $this->error($file, $lines->keyLine((string) $key, 1, $lines->count()), \sprintf('unknown key "%s"; a catalog has "version" and "scenarios"', $key));
        }
        if (self::FORMAT_VERSION !== ($data['version'] ?? null)) {
            $this->error($file, $lines->keyLine('version', 1, $lines->count()), \sprintf('"version: %d" is required (got %s)', self::FORMAT_VERSION, json_encode($data['version'] ?? null)));
        }
        $items = $data['scenarios'] ?? null;
        $scenariosLine = $lines->keyLine('scenarios', 1, $lines->count());
        if (!\is_array($items) || !array_is_list($items)) {
            $this->error($file, $scenariosLine, '"scenarios" must be a list');

            return [[], []];
        }

        $starts = $lines->sequenceItems($scenariosLine, $lines->count());
        $scenarios = [];
        $ids = [];
        foreach ($items as $i => $item) {
            $start = $starts[$i] ?? $scenariosLine;
            $end = isset($starts[$i + 1]) ? $starts[$i + 1] - 1 : $lines->count();
            if (\is_array($item) && \is_string($item['id'] ?? null)) {
                $ids[] = [$item['id'], $start];
            }
            $scenario = $this->scenario($item, $file, $start, $end, $lines);
            if (null !== $scenario) {
                $scenarios[] = $scenario;
            }
        }

        return [$scenarios, $ids];
    }

    private function scenario(mixed $item, string $file, int $start, int $end, YamlLines $lines): ?Scenario
    {
        if (!\is_array($item) || array_is_list($item)) {
            $this->error($file, $start, 'a scenario must be a map with id, title, priority and entry_points');

            return null;
        }
        $at = static fn(string $key): int => $lines->keyLine($key, $start, $end) ?: $start;
        $id = $item['id'] ?? null;
        $label = \is_string($id) ? $id : null;
        $errors = \count($this->errors);

        foreach (array_diff(array_keys($item), self::SCENARIO_KEYS) as $key) {
            $this->error($file, $at((string) $key), \sprintf('unknown key "%s"; allowed: %s', $key, implode(', ', self::SCENARIO_KEYS)), $label);
        }
        if (!\is_string($id) || 1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $id)) {
            $this->error($file, $at('id'), '"id" is required: letters, digits, ".", "_" and "-", e.g. CHECKOUT-001', $label);
        }
        $title = $item['title'] ?? null;
        if (!\is_string($title) || '' === trim($title)) {
            $this->error($file, $at('title'), '"title" is required', $label);
        }
        $priority = $item['priority'] ?? null;
        if (!\is_string($priority) || !\in_array($priority, Scenario::PRIORITIES, true)) {
            $this->error($file, $at('priority'), \sprintf('"priority" must be one of %s', implode(', ', Scenario::PRIORITIES)), $label);
        }
        $owner = $item['owner'] ?? null;
        if (null !== $owner && (!\is_string($owner) || '' === trim($owner))) {
            $this->error($file, $at('owner'), '"owner" must be a non-empty string', $label);
        }
        $retired = $item['retired'] ?? false;
        if (!\is_bool($retired)) {
            $this->error($file, $at('retired'), '"retired" must be true or false', $label);
        }

        $selectors = $this->selectors($item['entry_points'] ?? null, true === $retired, $file, $at('entry_points'), $end, $lines, $label);
        $steps = $this->strings($item['steps'] ?? [], 'steps', $file, $at('steps'), $label);
        $expected = $this->expected($item['expected'] ?? [], $file, $at('expected'), $end, $lines, $label);
        $tests = $this->tests($item['tests'] ?? [], $file, $at('tests'), $label);

        if (\count($this->errors) > $errors) {
            return null;
        }
        \assert(\is_string($id) && \is_string($title) && \is_string($priority) && \is_bool($retired));
        if (!$retired && [] === $steps) {
            $this->warnings[] = new CatalogIssue($file, $start, 'no "steps"; the checklist will show the title only', $id);
        }
        if (!$retired && [] === $expected) {
            $this->warnings[] = new CatalogIssue($file, $start, 'no "expected" outcome with an approved source', $id);
        }

        return new Scenario($id, trim($title), \is_string($owner) ? trim($owner) : null, $priority, $retired, $selectors, $steps, $expected, $tests, $file, $start);
    }

    /**
     * @return list<Selector>
     */
    private function selectors(mixed $value, bool $retired, string $file, int $line, int $end, YamlLines $lines, ?string $label): array
    {
        if (null === $value && $retired) {
            return [];
        }
        if (!\is_array($value) || !array_is_list($value) || [] === $value) {
            $this->error($file, $line, \sprintf('"entry_points" must be a non-empty list of selectors such as {rest: "GET /V1/carts/mine"}; selectors: %s', implode(', ', Selector::kinds())), $label);

            return [];
        }
        $itemLines = $lines->sequenceItems($line, $end);
        $selectors = [];
        foreach ($value as $i => $entry) {
            $at = $itemLines[$i] ?? $line;
            if (!\is_array($entry) || 1 !== \count($entry) || !\is_string(array_key_first($entry))) {
                $this->error($file, $at, \sprintf('each entry point selector is a map with one key (%s), e.g. {cron: sales_clean_quotes}', implode(', ', Selector::kinds())), $label);
                continue;
            }
            $kind = array_key_first($entry);
            $raw = $entry[$kind];
            if (!\is_string($raw)) {
                $this->error($file, $at, \sprintf('selector "%s" must have a string value', $kind), $label);
                continue;
            }
            try {
                $selectors[] = Selector::parse($kind, $raw, $at);
            } catch (\InvalidArgumentException $e) {
                $this->error($file, $at, $e->getMessage(), $label);
            }
        }

        return $selectors;
    }

    /**
     * @return list<array{outcome: string, source: array{type: string, ref: string}}>
     */
    private function expected(mixed $value, string $file, int $line, int $end, YamlLines $lines, ?string $label): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            $this->error($file, $line, '"expected" must be a list of {outcome, source: {type, ref}}', $label);

            return [];
        }
        $itemLines = $lines->sequenceItems($line, $end);
        $expected = [];
        foreach ($value as $i => $entry) {
            $at = $itemLines[$i] ?? $line;
            $outcome = \is_array($entry) ? ($entry['outcome'] ?? null) : null;
            if (!\is_string($outcome) || '' === trim($outcome)) {
                $this->error($file, $at, 'expected[' . $i . '] needs an "outcome"', $label);
                continue;
            }
            $source = $entry['source'] ?? null;
            if (!\is_array($source)) {
                $this->error($file, $at, \sprintf('expected[%d] "%s" has no "source"; an expected outcome needs an approved source {type: %s, ref: …}', $i, $outcome, implode('|', Scenario::SOURCE_TYPES)), $label);
                continue;
            }
            $type = $source['type'] ?? null;
            $ref = $source['ref'] ?? null;
            if (!\is_string($type) || !\in_array($type, Scenario::SOURCE_TYPES, true) || !\is_scalar($ref) || '' === trim((string) $ref)) {
                $this->error($file, $at, \sprintf('expected[%d] source needs "type" (%s) and "ref"', $i, implode(', ', Scenario::SOURCE_TYPES)), $label);
                continue;
            }
            foreach (array_diff(array_keys($entry), ['outcome', 'source']) as $key) {
                $this->error($file, $at, \sprintf('expected[%d] has an unknown key "%s"', $i, $key), $label);
            }
            $expected[] = ['outcome' => trim($outcome), 'source' => ['type' => $type, 'ref' => trim((string) $ref)]];
        }

        return $expected;
    }

    /**
     * @return list<array{type: string, ref: string}>
     */
    private function tests(mixed $value, string $file, int $line, ?string $label): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            $this->error($file, $line, '"tests" must be a list of {type, ref}', $label);

            return [];
        }
        $tests = [];
        foreach ($value as $i => $entry) {
            $type = \is_array($entry) ? ($entry['type'] ?? null) : null;
            $ref = \is_array($entry) ? ($entry['ref'] ?? null) : null;
            if (!\is_string($type) || '' === trim($type) || !\is_string($ref) || '' === trim($ref)) {
                $this->error($file, $line, \sprintf('tests[%d] needs "type" (e.g. phpunit) and "ref" (e.g. the test class)', $i), $label);
                continue;
            }
            $tests[] = ['type' => trim($type), 'ref' => ltrim(trim($ref), '\\')];
        }

        return $tests;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value, string $key, string $file, int $line, ?string $label): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            $this->error($file, $line, \sprintf('"%s" must be a list of strings', $key), $label);

            return [];
        }
        $strings = [];
        foreach ($value as $entry) {
            if (!\is_scalar($entry) || '' === trim((string) $entry)) {
                $this->error($file, $line, \sprintf('"%s" must be a list of non-empty strings', $key), $label);

                return [];
            }
            $strings[] = trim((string) $entry);
        }

        return $strings;
    }

    private function error(string $file, int $line, string $message, ?string $scenario = null): void
    {
        $this->errors[] = new CatalogIssue($file, max(1, $line), $message, $scenario);
    }

    private function display(string $path): string
    {
        $root = null === $this->displayRoot ? null : rtrim($this->displayRoot, '/') . '/';

        return null !== $root && str_starts_with($path, $root) ? substr($path, \strlen($root)) : $path;
    }
}
