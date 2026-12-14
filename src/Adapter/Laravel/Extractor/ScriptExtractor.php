<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * What a front-end file under `resources/` imports (v0.2 stage L6.3), as LaravelFacts::SCRIPT_IMPORT
 * facts: `import … from '…'`, `import '…'`, `export … from '…'`, `import('…')` and `require('…')`
 * in scripts and single-file components (a static import or export starts a statement), `@import`,
 * `@use` and `@forward` in styles. Only literal specifiers count:
 * `import.meta.glob()` and template literals (how Inertia's app resolves its pages) are not followed.
 * Comments are skipped. Scripts and components also give the routes they send requests to
 * (PageRequests, LaravelFacts::REQUEST).
 */
final class ScriptExtractor implements FileExtractor
{
    public const array SCRIPTS = ['vue', 'jsx', 'tsx', 'svelte', 'js', 'ts', 'mjs', 'cjs', 'mts', 'cts'];
    public const array STYLES = ['css', 'scss', 'sass', 'less'];

    private const string IMPORTS = <<<'REGEX'
        /(?:
            (?:^|;)[ \t]*import\s+(?:type\s+)?(?:[\w$*{},\s]+?\s+from\s+)?(?<q1>['"])(?<s1>[^'"\n]+)\k<q1>
          | (?:^|;)[ \t]*export\s+(?:type\s+)?(?:\*(?:\s+as\s+[\w$]+)?|\{[^}]*\})\s+from\s+(?<q2>['"])(?<s2>[^'"\n]+)\k<q2>
          | (?<![\w$.])(?<call>import|require)\s*\(\s*(?<q3>['"])(?<s3>[^'"\n]+)\k<q3>\s*\)
          | @(?:import|use|forward)\s+(?:url\(\s*)?(?<q4>['"])(?<s4>[^'"\n]+)\k<q4>
        )/mx
        REGEX;

    public function id(): string
    {
        return 'laravel-script@1';
    }

    public function supports(string $path): bool
    {
        return str_starts_with($path, 'resources/') && \in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), [...self::SCRIPTS, ...self::STYLES], true);
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $code = self::blankComments($content);
        preg_match_all(self::IMPORTS, $code, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL);
        $facts = [];
        foreach ($matches as $m) {
            foreach (['s1' => 'import', 's2' => 'export', 's3' => null, 's4' => '@import'] as $group => $how) {
                if (null !== ($m[$group][0] ?? null)) {
                    $how ??= $m['call'][0] . '()';
                    $facts[] = new ConfigFact(LaravelFacts::SCRIPT_IMPORT, '*', '', $how, $m[$group][0], [], substr_count($code, "\n", 0, $m[0][1]) + 1);
                }
            }
        }

        if (\in_array(strtolower(pathinfo($path, \PATHINFO_EXTENSION)), self::SCRIPTS, true)) {
            $facts = [...$facts, ...PageRequests::facts($code)];
        }

        return new FileFacts(config: $facts);
    }

    /** Block comments, and line comments that start a line, blanked out keeping line numbers. */
    private static function blankComments(string $content): string
    {
        return (string) preg_replace_callback(
            '#/\*.*?\*/|^[ \t]*//[^\n]*|<!--.*?-->#ms',
            static fn(array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
            $content,
        );
    }
}
