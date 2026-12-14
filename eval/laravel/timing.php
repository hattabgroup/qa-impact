<?php

declare(strict_types=1);

// Times QA Impact on the labelled pull requests in prs.yml and checks that its output is
// deterministic (v0.2 stage L10.3). For each pull request, from the repository root:
//
//   php eval/laravel/timing.php --apps=<dir with one clone per app> --out=<new dir> [--only=koel-3031]
//
//  - cold: `analyze --base --head` with an empty index cache, so it indexes both revisions, vendor/
//    included when the clone has it installed;
//  - warm: `index:build --rev=<base>` into another empty cache (not timed), then `analyze`, as in CI,
//    where a job keeps the target branch's index built and a pull request's run indexes its head;
//  - determinism: the two runs' reports (qa-impact.json and qa-impact.md) must be byte-identical.
//    SOURCE_DATE_EPOCH fixes run.generated_at, the only field that may differ.
//
// <out>/<app>-<number>/{cold,warm} keep the reports, and <out>/timing.json gets the results. Each
// cache is deleted after its run, unless --keep-caches. The gates are a cold run within 10 minutes and
// a warm run within 2 (the slowest pull request counts); the peak memory is that of the largest run.

use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../../vendor/autoload.php';

const COLD_GATE = 600;
const WARM_GATE = 120;

$options = getopt('', ['apps:', 'out:', 'only:', 'keep-caches', 'labels:']);
$apps = is_string($options['apps'] ?? null) ? rtrim($options['apps'], '/') : null;
$out = is_string($options['out'] ?? null) ? rtrim($options['out'], '/') : null;
if ($apps === null || $out === null) {
    fwrite(STDERR, "Usage: php eval/laravel/timing.php --apps=<dir> --out=<new dir> [--only=<app>-<number>,…] [--keep-caches] [--labels=prs.yml]\n");
    exit(2);
}
$only = is_string($options['only'] ?? null) ? explode(',', $options['only']) : null;
$bin = __DIR__ . '/../../bin/qa-impact';
$env = [...getenv(), 'SOURCE_DATE_EPOCH' => '1770627600'];

/** @return array{int, float} exit code and wall-clock seconds */
function timed(array $command, array $env): array
{
    $start = hrtime(true);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if ($process === false) {
        return [-1, 0.0];
    }
    stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0 && $code !== 3) {
        fwrite(STDERR, $stderr);
    }

    return [$code, round((hrtime(true) - $start) / 1e9, 1)];
}

function remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            remove($path . '/' . $entry);
        }
    }
    is_dir($path) && rmdir($path);
}

/** @return list<string> the report files that differ between two runs (or that only one has) */
function differences(string $a, string $b): array
{
    $files = array_unique([...array_diff(scandir($a) ?: [], ['.', '..']), ...array_diff(scandir($b) ?: [], ['.', '..'])]);
    sort($files);

    return array_values(array_filter($files, static fn(string $f): bool => @file_get_contents("$a/$f") !== @file_get_contents("$b/$f") || !is_file("$a/$f")));
}

function median(array $values): float
{
    sort($values);
    $n = count($values);

    return $n === 0 ? 0.0 : ($n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
}

if (file_exists($out) && (scandir($out) ?: []) !== ['.', '..']) {
    fwrite(STDERR, "$out is not empty: give a new directory, so every cache starts empty\n");
    exit(2);
}
$rows = [];
foreach (Yaml::parseFile(is_string($options['labels'] ?? null) ? $options['labels'] : __DIR__ . '/prs.yml')['prs'] ?? [] as $pr) {
    $name = $pr['app'] . '-' . $pr['number'];
    if ($only !== null && !in_array($name, $only, true)) {
        continue;
    }
    $repo = $apps . '/' . $pr['app'];
    $dir = $out . '/' . $name;
    $analyze = static fn(string $run): array => [PHP_BINARY, $bin, 'analyze', '--repo=' . $repo, '--base=' . $pr['base'], '--head=' . $pr['head'], '--out=' . "$dir/$run", '--cache-dir=' . "$dir/cache-$run"];

    [$coldCode, $cold] = timed($analyze('cold'), $env);
    [$buildCode] = timed([PHP_BINARY, $bin, 'index:build', '--repo=' . $repo, '--rev=' . $pr['base'], '--cache-dir=' . "$dir/cache-warm"], $env);
    [$warmCode, $warm] = timed($analyze('warm'), $env);
    $differences = differences("$dir/cold", "$dir/warm");
    if (!isset($options['keep-caches'])) {
        remove("$dir/cache-cold");
        remove("$dir/cache-warm");
    }
    $vendor = json_decode((string) @file_get_contents("$dir/cold/qa-impact.json"), true)['coverage']['vendor'] ?? [];
    $row = [
        'pr' => $name,
        'cold_seconds' => $cold,
        'warm_seconds' => $warm,
        'exit_codes' => [$coldCode, $buildCode, $warmCode],
        'identical' => $differences === [],
        'differences' => $differences,
        'vendor' => ($vendor['base'] ?? '?') . '/' . ($vendor['head'] ?? '?'),
    ];
    $rows[] = $row;
    fwrite(STDERR, sprintf("%s: cold %.1fs, warm %.1fs, %s\n", $name, $cold, $warm, $row['identical'] ? 'identical' : 'DIFFERENT: ' . implode(', ', $differences)));
}

$colds = array_column($rows, 'cold_seconds');
$warms = array_column($rows, 'warm_seconds');
$summary = [
    'runs' => count($rows),
    'cold' => ['median' => median($colds), 'max' => $colds === [] ? 0 : max($colds), 'gate' => COLD_GATE],
    'warm' => ['median' => median($warms), 'max' => $warms === [] ? 0 : max($warms), 'gate' => WARM_GATE],
    'identical' => count(array_filter($rows, static fn(array $r): bool => $r['identical'])),
    'failed' => count(array_filter($rows, static fn(array $r): bool => array_diff($r['exit_codes'], [0, 3]) !== [])),
    'peak_memory_mb' => (int) round(getrusage(1)['ru_maxrss'] / 1024),
    'php' => PHP_VERSION,
    'pull_requests' => $rows,
];
file_put_contents($out . '/timing.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

echo "| Pull request | Vendor (base/head) | Cold (s) | Warm (s) | Identical |\n|---|---|---|---|---|\n";
foreach ($rows as $row) {
    printf("| %s | %s | %.1f | %.1f | %s |\n", $row['pr'], $row['vendor'], $row['cold_seconds'], $row['warm_seconds'], $row['identical'] ? 'yes' : 'no: ' . implode(', ', $row['differences']));
}
printf("\nCold: median %.1fs, max %.1fs (gate %ds): %s\n", $summary['cold']['median'], $summary['cold']['max'], COLD_GATE, $summary['cold']['max'] <= COLD_GATE ? 'pass' : 'FAIL');
printf("Warm: median %.1fs, max %.1fs (gate %ds): %s\n", $summary['warm']['median'], $summary['warm']['max'], WARM_GATE, $summary['warm']['max'] <= WARM_GATE ? 'pass' : 'FAIL');
printf("Identical twice: %d/%d; failed runs: %d; peak memory %d MB\n", $summary['identical'], $summary['runs'], $summary['failed'], $summary['peak_memory_mb']);
exit($summary['failed'] === 0 && $summary['identical'] === $summary['runs'] && $summary['cold']['max'] <= COLD_GATE && $summary['warm']['max'] <= WARM_GATE ? 0 : 1);
