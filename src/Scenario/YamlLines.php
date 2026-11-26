<?php

declare(strict_types=1);

namespace QaImpact\Scenario;

/**
 * Line numbers for a block-style YAML document, so catalog errors point at the right line.
 * symfony/yaml returns values without positions; this scans the text instead. It understands
 * block mappings and sequences (the catalog's documented style); for flow style it falls back to
 * the nearest enclosing line.
 */
final class YamlLines
{
    /** @var list<string> */
    private array $lines;

    public function __construct(string $text)
    {
        $this->lines = preg_split('/\R/', $text) ?: [];
    }

    public function count(): int
    {
        return max(1, \count($this->lines));
    }

    /** The first line in [from, to] that holds `key:` (optionally as a sequence item), or 0. */
    public function keyLine(string $key, int $from, int $to): int
    {
        $pattern = '/^\s*(?:-\s+)?["\']?' . preg_quote($key, '/') . '["\']?\s*:/';
        for ($n = max(1, $from); $n <= min($to, \count($this->lines)); ++$n) {
            if (1 === preg_match($pattern, $this->lines[$n - 1])) {
                return $n;
            }
        }

        return 0;
    }

    /**
     * Lines of the items of the block sequence that is the value of the key on $keyLine.
     *
     * @return list<int>
     */
    public function sequenceItems(int $keyLine, int $to): array
    {
        if ($keyLine < 1 || $keyLine > \count($this->lines)) {
            return [];
        }
        $keyIndent = self::indent($this->lines[$keyLine - 1]);
        // A key written as a sequence item ("- entry_points:") nests its value deeper than the dash.
        if (1 === preg_match('/^(\s*-\s+)/', $this->lines[$keyLine - 1], $m)) {
            $keyIndent = \strlen($m[1]);
        }
        $items = [];
        $itemIndent = null;
        for ($n = $keyLine + 1; $n <= min($to, \count($this->lines)); ++$n) {
            $line = $this->lines[$n - 1];
            if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $indent = self::indent($line);
            $isItem = 1 === preg_match('/^\s*-(\s|$)/', $line);
            if (null === $itemIndent) {
                if (!$isItem || $indent < $keyIndent) {
                    return [];
                }
                $itemIndent = $indent;
            }
            if ($indent < $itemIndent || ($indent === $itemIndent && !$isItem)) {
                break;
            }
            if ($indent === $itemIndent) {
                $items[] = $n;
            }
        }

        return $items;
    }

    private static function indent(string $line): int
    {
        return \strlen($line) - \strlen(ltrim($line, ' '));
    }
}
