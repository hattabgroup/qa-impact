<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * Code that moved to another namespace and directory between base and head, e.g. a Magento module
 * moved from app/code/Acme/Looks (namespace Acme\Looks) into a Composer package vendor/vendor/looks
 * (namespace Vendor\Looks). Found from classes removed at base whose counterpart, the same class
 * under another namespace prefix, is added at head (ChangedSymbolMapper).
 *
 * The base side of a moved file is translated into the head's namespaces before it is compared, so
 * only what really changed is a change; configuration and the files around the code are matched the
 * same way (SeedBuilder).
 */
final readonly class ModuleMoves
{
    /** Class pairs needed before a namespace prefix counts as moved: one shared short name is chance. */
    public const int MIN_CLASSES = 2;

    /**
     * @param list<array{from: string, to: string, segments: list<string>}> $namespaces `from\S…` became `to\S…` for each S in segments
     * @param array<string, string>                                         $directories base directory → head directory
     */
    public function __construct(
        public array $namespaces = [],
        public array $directories = [],
    ) {}

    public function isEmpty(): bool
    {
        return [] === $this->namespaces && [] === $this->directories;
    }

    /**
     * Pairs of class names (display form) removed at base and added at head, as namespace moves:
     * a pair counts when the two names share at least their last two segments (`Model\Look`) and
     * differ before them. A prefix needs MIN_CLASSES pairs, and maps to the prefix most of its
     * pairs agree on.
     *
     * @param list<string> $removed classes removed at base
     * @param list<string> $added   classes added at head
     *
     * @return list<array{from: string, to: string, segments: list<string>}>
     */
    public static function namespacesOf(array $removed, array $added): array
    {
        $byShortName = [];
        foreach ($added as $class) {
            $byShortName[strtolower(self::shortName($class))][] = $class;
        }
        /** @var array<string, array<string, array<string, true>>> $votes from → to → first segments of the shared part */
        $votes = [];
        foreach ($removed as $old) {
            foreach ($byShortName[strtolower(self::shortName($old))] ?? [] as $new) {
                $a = explode('\\', $old);
                $b = explode('\\', $new);
                $shared = 0;
                while ($shared < \count($a) && $shared < \count($b) && 0 === strcasecmp($a[\count($a) - 1 - $shared], $b[\count($b) - 1 - $shared])) {
                    ++$shared;
                }
                if ($shared < 2 || $shared === \count($a) || $shared === \count($b)) {
                    continue;
                }
                $from = implode('\\', \array_slice($a, 0, \count($a) - $shared));
                $to = implode('\\', \array_slice($b, 0, \count($b) - $shared));
                $votes[$from][$to][$a[\count($a) - $shared] . "\0" . $old] = true;
            }
        }

        $moves = [];
        ksort($votes, \SORT_STRING);
        foreach ($votes as $from => $targets) {
            uksort($targets, static fn(string $x, string $y): int => [-\count($targets[$x]), $x] <=> [-\count($targets[$y]), $y]);
            $to = (string) array_key_first($targets);
            if (\count($targets[$to]) < self::MIN_CLASSES) {
                continue;
            }
            $segments = array_values(array_unique(array_map(static fn(string $k): string => substr($k, 0, (int) strpos($k, "\0")), array_keys($targets[$to]))));
            sort($segments, \SORT_STRING);
            $moves[] = ['from' => (string) $from, 'to' => $to, 'segments' => $segments];
        }

        return $moves;
    }

    /**
     * Directory moves from pairs of moved files: the directories before the path both files end in
     * (`Model/Look.php`). A base directory needs MIN_CLASSES files, and maps to the directory most of
     * them agree on.
     *
     * @param list<array{string, string}> $files [base path, head path]
     *
     * @return array<string, string>
     */
    public static function directoriesOf(array $files): array
    {
        $votes = [];
        foreach ($files as [$old, $new]) {
            $a = explode('/', $old);
            $b = explode('/', $new);
            $shared = 0;
            while ($shared < \count($a) && $shared < \count($b) && $a[\count($a) - 1 - $shared] === $b[\count($b) - 1 - $shared]) {
                ++$shared;
            }
            if (0 === $shared || $shared === \count($a) || $shared === \count($b)) {
                continue;
            }
            $from = implode('/', \array_slice($a, 0, \count($a) - $shared));
            $to = implode('/', \array_slice($b, 0, \count($b) - $shared));
            $votes[$from][$to] = ($votes[$from][$to] ?? 0) + 1;
        }
        $directories = [];
        ksort($votes, \SORT_STRING);
        foreach ($votes as $from => $targets) {
            uksort($targets, static fn(string $x, string $y): int => [-$targets[$x], $x] <=> [-$targets[$y], $y]);
            $to = (string) array_key_first($targets);
            if ($targets[$to] >= self::MIN_CLASSES) {
                $directories[(string) $from] = $to;
            }
        }

        return $directories;
    }

    /**
     * PHP source of the base side in the head's namespaces: `namespace`, `use`, qualified names and
     * class names in strings (`'Acme\\Looks\\Model\\Look'`). Line numbers do not change.
     */
    public function translateCode(string $code): string
    {
        foreach ($this->namespaces as $move) {
            $segments = implode('|', array_map(static fn(string $s): string => preg_quote($s, '~'), $move['segments']));
            foreach (['\\', '\\\\'] as $separator) {
                $from = preg_quote(str_replace('\\', $separator, $move['from']) . $separator, '~');
                $quoted = preg_quote($separator, '~');
                $code = (string) preg_replace(
                    '~(?<![A-Za-z0-9_\x80-\xff])(?<![A-Za-z0-9_\x80-\xff]' . $quoted . ')' . $from . '(' . $segments . ')(?![A-Za-z0-9_\x80-\xff])~',
                    str_replace('\\', '\\\\', str_replace('\\', $separator, $move['to']) . $separator) . '$1',
                    $code,
                );
            }
        }

        return $code;
    }

    /** A class, method or member name (display or key form) in the head's namespaces. */
    public function translateName(string $name): string
    {
        foreach ($this->namespaces as $move) {
            foreach ($move['segments'] as $segment) {
                $prefix = $move['from'] . '\\' . $segment;
                if (0 === strncasecmp(ltrim($name, '\\'), $prefix, \strlen($prefix)) && 1 !== preg_match('~^[A-Za-z0-9_\x80-\xff]~', substr(ltrim($name, '\\'), \strlen($prefix)))) {
                    $to = $move['to'] . '\\' . $segment;
                    $translated = $to . substr(ltrim($name, '\\'), \strlen($prefix));

                    return $name === strtolower($name) ? strtolower($translated) : $translated;
                }
            }
        }

        return $name;
    }

    /** The head path of a base path inside a moved directory, or null. */
    public function counterpart(string $path): ?string
    {
        foreach ($this->directories as $from => $to) {
            if (str_starts_with($path, $from . '/')) {
                return $to . substr($path, \strlen($from));
            }
        }

        return null;
    }

    private static function shortName(string $class): string
    {
        $separator = strrpos($class, '\\');

        return false === $separator ? $class : substr($class, $separator + 1);
    }
}
