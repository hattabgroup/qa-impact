<?php

declare(strict_types=1);

namespace QaImpact\Report;

use QaImpact\Adapter\KindRegistry;
use QaImpact\Scenario\QuestionBuilder;

/**
 * Renders the result document (decoded JSON v1) as the QA checklist. Input is the JSON only, so
 * the report can never disagree with it (`report:render` re-renders a saved document).
 *
 * Order: what to test first (scenarios to run, then entry points without a scenario, each with a
 * question), then what changed, linked tests, the evidence for every entry point, what the trace
 * could not follow, affected modules and coverage. Every finding id of the JSON appears exactly
 * once as an `<a id="…">` anchor.
 */
final class MarkdownRenderer
{
    private const int PARTIAL_REASONS_SHOWN = 10;
    private const int POSSIBLE_CALLERS_SHOWN = 15;
    private const int STOPPED_SHOWN = 25;
    private const int MODULES_SHOWN = 40;
    private const int OTHER_SEEDS_SHOWN = 5;

    private const int COVERAGE_TESTS_SHOWN = 20;
    /** Rows per table in summary(): a pull request comment holds at most 65,536 characters. */
    private const int SUMMARY_ROWS = 50;

    /** Hops whose `via` only repeats the two classes the step already names (the JSON keeps it). */
    private const array SELF_EXPLAINING_HOPS = ['di_preference', 'extends', 'implements', 'inherited', 'member'];

    private readonly Labels $labels;

    /** @var array<string, array<string, mixed>> */
    private array $entryPoints = [];

    /** @var array<string, array<string, mixed>> */
    private array $seeds = [];

    /** @var array<string, array<string, mixed>> */
    private array $tests = [];

    /**
     * @param ?KindRegistry $kinds the entry point kinds to name; every built-in adapter's by default
     */
    public function __construct(?KindRegistry $kinds = null)
    {
        $this->labels = new Labels($kinds ?? KindRegistry::builtIn());
    }

    /**
     * @param array<string, mixed> $doc
     */
    public function render(array $doc): string
    {
        $this->entryPoints = self::byId($doc['entry_points'] ?? []);
        $this->seeds = self::byId($doc['seeds'] ?? []);
        $this->tests = self::byId($doc['tests'] ?? []);

        $out = [];
        $this->header($doc, $out);
        $this->deliveries($doc, $out);
        $this->scenarios($doc, $out);
        $this->uncovered($doc, $out);
        $this->changedCode($doc, $out);
        $this->linkedTests($doc, $out);
        $this->evidence($out);
        $this->unresolved($doc, $out);
        $this->possibleCallers($doc, $out);
        $this->stopped($doc, $out);
        $this->modules($doc, $out);
        $this->coverage($doc, $out);

        return implode("\n", $out) . "\n";
    }

    /**
     * The short form for a CI job summary or a pull request comment: the header, the scenarios to run
     * and the entry points without a scenario, at most SUMMARY_ROWS rows each, with no evidence. It
     * points to the full report for the rest.
     *
     * @param array<string, mixed> $doc
     */
    public function summary(array $doc): string
    {
        $this->entryPoints = self::byId($doc['entry_points'] ?? []);
        $this->seeds = self::byId($doc['seeds'] ?? []);
        $this->tests = self::byId($doc['tests'] ?? []);

        $out = [];
        $this->header($doc, $out);
        $out[0] = '#' . $out[0];

        $scenarios = self::list($doc['scenarios'] ?? []);
        $out[] = '';
        $out[] = \sprintf('### Scenarios to run (%d)', \count($scenarios));
        $out[] = '';
        if ([] === $scenarios) {
            $out[] = 'No catalog scenario matches this change.';
        } else {
            $out[] = '| Scenario | Business priority | Evidence | Reached via |';
            $out[] = '|---|---|---|---|';
            foreach (\array_slice($scenarios, 0, self::SUMMARY_ROWS) as $scenario) {
                $best = self::list($scenario['matched_by'] ?? [])[0] ?? [];
                $out[] = \sprintf(
                    '| %s %s | %s | %s | %s |',
                    self::cell($scenario['scenario'] ?? ''),
                    self::cell($scenario['title'] ?? ''),
                    self::cell($scenario['priority'] ?? ''),
                    self::cell($scenario['strength'] ?? ''),
                    $this->findingLabel(self::text($best['finding'] ?? ''), $best['hops'] ?? null),
                );
            }
            self::more($out, \count($scenarios), 'scenario(s)');
        }

        $uncovered = self::strings($doc['uncovered_entry_points'] ?? []);
        $out[] = '';
        $out[] = \sprintf('### Entry points without a scenario (%d)', \count($uncovered));
        $out[] = '';
        if ([] === $uncovered) {
            $out[] = 'Every reached entry point is covered by a scenario above.';
        } else {
            $out[] = 'No catalog scenario names these. For each one: **' . QuestionBuilder::ASK . '**';
            $out[] = '';
            $out[] = '| Entry point | Evidence | Hops |';
            $out[] = '|---|---|---|';
            usort($uncovered, fn(string $a, string $b): int => [$this->labels->kindRank(Labels::kindOf($a)), Labels::kindOf($a)] <=> [$this->labels->kindRank(Labels::kindOf($b)), Labels::kindOf($b)]);
            foreach (\array_slice($uncovered, 0, self::SUMMARY_ROWS) as $id) {
                $ep = $this->entryPoints[$id] ?? [];
                $out[] = \sprintf('| %s | %s | %d |', $this->entryPointLabel($id), self::cell($ep['strength'] ?? ''), (int) ($ep['hops'] ?? 0));
            }
            self::more($out, \count($uncovered), 'entry point(s)');
        }
        $out[] = '';
        $out[] = 'The full report, with each scenario\'s steps and the path from each entry point to the changed code, is in `qa-impact.md`.';

        return implode("\n", $out) . "\n";
    }

