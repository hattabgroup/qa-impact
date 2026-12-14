<?php

declare(strict_types=1);

// Scores QA Impact against the labelled pull requests in prs.yml (v0.2 stage L10.2): for each one,
// runs `analyze --base --head` on the app's clone, or reads an earlier run's qa-impact.json, and
// compares the entry points it reports with the expected ones. Usage, from the repository root:
//
//   php eval/laravel/score.php --apps=<dir with one clone per app> --out=<dir> [--only=koel-3031] [--no-run]
//
// --out keeps each run (<out>/<app>-<number>/qa-impact.json) and the caches (<out>/cache-<app>), and
// gets score.json. --no-run scores the runs already in --out. Each miss is listed with its context:
// whether the expected id is an entry point QA Impact knows at head (or base), i.e. whether the trace
// or the extraction missed it, and the report's partial reasons. Once misses.yml classifies a miss
// (bug, unsupported or labelling, and what in the report explains it), the score counts the silent
// misses and the recall without labelling errors; a miss it does not list is "unclassified".
//
// The exit code is 1 when a gate fails: recall below 0.80, a silent miss, or an unclassified miss
// (it may be silent until someone classifies it). A change to the tool that loses an entry point
// therefore fails the score until the miss is classified.

use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../../vendor/autoload.php';

$options = getopt('', ['apps:', 'out:', 'only:', 'no-run', 'labels:', 'misses:']);
$apps = is_string($options['apps'] ?? null) ? rtrim($options['apps'], '/') : null;
$out = is_string($options['out'] ?? null) ? rtrim($options['out'], '/') : null;
if ($out === null || ($apps === null && !isset($options['no-run']))) {
    fwrite(STDERR, "Usage: php eval/laravel/score.php --apps=<dir> --out=<dir> [--only=<app>-<number>] [--no-run] [--labels=prs.yml] [--misses=misses.yml]\n");
    exit(2);
}
$only = is_string($options['only'] ?? null) ? explode(',', $options['only']) : null;
$labels = is_string($options['labels'] ?? null) ? $options['labels'] : __DIR__ . '/prs.yml';
$classified = [];
foreach (Yaml::parseFile(is_string($options['misses'] ?? null) ? $options['misses'] : __DIR__ . '/misses.yml')['misses'] ?? [] as $entry) {
    $classified[$entry['pr'] . ' ' . $entry['id']] = $entry;
}
$bin = __DIR__ . '/../../bin/qa-impact';

/** @return array{int, string} exit code and stdout */
function run(array $command): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        return [-1, ''];
    }
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 && $code !== 3) {
        fwrite(STDERR, $stderr);
    }

    return [$code, $stdout];
}

/** @return array<string, true> the entry point ids QA Impact knows at a revision */
function known(string $bin, string $repo, string $rev, string $cache): array
{
    static $memo = [];
    $key = $repo . '@' . $rev;
    if (!isset($memo[$key])) {
        [, $json] = run([PHP_BINARY, $bin, 'entry-points', '--repo=' . $repo, '--rev=' . $rev, '--cache-dir=' . $cache, '--format=json']);
        $ids = [];
        foreach ((array) (json_decode($json, true)['entry_points'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null)) {
                $ids[$entry['id']] = true;
            }
        }
        $memo[$key] = $ids;
    }

    return $memo[$key];
}

