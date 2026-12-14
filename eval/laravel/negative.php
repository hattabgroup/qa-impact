<?php

declare(strict_types=1);

// The negative check (v0.2 stage L10.4): a deliberately broken build of QA Impact, whose trace does
// not follow the view edges, must fail the score on the labelled pull requests that change Blade
// templates. It shows that score.php detects a regression. From the repository root:
//
//   php eval/laravel/negative.php --apps=<dir with one clone per app> --out=<new dir>
//
// It copies the tool (bin, src, eval, vendor) to <out>/broken-tool and, in the copy, adds the five
// edge kinds of ViewDerivation (view, view_layout, view_include, view_component, view_class) to the
// kinds ImpactGraph does not follow. The index still has the edges; the trace no longer crosses
// them. The pull requests that change a .blade.php file are scored with the normal tool and with
// the broken one (<out>/normal, <out>/broken). The check holds when the normal build's score passes,
// the broken build's fails, and every Blade pull request finds fewer expected entry points without
// the view edges.

use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../../vendor/autoload.php';

$options = getopt('', ['apps:', 'out:']);
$apps = is_string($options['apps'] ?? null) ? rtrim($options['apps'], '/') : null;
$out = is_string($options['out'] ?? null) ? rtrim($options['out'], '/') : null;
if ($apps === null || $out === null) {
    fwrite(STDERR, "Usage: php eval/laravel/negative.php --apps=<dir> --out=<new dir>\n");
    exit(2);
}
if (file_exists($out) && (scandir($out) ?: []) !== ['.', '..']) {
    fwrite(STDERR, "$out is not empty: give a new directory\n");
    exit(2);
}
$root = dirname(__DIR__, 2);

/** @return int the exit code; the command's output goes to this script's */
function run(array $command): int
{
    $process = proc_open($command, [1 => STDOUT, 2 => STDERR], $pipes);

    return $process === false ? -1 : proc_close($process);
}

// The pull requests that change a Blade template.
$blade = [];
foreach (Yaml::parseFile(__DIR__ . '/prs.yml')['prs'] as $pr) {
    $files = [];
    exec(sprintf('git -C %s diff --name-only %s %s', escapeshellarg("$apps/{$pr['app']}"), escapeshellarg($pr['base']), escapeshellarg($pr['head'])), $files);
    if (array_filter($files, static fn(string $f): bool => str_ends_with($f, '.blade.php')) !== []) {
        $blade[] = $pr['app'] . '-' . $pr['number'];
    }
}
fwrite(STDERR, 'Blade pull requests: ' . implode(', ', $blade) . "\n");

// The broken build.
$tool = "$out/broken-tool";
mkdir($tool, 0o777, true);
foreach (['bin', 'src', 'eval', 'vendor', 'composer.json'] as $part) {
    if (run(['cp', '-a', "$root/$part", "$tool/$part"]) !== 0) {
        exit(2);
    }
}
$graph = "$tool/src/Impact/ImpactGraph.php";
$code = (string) file_get_contents($graph);
$line = '$this->notFollowed = array_fill_keys([...self::STRUCTURAL, ';
if (substr_count($code, $line) !== 1) {
    fwrite(STDERR, "The line that lists the edge kinds the trace does not follow changed in $graph: update this script\n");
    exit(2);
}
file_put_contents($graph, str_replace($line, '$this->notFollowed = array_fill_keys([\'view\', \'view_layout\', \'view_include\', \'view_component\', \'view_class\', ...self::STRUCTURAL, ', $code));

$scores = [];
foreach (['normal' => $root, 'broken' => $tool] as $build => $dir) {
    fwrite(STDERR, "\n== $build build\n");
    $code = run([PHP_BINARY, "$dir/eval/laravel/score.php", "--apps=$apps", "--out=$out/$build", '--only=' . implode(',', $blade)]);
    $scores[$build] = ['code' => $code, 'score' => json_decode((string) file_get_contents("$out/$build/score.json"), true)];
}

$found = static fn(array $score): array => array_column($score['pull_requests'], 'found', 'pr');
$normal = $found($scores['normal']['score']);
$broken = $found($scores['broken']['score']);
echo "\n| Pull request | Found, normal build | Found, without view edges |\n|---|---|---|\n";
$lost = 0;
foreach ($blade as $pr) {
    printf("| %s | %d | %d |\n", $pr, $normal[$pr] ?? 0, $broken[$pr] ?? 0);
    $lost += ($broken[$pr] ?? 0) < ($normal[$pr] ?? 0) ? 1 : 0;
}
printf("\nScore, normal build: %s; without view edges: %s (recall %s, %d unclassified misses)\n", $scores['normal']['code'] === 0 ? 'pass' : 'FAIL', $scores['broken']['code'] === 0 ? 'pass' : 'FAIL', $scores['broken']['score']['recall'], $scores['broken']['score']['unclassified_misses']);
printf("Blade pull requests that lose entry points: %d/%d\n", $lost, count($blade));
$holds = $scores['normal']['code'] === 0 && $scores['broken']['code'] === 1 && $lost === count($blade);
echo 'Negative check: ', $holds ? 'holds' : 'FAILS', "\n";
exit($holds ? 0 : 1);