    /**
     * @param list<string> $out
     */
    private static function more(array &$out, int $count, string $what): void
    {
        if ($count > self::SUMMARY_ROWS) {
            $out[] = '';
            $out[] = \sprintf('… and %d more %s in the full report.', $count - self::SUMMARY_ROWS, $what);
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function header(array $doc, array &$out): void
    {
        $input = self::map($doc['input'] ?? []);
        $tool = self::map($doc['tool'] ?? []);
        $partial = 'partial' === ($doc['status'] ?? null);
        $scenarios = self::list($doc['scenarios'] ?? []);
        $uncovered = self::strings($doc['uncovered_entry_points'] ?? []);
        $catalogs = self::list($input['catalogs'] ?? []);

        $deployment = self::map($doc['deployment'] ?? null);
        if ([] !== $deployment) {
            // "dev deploy 9e1c2ab..77b0c1e — 3 merge request(s) or push(es)"
            $environment = self::text($deployment['environment'] ?? '');
            $out[] = \sprintf(
                '# QA Impact — %s%s %s..%s — %d merge request(s) or push(es)',
                '' === $environment ? '' : $environment . ' ',
                self::text($input['mode'] ?? ''),
                self::short(self::map($input['base'] ?? [])),
                self::short(self::map($input['head'] ?? [])),
                \count(self::list($deployment['deliveries'] ?? [])),
            );
        } else {
            $out[] = \sprintf('# QA Impact — %s..%s (%s)', self::short(self::map($input['base'] ?? [])), self::short(self::map($input['head'] ?? [])), str_replace('_', ' ', self::text($input['mode'] ?? '')));
        }
        $out[] = '';
        $out[] = \sprintf(
            '**Status: %s** · %d scenario(s) to run · %d entry point(s) without a scenario · %d entry point(s) reached · %d changed symbol(s) · %s %s',
            $partial ? 'PARTIAL' : 'COMPLETE',
            \count($scenarios),
            \count($uncovered),
            \count($this->entryPoints),
            \count(self::list($doc['changed_symbols'] ?? [])),
            self::text($tool['name'] ?? 'qa-impact'),
            self::text($tool['version'] ?? ''),
        );
        if ($partial) {
            $out[] = '';
            $out[] = '> **Partial result.** Something the analysis needed could not be read or followed, so entry points may be missing:';
            // At most PARTIAL_REASONS_SHOWN per code: a large front-end change has one reason per file.
            $shown = [];
            foreach (self::list($doc['partial_reasons'] ?? []) as $reason) {
                $code = self::text($reason['code'] ?? '');
                $shown[$code] = ($shown[$code] ?? 0) + 1;
                if ($shown[$code] > self::PARTIAL_REASONS_SHOWN) {
                    continue;
                }
                $location = isset($reason['path']) ? ' (' . self::code(self::text($reason['path']) . (isset($reason['line']) ? ':' . self::text($reason['line']) : '')) . ')' : '';
                $out[] = '> - `' . $code . '` ' . self::text($reason['message'] ?? '') . $location;
            }
            foreach ($shown as $code => $count) {
                if ($count > self::PARTIAL_REASONS_SHOWN) {
                    $out[] = \sprintf('> - … and %d more `%s` (all are in qa-impact.json, `partial_reasons`)', $count - self::PARTIAL_REASONS_SHOWN, $code);
                }
            }
        }
        foreach (self::strings($input['warnings'] ?? []) as $warning) {
            $out[] = '';
            $out[] = '> **Warning.** ' . self::line($warning);
        }
        if ('rollback' === ($input['mode'] ?? null)) {
            $out[] = '';
            $out[] = '> **Rollback.** The deployed revision is older than the previous one: the merge requests below were taken away. Check that what they changed is back to how it was before them.';
        }
        $out[] = '';
        if ([] === $catalogs) {
            $out[] = '> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.';
        } else {
            $out[] = '> Scenario catalog: ' . implode(', ', array_map(static fn(array $c): string => self::code($c['path'] ?? '') . ' (' . (int) ($c['scenarios'] ?? 0) . ')', $catalogs)) . '.';
        }
    }

    /**
     * A deployed range: what each merge request (or set of direct pushes) leads to, so QA can test
     * and sign off ticket by ticket. The combined checklist follows.
     *
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function deliveries(array $doc, array &$out): void
    {
        $deployment = self::map($doc['deployment'] ?? null);
        if ([] === $deployment) {
            return;
        }
        $deliveries = self::list($deployment['deliveries'] ?? []);
        $titles = [];
        foreach (self::list($doc['scenarios'] ?? []) as $scenario) {
            $titles[self::text($scenario['id'] ?? '')] = self::text($scenario['scenario'] ?? '') . ' ' . self::text($scenario['title'] ?? '');
        }
        $rollback = 'rollback' === (self::map($doc['input'] ?? [])['mode'] ?? null);
        $out[] = '';
        $out[] = \sprintf('## %s (%d)', $rollback ? 'Merge requests taken away' : 'Merge requests in this deployment', \count($deliveries));
        $out[] = '';
        if ([] === $deliveries) {
            $out[] = 'Nothing new was deployed: the deployed revision is the same as the previous one.';

            return;
        }
        $out[] = 'What each merge request\'s own files lead to. A file several merge requests changed counts for each of them. The combined checklist follows.';
        foreach ($deliveries as $delivery) {
            $commits = self::strings($delivery['commits'] ?? []);
            $files = self::strings($delivery['files'] ?? []);
            $mergeRequest = self::text($delivery['merge_request'] ?? '');
            $branch = self::text($delivery['branch'] ?? '');
            $name = match (true) {
                // GitLab's group/project!42 as !42; GitHub's #42 as it is.
                '' !== $mergeRequest => (str_starts_with($mergeRequest, '#') ? $mergeRequest : '!' . substr($mergeRequest, (int) strrpos($mergeRequest, '!') + 1)) . ' ' . self::text($delivery['title'] ?? ''),
                '' !== $branch => 'Branch ' . $branch,
                default => self::text($delivery['title'] ?? ''),
            };
            $out[] = '';
            $out[] = \sprintf(
                '### %s',
                self::line($name) . ('' !== $mergeRequest && '' !== $branch && $branch !== self::text($delivery['title'] ?? '') ? ' (branch ' . self::code($branch) . ')' : ''),
            );
            $out[] = '';
            $out[] = \sprintf('%d commit(s) · %d file(s)%s', \count($commits), \count($files), '' === $mergeRequest ? '' : ' · ' . self::code($mergeRequest));
            $out[] = '';
            $scenarios = self::strings($delivery['scenarios'] ?? []);
            $uncovered = self::strings($delivery['uncovered_entry_points'] ?? []);
            $untraced = self::strings($delivery['untraced_view_files'] ?? []);
            $reached = self::strings($delivery['entry_points'] ?? []);
            if ([] !== $scenarios) {
                $out[] = '- **Scenarios to run:** ' . implode(', ', array_map(static fn(string $id): string => '[' . self::line($titles[$id] ?? substr($id, 4)) . '](#' . self::attr($id) . ')', $scenarios));
            }
            if ([] !== $uncovered) {
                $out[] = '- **Entry points without a scenario:** ' . implode(', ', array_map(fn(string $id): string => $this->entryPointLabel($id) . ' ([question](#q:' . self::attr($id) . '))', $uncovered));
            }
            if ([] !== $untraced) {
                $out[] = '- **Not traced to a page, check by hand:** ' . implode(', ', array_map(static fn(string $f): string => self::code($f), $untraced));
            }
            if ([] === $reached && [] === $untraced) {
                $out[] = '- No entry point is reached from its files' . ([] === $files ? '.' : ': ' . implode(', ', array_map(static fn(string $f): string => self::code($f), \array_slice($files, 0, 5))) . (\count($files) > 5 ? \sprintf(' and %d more.', \count($files) - 5) : '.'));
            } elseif ([] === $scenarios && [] === $uncovered && [] !== $reached) {
                $out[] = \sprintf('- Reaches %d entry point(s), all covered by scenarios matched through other changes.', \count($reached));
            }
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function scenarios(array $doc, array &$out): void
    {
        $scenarios = self::list($doc['scenarios'] ?? []);
        $out[] = '';
        $out[] = \sprintf('## Scenarios to run (%d)', \count($scenarios));
        $out[] = '';
        if ([] === $scenarios) {
            $out[] = 'No catalog scenario matches this change.';

            return;
        }
        $out[] = 'Sorted by business priority, then evidence strength.';
        $out[] = '';
        $out[] = '| Scenario | Business priority | Evidence | Reached via |';
        $out[] = '|---|---|---|---|';
        foreach ($scenarios as $scenario) {
            $best = self::list($scenario['matched_by'] ?? [])[0] ?? [];
            $out[] = \sprintf(
                '| <a id="%s"></a>%s %s | %s | %s | %s |',
                self::attr($scenario['id'] ?? ''),
                self::cell($scenario['scenario'] ?? ''),
                self::cell($scenario['title'] ?? ''),
                self::cell($scenario['priority'] ?? ''),
                self::cell($scenario['strength'] ?? ''),
                $this->findingLabel(self::text($best['finding'] ?? ''), $best['hops'] ?? null),
            );
        }
        foreach ($scenarios as $scenario) {
            $out[] = '';
            $out[] = \sprintf('### %s — %s', self::text($scenario['scenario'] ?? ''), self::text($scenario['title'] ?? ''));
            $out[] = '';
            $catalog = self::map($scenario['catalog'] ?? []);
            $out[] = \sprintf(
                'Priority **%s**%s · catalog %s',
                self::text($scenario['priority'] ?? ''),
                null === ($scenario['owner'] ?? null) ? '' : ' · owner ' . self::text($scenario['owner']),
                self::code(self::text($catalog['path'] ?? '') . ':' . self::text($catalog['line'] ?? '')),
            );
            $steps = self::strings($scenario['steps'] ?? []);
            if ([] !== $steps) {
                $out[] = '';
                $out[] = '**Steps**';
                $out[] = '';
                foreach ($steps as $i => $step) {
                    $out[] = ($i + 1) . '. ' . self::line($step);
                }
            }
            $expected = self::list($scenario['expected'] ?? []);
            if ([] !== $expected) {
                $out[] = '';
                $out[] = '**Expected**';
                $out[] = '';
                foreach ($expected as $e) {
                    $source = self::map($e['source'] ?? []);
                    $out[] = '- ' . self::line(self::text($e['outcome'] ?? '')) . ' — source: ' . self::text($source['type'] ?? '') . ' ' . self::line(self::text($source['ref'] ?? ''));
                }
            }
            $tests = self::strings($scenario['tests'] ?? []);
            if ([] !== $tests) {
                $out[] = '';
                $out[] = '**Linked tests:** ' . implode(' · ', array_map(fn(string $id): string => $this->testLabel($id), $tests));
            }
            $matches = self::list($scenario['matched_by'] ?? []);
            $out[] = '';
            $out[] = '**Why:** ' . $this->why($matches[0] ?? []);
            if (\count($matches) > 1) {
                $out[] = '';
                $out[] = 'Also matched: ' . implode('; ', array_map(fn(array $m): string => self::code($m['selector'] ?? '') . ' → ' . $this->findingLabel(self::text($m['finding'] ?? ''), $m['hops'] ?? null) . ' (' . self::text($m['strength'] ?? '') . ')', \array_slice($matches, 1))) . '.';
            }
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function uncovered(array $doc, array &$out): void
    {
        $questions = [];
        foreach (self::list($doc['questions'] ?? []) as $question) {
            $questions[self::text($question['entry_point'] ?? '')] = $question;
        }
        $uncovered = self::strings($doc['uncovered_entry_points'] ?? []);
        $out[] = '';
        $out[] = \sprintf('## Entry points without a scenario (%d)', \count($uncovered));
        $out[] = '';
        if ([] === $uncovered) {
            $out[] = 'Every reached entry point is covered by a scenario above.';

            return;
        }
        $out[] = 'The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **' . QuestionBuilder::ASK . '** The answer becomes a new or extended scenario.';

        $byKind = [];
        foreach ($uncovered as $id) {
            $byKind[Labels::kindOf($id)][] = $id;
        }
        uksort($byKind, fn(string $a, string $b): int => [$this->labels->kindRank($a), $a] <=> [$this->labels->kindRank($b), $b]);
        foreach ($byKind as $ids) {
            $out[] = '';
            $out[] = \sprintf('### %s (%d)', $this->labels->entryPoint($ids[0])[0], \count($ids));
            $out[] = '';
            foreach ($ids as $id) {
                $ep = $this->entryPoints[$id] ?? [];
                $question = $questions[$id] ?? [];
                $out[] = \sprintf(
                    '- <a id="%s"></a>%s — %s, %d hop(s) · [evidence](#%s)',
                    self::attr($question['id'] ?? ''),
                    $this->entryPointLabel($id),
                    self::text($ep['strength'] ?? ''),
                    (int) ($ep['hops'] ?? 0),
                    self::attr($id),
                );
                // The common ask is stated once above; each item shows its own evidence.
                $text = self::text($question['text'] ?? '');
                $out[] = '  ' . self::line(trim(str_ends_with($text, QuestionBuilder::ASK) ? substr($text, 0, -\strlen(QuestionBuilder::ASK)) : $text));
            }
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function changedCode(array $doc, array &$out): void
    {
        $symbols = self::list($doc['changed_symbols'] ?? []);
        $config = self::list($doc['config_changes'] ?? []);
        $out[] = '';
        $out[] = '## What changed';
        $out[] = '';
        $packages = [];
        foreach (self::list($doc['changes'] ?? []) as $change) {
            if (1 === preg_match('#^vendor/([^/]+/[^/]+)/#', self::text($change['path'] ?? ''), $m)) {
                $packages[$m[1]] = ($packages[$m[1]] ?? 0) + 1;
            }
        }
        if ([] !== $packages) {
            ksort($packages, \SORT_STRING);
            $out[] = \sprintf('### Composer packages (%d)', \count($packages));
            $out[] = '';
            $out[] = 'Files that differ inside packages composer.lock installed, upgraded or removed. Their paths are under `vendor/`, which is not in the project\'s Git: the evidence below cites them there.';
            $out[] = '';
            foreach ($packages as $name => $count) {
                $out[] = \sprintf('- %s: %d file(s)', self::code($name), $count);
            }
            $out[] = '';
        }
        $out[] = \sprintf('### Changed symbols (%d)', \count($symbols));
        $out[] = '';
        if ([] === $symbols) {
            $out[] = 'No PHP symbol changed.';
        } else {
            $out[] = '| Change | Symbol | Location |';
            $out[] = '|---|---|---|';
            foreach ($symbols as $symbol) {
                $location = self::map($symbol['head'] ?? null ?: ($symbol['base'] ?? []));
                $out[] = \sprintf('| %s | <a id="%s"></a>%s | %s |', self::cell(str_replace('_', ' ', self::text($symbol['change'] ?? ''))), self::attr($symbol['id'] ?? ''), self::code($symbol['symbol'] ?? ''), self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')));
            }
        }
        if ([] === $config) {
            return;
        }
        $out[] = '';
        $out[] = \sprintf('### Configuration changes (%d)', \count($config));
        $out[] = '';
        foreach ($config as $change) {
            $location = self::map($change['location'] ?? []);
            $out[] = \sprintf(
                '- <a id="%s"></a>%s %s %s → %s [%s] — %s%s',
                self::attr($change['id'] ?? ''),
                self::text($change['change'] ?? ''),
                str_replace('_', ' ', self::text($change['kind'] ?? '')),
                self::code($change['source'] ?? ''),
                self::code($change['target'] ?? ''),
                implode(', ', self::strings($change['areas'] ?? [])),
                self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')),
                null === ($change['via'] ?? null) ? '' : ' (' . self::line(self::text($change['via'])) . ')',
            );
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function linkedTests(array $doc, array &$out): void
    {
        $tests = self::list($doc['tests'] ?? []);
        if ([] === $tests) {
            return;
        }
        $out[] = '';
        $out[] = \sprintf('## Linked automated tests (%d)', \count($tests));
        $out[] = '';
        $covered = [] !== array_filter($tests, static fn(array $t): bool => 'covers_change' === ($t['link'] ?? null) || isset($t['executions']));
        $out[] = $covered
            ? 'Tests that statically reference the changed code, tests a matched scenario declares, and tests that executed the changed code according to test coverage.'
            : 'Tests that statically reference the changed code, and tests a matched scenario declares.';
        $out[] = '';
        // Tests linked only by coverage can be most of a suite (a changed middleware): show the first
        // ones; the JSON result keeps all. Tests linked otherwise are always shown (scenarios link to them).
        $coverageOnly = 0;
        $hidden = 0;
        foreach ($tests as $test) {
            if ('covers_change' === ($test['link'] ?? null) && ++$coverageOnly > self::COVERAGE_TESTS_SHOWN) {
                ++$hidden;
                continue;
            }
            $references = self::list($test['references'] ?? []);
            $detail = match (self::text($test['link'] ?? '')) {
                'references_change' => \sprintf(
                    'references %s (%s)%s',
                    implode(', ', array_map(static fn(array $r): string => self::code(Labels::shortSymbol(self::text($r['symbol'] ?? ''))) . ' at ' . self::code(self::text($r['path'] ?? '') . ':' . self::text($r['line'] ?? '')), \array_slice($references, 0, 2))),
                    self::text($test['strength'] ?? ''),
                    (int) ($test['reference_count'] ?? 0) > 2 ? \sprintf(', %d references in all', (int) $test['reference_count']) : '',
                ),
                'covers_change' => 'executed the changed code (coverage, proven)' . (false === ($test['indexed'] ?? null) ? ', **not found in the index**' : ''),
                default => 'declared in the catalog' . (false === ($test['indexed'] ?? null) ? ', **not found in the index**' : ''),
            };
            $detail .= self::executions($test);
            $declared = self::strings($test['declared_by'] ?? []);
            $out[] = \sprintf(
                '- <a id="%s"></a>%s %s — %s%s',
                self::attr($test['id'] ?? ''),
                self::text($test['type'] ?? ''),
                self::code($test['ref'] ?? ''),
                $detail,
                [] === $declared ? '' : ' · declared by ' . implode(', ', array_map(static fn(string $s): string => '[' . substr($s, 4) . '](#' . self::attr($s) . ')', $declared)),
            );
        }
        if ($hidden > 0) {
            $out[] = \sprintf('- … and %d more tests linked by coverage (%d in all); the JSON result lists every one.', $hidden, $coverageOnly);
        }
    }

    /**
     * The coverage evidence of a test: the changed symbols it executed, and in which test methods.
     *
     * @param array<string, mixed> $test
     */
    private static function executions(array $test): string
    {
        $executions = self::list($test['executions'] ?? []);
        if ([] === $executions) {
            return '';
        }
        $count = (int) ($test['execution_count'] ?? \count($executions));

        return \sprintf(
            '; ran %s%s',
            implode(', ', array_map(static fn(array $e): string => self::code(Labels::shortSymbol(self::text($e['symbol'] ?? ''))) . ' (' . self::code(self::text($e['path'] ?? '') . ':' . self::text($e['lines'] ?? '')) . ') in ' . self::code(self::testMethod(self::text($e['test'] ?? ''))), \array_slice($executions, 0, 2))),
            $count > 2 ? \sprintf(', %d executions in all', $count) : '',
        );
    }

    /** `Acme\FooTest::testBar with data set #1` → `testBar with data set #1`; a .phpt name as is. */
    private static function testMethod(string $name): string
    {
        $separator = strpos($name, '::');

        return false === $separator ? $name : substr($name, $separator + 2);
    }

    /**
     * One collapsed block per entry point: the shortest path down to the changed code. Steps use
     * short class names (the file path identifies them; the JSON has the full names).
     *
     * @param list<string> $out
     */
    private function evidence(array &$out): void
    {
        $out[] = '';
        $out[] = \sprintf('## Evidence: entry points reached (%d)', \count($this->entryPoints));
        $out[] = '';
        if ([] === $this->entryPoints) {
            $out[] = 'No entry point is reached by this change.';

            return;
        }
        $out[] = 'The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.';
        foreach ($this->entryPoints as $id => $ep) {
            $paths = self::list($ep['paths'] ?? []);
            [$kind, $name] = $this->labels->entryPoint($id);
            $out[] = '';
            $out[] = \sprintf(
                '<details><summary><a id="%s"></a>%s <code>%s</code> · %s · %d hop(s) · %s</summary>',
                self::attr($id),
                self::html($kind),
                self::html($name),
                self::html(self::text($ep['strength'] ?? '')),
                (int) ($ep['hops'] ?? 0),
                self::html(self::text($ep['module'] ?? '')),
            );
            $out[] = '';
            foreach (self::list($paths[0]['steps'] ?? []) as $i => $step) {
                $entry = 'entry_point' === ($step['kind'] ?? null);
                $out[] = \sprintf(
                    '%d. %s → %s — %s%s, %s — %s%s',
                    $i + 1,
                    $entry ? $kind : self::code(Labels::shortSymbol(self::text($step['from'] ?? ''))),
                    self::code(Labels::shortSymbol(self::text($step['to'] ?? ''))),
                    $entry ? 'declared' : str_replace('_', ' ', self::text($step['kind'] ?? '')),
                    '*' === ($step['area'] ?? '*') ? '' : ' [' . self::text($step['area']) . ']',
                    self::text($step['strength'] ?? ''),
                    self::code(self::text($step['path'] ?? '') . ':' . self::text($step['line'] ?? '')),
                    null === ($step['via'] ?? null) || \in_array($step['kind'] ?? null, self::SELF_EXPLAINING_HOPS, true) ? '' : ' (' . self::line(self::text($step['via'])) . ')',
                );
            }
            if (\count($paths) > 1) {
                $others = \array_slice($paths, 1);
                $shown = array_map(fn(array $p): string => self::code($this->seedLabel(self::text($p['seed'] ?? ''))), \array_slice($others, 0, self::OTHER_SEEDS_SHOWN));
                $more = \count($others) - \count($shown);
                $out[] = '';
                $out[] = \sprintf('Also reached from %d other change(s): %s%s.', \count($others), implode(', ', $shown), $more > 0 ? \sprintf(' and %d more', $more) : '');
            }
            $out[] = '';
            $out[] = '</details>';
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function unresolved(array $doc, array &$out): void
    {
        $unresolved = self::list($doc['unresolved'] ?? []);
        if ([] === $unresolved) {
            return;
        }
        $out[] = '';
        $out[] = \sprintf('## May also reach (%d)', \count($unresolved));
        $out[] = '';
        $out[] = 'The trace passed code it could not follow further. Check these by hand:';
        $out[] = '';
        foreach ($unresolved as $note) {
            $location = self::map($note['location'] ?? []);
            $out[] = \sprintf('- <a id="%s"></a>%s %s — %s — %s', self::attr($note['id'] ?? ''), self::code($note['symbol'] ?? ''), self::code($note['detail'] ?? ''), str_replace('_', ' ', self::text($note['reason'] ?? '')), self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')));
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function possibleCallers(array $doc, array &$out): void
    {
        $possible = self::list($doc['possible_callers'] ?? []);
        if ([] === $possible) {
            return;
        }
        $out[] = '';
        $out[] = \sprintf('## Possible callers the index could not prove (%d method name(s))', \count($possible));
        $out[] = '';
        $out[] = 'Calls with an unknown receiver type to a method of the same name as a traced method. Most specific first:';
        $out[] = '';
        foreach (\array_slice($possible, 0, self::POSSIBLE_CALLERS_SHOWN) as $entry) {
            $sample = array_map(static function (array $site): string {
                $location = self::map($site['location'] ?? []);

                return self::code(self::text($site['expression'] ?? '')) . ' in ' . self::code(self::text($site['symbol'] ?? '')) . ' ' . self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? ''));
            }, self::list($entry['sample'] ?? []));
            $out[] = \sprintf('- %s() — %d site(s), e.g. %s', self::code($entry['member'] ?? ''), (int) ($entry['sites'] ?? 0), implode('; ', $sample));
        }
        if (\count($possible) > self::POSSIBLE_CALLERS_SHOWN) {
            $out[] = \sprintf('- … %d more in qa-impact.json', \count($possible) - self::POSSIBLE_CALLERS_SHOWN);
        }
    }

    /**
     * Stopped traces grouped by where they stopped: many seeds often stop at the same busy method.
     *
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function stopped(array $doc, array &$out): void
    {
        $truncated = self::list($doc['truncated'] ?? []);
        if ([] === $truncated) {
            return;
        }
        $groups = [];
        foreach ($truncated as $t) {
            $key = self::text($t['symbol'] ?? '') . "\0" . self::text($t['reason'] ?? '');
            $groups[$key] ??= ['symbol' => self::text($t['symbol'] ?? ''), 'reason' => self::text($t['reason'] ?? ''), 'traces' => 0, 'callers' => 0];
            ++$groups[$key]['traces'];
            $groups[$key]['callers'] = max($groups[$key]['callers'], (int) ($t['callers'] ?? 0));
        }
        usort($groups, static fn(array $a, array $b): int => [-$a['traces'], $a['symbol'], $a['reason']] <=> [-$b['traces'], $b['symbol'], $b['reason']]);
        $out[] = '';
        $out[] = \sprintf('## Stopped traces (%d at %d place(s))', \count($truncated), \count($groups));
        $out[] = '';
        $out[] = 'Traces stopped at a limit here; callers beyond these symbols were not followed. Most frequent first:';
        $out[] = '';
        $out[] = '| Stopped at | Limit | Traces | Callers not followed |';
        $out[] = '|---|---|---|---|';
        foreach (\array_slice($groups, 0, self::STOPPED_SHOWN) as $group) {
            $out[] = \sprintf('| %s | %s | %d | %d |', self::code($group['symbol']), str_replace('_', ' ', $group['reason']), $group['traces'], $group['callers']);
        }
        if (\count($groups) > self::STOPPED_SHOWN) {
            $out[] = '';
            $out[] = \sprintf('… %d more place(s) in qa-impact.json ("truncated").', \count($groups) - self::STOPPED_SHOWN);
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function modules(array $doc, array &$out): void
    {
        $modules = self::list($doc['affected_modules'] ?? []);
        $groups = ['entry_point' => [], 'changed' => [], 'reached' => []];
        foreach ($modules as $module) {
            $reasons = self::strings($module['reasons'] ?? []);
            $name = self::text($module['name'] ?? '');
            match (true) {
                \in_array('entry_point', $reasons, true) => $groups['entry_point'][] = $name,
                \in_array('changed', $reasons, true) || \in_array('module_level_file', $reasons, true) => $groups['changed'][] = $name,
                default => $groups['reached'][] = $name,
            };
        }
        $out[] = '';
        $out[] = \sprintf('## Affected modules (%d)', \count($modules));
        $out[] = '';
        foreach (['entry_point' => 'With a reached entry point', 'changed' => 'Changed, no entry point reached', 'reached' => 'Passed through by a trace only'] as $key => $title) {
            $names = $groups[$key];
            if ([] === $names) {
                continue;
            }
            $shown = \array_slice($names, 0, self::MODULES_SHOWN);
            $out[] = \sprintf('- **%s (%d):** %s%s', $title, \count($names), implode(', ', $shown), \count($names) > \count($shown) ? \sprintf(' … and %d more', \count($names) - \count($shown)) : '');
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param list<string>         $out
     */
    private function coverage(array $doc, array &$out): void
    {
        $coverage = self::map($doc['coverage'] ?? []);
        $kinds = self::map($coverage['files_by_kind'] ?? []);
        $vendor = self::map($coverage['vendor'] ?? []);
        $out[] = '';
        $out[] = '## Coverage';
        $out[] = '';
        $out[] = \sprintf(
            'Changed files %d (%s) · seeds %d · unresolved on traced paths %d · possible caller sites %d · vendor: base %s, head %s%s',
            (int) ($coverage['changed_files'] ?? 0),
            [] === $kinds ? 'none' : implode(', ', array_map(static fn(string $k, mixed $n): string => self::text($n) . ' ' . str_replace('_', ' ', $k), array_keys($kinds), $kinds)),
            (int) ($coverage['seeds'] ?? 0),
            (int) ($coverage['unresolved_on_paths'] ?? 0),
            (int) ($coverage['possible_caller_sites'] ?? 0),
            self::text($vendor['base'] ?? '?'),
            self::text($vendor['head'] ?? '?'),
            'without_vendor' === ($coverage['configuration_compared'] ?? null) && [] !== array_intersect([$vendor['base'] ?? null, $vendor['head'] ?? null], ['indexed', 'partial', 'tracked']) ? ' · configuration compared without vendor (the two sides do not hold the same vendor code)' : '',
        );
        $substituted = [];
        foreach (self::list($coverage['vendor_substituted'] ?? []) as $package) {
            $key = \sprintf('`%s` %s (installed: %s)', self::text($package['name'] ?? '?'), self::text($package['version'] ?? '?'), self::text($package['installed'] ?? '?'));
            $substituted[$key][] = self::text($package['side'] ?? '?');
        }
        if ([] !== $substituted) {
            $out[] = '';
            $out[] = 'Indexed at the installed version in place of the locked one (vendor.use_installed): ' . implode(', ', array_map(
                static fn(string $key, array $sides): string => $key . ' at ' . implode(' and ', $sides),
                array_keys($substituted),
                $substituted,
            )) . '. The report reflects the code installed on this machine.';
        }
        $out[] = '';
        $out[] = \sprintf(
            'Catalog scenarios %d · matched %d · entry points without a scenario %d · linked tests %d',
            (int) ($coverage['catalog_scenarios'] ?? 0),
            (int) ($coverage['scenarios_matched'] ?? 0),
            (int) ($coverage['uncovered_entry_points'] ?? 0),
            (int) ($coverage['linked_tests'] ?? 0),
        );
    }

    /**
     * The "why" of a scenario match: the evidence chain from the changed code to what the scenario names.
     *
     * @param array<string, mixed> $match
     */
    private function why(array $match): string
    {
        $finding = self::text($match['finding'] ?? '');
        if (str_starts_with($finding, 'module:')) {
            return \sprintf('module %s has a changed file or a reached entry point.', self::code(substr($finding, 7)));
        }
        $seed = $this->seeds[self::text($match['seed'] ?? '')] ?? [];
        $changed = $this->changedLabel($seed);
        if (str_starts_with($finding, 'sym:')) {
            return \sprintf('%s runs the changed code: %s, %d hop(s) away (%s).', self::code(substr($finding, 4)), $changed, (int) ($match['hops'] ?? 0), self::text($match['strength'] ?? ''));
        }
        $ep = $this->entryPoints[$finding] ?? [];
        $steps = self::list(self::list($ep['paths'] ?? [])[0]['steps'] ?? []);
        $chain = [$changed];
        foreach (array_reverse($steps) as $step) {
            $from = self::text($step['from'] ?? '');
            $chain[] = \sprintf(
                '%s (%s%s, %s)',
                'entry_point' === ($step['kind'] ?? null) ? $this->entryPointLabel($from) : self::code(Labels::shortSymbol($from)),
                str_replace('_', ' ', self::text($step['kind'] ?? '')),
                '*' === ($step['area'] ?? '*') ? '' : ' ' . self::text($step['area']),
                self::code(self::text($step['path'] ?? '') . ':' . self::text($step['line'] ?? '')),
            );
        }

        return implode(' ← ', $chain) . \sprintf(' · [evidence](#%s)', self::attr($finding));
    }

    /**
     * @param array<string, mixed> $seed
     */
    private function changedLabel(array $seed): string
    {
        if ([] === $seed) {
            return 'the change';
        }
        $location = self::map($seed['location'] ?? []);

        return \sprintf('%s changed (%s, %s)', self::code(Labels::shortSymbol(self::text($seed['symbol'] ?? ''))), str_replace('_', ' ', self::text($seed['change'] ?? '')), self::code(self::text($location['path'] ?? '') . ':' . self::text($location['start_line'] ?? '')));
    }

    private function seedLabel(string $seedId): string
    {
        $seed = $this->seeds[$seedId] ?? null;

        return null === $seed ? (string) preg_replace('/^(sym|ep|file):|@(base|head)$/', '', $seedId) : Labels::shortSymbol(self::text($seed['symbol'] ?? '')) . ' (' . str_replace('_', ' ', self::text($seed['change'] ?? '')) . ')';
    }

    private function testLabel(string $id): string
    {
        $test = $this->tests[$id] ?? [];
        $label = match (self::text($test['link'] ?? '')) {
            'references_change' => 'references the changed code, ' . self::text($test['strength'] ?? ''),
            'covers_change' => 'executed the changed code, proven',
            default => 'declared' . (false === ($test['indexed'] ?? null) ? ', not found in the index' : ''),
        };

        return \sprintf('[%s](#%s) (%s)', self::code($test['ref'] ?? $id), self::attr($id), $label);
    }

    private function findingLabel(string $finding, mixed $hops): string
    {
        $suffix = \is_int($hops) ? \sprintf(' (%d hop(s))', $hops) : '';

        return match (true) {
            str_starts_with($finding, 'ep:') => $this->entryPointLabel($finding) . $suffix,
            str_starts_with($finding, 'sym:') => self::code(Labels::shortSymbol(substr($finding, 4))) . $suffix,
            str_starts_with($finding, 'module:') => 'module ' . self::code(substr($finding, 7)),
            default => self::code($finding),
        };
    }

    private function entryPointLabel(string $id): string
    {
        [$kind, $name] = $this->labels->entryPoint($id);

        return $kind . ' ' . self::code($name);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function byId(mixed $rows): array
    {
        $byId = [];
        foreach (self::list($rows) as $row) {
            $byId[self::text($row['id'] ?? '')] = $row;
        }

        return $byId;
    }

    /**
     * @param array<string, mixed> $location
     */
    private static function short(array $location): string
    {
        return substr(self::text($location['commit'] ?? ''), 0, 7);
    }

    private static function code(mixed $value): string
    {
        $text = self::text($value);
        $fence = str_contains($text, '`') ? '``' : '`';

        return $fence . str_replace(['|', "\n"], ['\|', ' '], $text) . $fence;
    }

    private static function cell(mixed $value): string
    {
        return str_replace(['|', "\n"], ['\|', ' '], self::text($value));
    }

    /** Catalog text on one Markdown line: no line breaks, no stray HTML. */
    private static function line(string $text): string
    {
        return str_replace(["\r\n", "\n", '<'], [' ', ' ', '&lt;'], $text);
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, \ENT_QUOTES);
    }

    private static function attr(mixed $value): string
    {
        return htmlspecialchars(self::text($value), \ENT_QUOTES);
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
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return \is_array($value) ? array_values(array_map(self::text(...), array_filter($value, 'is_scalar'))) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        return \is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