$prs = Yaml::parseFile($labels)['prs'] ?? [];
$rows = [];
$total = ['expected' => 0, 'found' => 0, 'labelling' => 0, 'corrected' => 0, 'silent' => 0, 'unclassified' => 0];
foreach ($prs as $pr) {
    $name = $pr['app'] . '-' . $pr['number'];
    if ($only !== null && !in_array($name, $only, true)) {
        continue;
    }
    $dir = $out . '/' . $name;
    $cache = $out . '/cache-' . $pr['app'];
    $repo = $apps . '/' . $pr['app'];
    $seconds = null;
    if (!isset($options['no-run'])) {
        $start = hrtime(true);
        [$code] = run([PHP_BINARY, $bin, 'analyze', '--repo=' . $repo, '--base=' . $pr['base'], '--head=' . $pr['head'], '--out=' . $dir, '--cache-dir=' . $cache]);
        $seconds = round((hrtime(true) - $start) / 1e9, 1);
        fwrite(STDERR, sprintf("%s: exit %d, %.1fs\n", $name, $code, $seconds));
    }
    $report = json_decode((string) @file_get_contents($dir . '/qa-impact.json'), true);
    if (!is_array($report)) {
        fwrite(STDERR, "$name: no qa-impact.json in $dir\n");
        continue;
    }
    $reported = [];
    foreach ($report['entry_points'] ?? [] as $entry) {
        $reported[$entry['id']] = $entry;
    }
    $misses = [];
    $found = 0;
    foreach ($pr['expected'] as $label) {
        if (isset($reported[$label['id']])) {
            $found++;
            continue;
        }
        $miss = ['id' => $label['id'], 'why' => $label['why']];
        if ($apps !== null) {
            $miss['known_at_head'] = isset(known($bin, $repo, $pr['head'], $cache)[$label['id']]);
            $miss['known_at_base'] = isset(known($bin, $repo, $pr['base'], $cache)[$label['id']]);
        }
        $class = $classified[$name . ' ' . $label['id']] ?? null;
        $miss['class'] = $class['class'] ?? 'unclassified';
        $miss['explained_by'] = $class['explained_by'] ?? null;
        $miss['note'] = $class['note'] ?? null;
        if ('labelling' === $miss['class']) {
            $total['labelling']++;
            $total['corrected'] += isset($class['corrected_id'], $reported[$class['corrected_id']]) ? 1 : 0;
        } elseif ('unclassified' === $miss['class']) {
            $total['unclassified']++;
        } elseif (null === $miss['explained_by']) {
            $total['silent']++;
        }
        $misses[] = $miss;
    }
    $expected = count($pr['expected']);
    $total['expected'] += $expected;
    $total['found'] += $found;
    $rows[] = [
        'pr' => $name,
        'category' => $pr['category'],
        'expected' => $expected,
        'found' => $found,
        'recall' => $expected > 0 ? round($found / $expected, 3) : null,
        'reported' => count($reported),
        'status' => $report['status'] ?? null,
        'partial_reasons' => $report['partial_reasons'] ?? [],
        'unresolved' => count($report['unresolved'] ?? []),
        'seconds' => $seconds,
        'misses' => $misses,
    ];
}

// Without labelling errors: a wrong label is left out, unless its corrected id is reported (then found).
$valid = $total['expected'] - $total['labelling'] + $total['corrected'];
$score = [
    'expected' => $total['expected'],
    'found' => $total['found'],
    'recall' => $total['expected'] > 0 ? round($total['found'] / $total['expected'], 3) : null,
    'labelling_errors' => $total['labelling'],
    'recall_without_labelling_errors' => $valid > 0 ? round(($total['found'] + $total['corrected']) / $valid, 3) : null,
    'silent_misses' => $total['silent'],
    'unclassified_misses' => $total['unclassified'],
    'passes' => $total['expected'] > 0 && $total['found'] / $total['expected'] >= 0.8 && $total['silent'] === 0 && $total['unclassified'] === 0,
    'pull_requests' => $rows,
];
file_put_contents($out . '/score.json', json_encode($score, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

echo "| Pull request | Category | Found | Recall | Reported | Status | Unresolved |\n|---|---|---|---|---|---|---|\n";
foreach ($rows as $row) {
    printf("| %s | %s | %d/%d | %s | %d | %s | %d |\n", $row['pr'], $row['category'], $row['found'], $row['expected'], $row['recall'] ?? '-', $row['reported'], $row['status'] ?? '-', $row['unresolved']);
}
printf("\nRecall: %d/%d = %s\n", $total['found'], $total['expected'], $score['recall'] ?? '-');
printf("Without labelling errors (%d): %d/%d = %s\n", $total['labelling'], $total['found'] + $total['corrected'], $valid, $score['recall_without_labelling_errors'] ?? '-');
printf("Silent misses: %d; unclassified: %d\n", $total['silent'], $total['unclassified']);
printf("Gates (recall >= 0.80, no silent or unclassified miss): %s\n", $score['passes'] ? 'pass' : 'FAIL');
foreach ($rows as $row) {
    foreach ($row['misses'] as $miss) {
        $known = isset($miss['known_at_head'])
            ? '; ' . ($miss['known_at_head'] ? 'known at head' : ($miss['known_at_base'] ? 'known at base only' : 'not a known entry point'))
            : '';
        $silent = 'labelling' !== $miss['class'] && 'unclassified' !== $miss['class'] && null === $miss['explained_by'] ? ', SILENT' : '';
        printf("\nMISS %s %s (%s%s%s)\n  label: %s\n", $row['pr'], $miss['id'], $miss['class'], $silent, $known, $miss['why']);
        null === $miss['explained_by'] ? null : printf("  explained by: %s\n", $miss['explained_by']);
        null === $miss['note'] ? null : printf("  note: %s\n", $miss['note']);
    }
    foreach ($row['partial_reasons'] as $reason) {
        printf("PARTIAL %s %s\n", $row['pr'], is_array($reason) ? $reason['code'] . ' ' . ($reason['path'] ?? '') : $reason);
    }
}
exit($score['passes'] ? 0 : 1);
