<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

use QaImpact\Exception\InvalidInputException;

/**
 * Reads a PHPUnit XML coverage report (`phpunit --coverage-xml <dir>`), the format that records
 * which test executed each line. A Clover report only counts executions, so it cannot link a test
 * to a change.
 *
 * load() reads only index.xml: every file's path below the report's source root, its SHA-1 and
 * the XML file that holds its lines. A file's XML is parsed only when it is asked for (file()),
 * which the analysis does only for a changed file whose SHA-1 matches, so a report of a large
 * application costs the size of the change, not of the report.
 *
 * The SHA-1 (`hash`) is written by php-code-coverage 12.5.0 and later (PHPUnit 12.5): a report
 * without it is rejected, since nothing would show it was measured on the analysed contents.
 * An index entry that points outside the report directory is rejected.
 */
final class PhpunitXmlCoverage
{
    private const string INDEX = 'index.xml';

    /** @var array<string, CoveredFile> href → parsed file */
    private array $parsed = [];

    /**
     * @param list<CoverageEntry> $entries sorted by path
     */
    private function __construct(
        public readonly string $directory,
        public readonly array $entries,
    ) {}

    /**
     * @throws InvalidInputException when the directory is not a readable PHPUnit XML coverage report
     */
    public static function load(string $directory): self
    {
        $directory = rtrim($directory, '/\\');
        $index = self::document($directory . '/' . self::INDEX, \sprintf('Test coverage "%s"', $directory));
        $project = $index->getElementsByTagNameNS('*', 'project')->item(0);
        if ('phpunit' !== $index->documentElement?->localName || null === $project) {
            throw new InvalidInputException(\sprintf('Test coverage "%s": %s is not a PHPUnit XML coverage index (run phpunit --coverage-xml %s).', $directory, self::INDEX, $directory));
        }

        $entries = [];
        foreach ($project->getElementsByTagNameNS('*', 'file') as $file) {
            $href = $file->getAttribute('href');
            if ('' === $href || str_contains($href, '..') || str_starts_with($href, '/') || str_contains($href, ':') || str_contains($href, '\\')) {
                throw new InvalidInputException(\sprintf('Test coverage "%s": %s lists a file outside the report: "%s".', $directory, self::INDEX, $href));
            }
            $sha1 = strtolower($file->getAttribute('hash'));
            if (1 !== preg_match('/^[0-9a-f]{40}$/', $sha1)) {
                throw new InvalidInputException(\sprintf('Test coverage "%s": %s has no SHA-1 hash for %s, so it cannot be matched with the analysed contents. Generate it with PHPUnit 12.5 or later (php-code-coverage 12.5.0 added the hash).', $directory, self::INDEX, $href));
            }
            $entries[] = new CoverageEntry(self::pathOf($file), $sha1, $href);
        }
        usort($entries, static fn(CoverageEntry $a, CoverageEntry $b): int => strcmp($a->path, $b->path));

        return new self($directory, $entries);
    }

    /**
     * The report's entries that are this repository path, most specific first.
     *
     * @return list<CoverageEntry>
     */
    public function candidates(string $repositoryPath): array
    {
        $found = array_values(array_filter($this->entries, static fn(CoverageEntry $entry): bool => $entry->matchesPath($repositoryPath)));
        usort($found, static fn(CoverageEntry $a, CoverageEntry $b): int => [\strlen($b->path), $a->path] <=> [\strlen($a->path), $b->path]);

        return $found;
    }

    /**
     * The lines of an entry, parsed once.
     *
     * @throws InvalidInputException when its XML is missing or malformed
     */
    public function file(CoverageEntry $entry): CoveredFile
    {
        return $this->parsed[$entry->href] ??= $this->parse($entry);
    }

    /** How many entries were parsed so far; for tests. */
    public function parsedCount(): int
    {
        return \count($this->parsed);
    }

    private function parse(CoverageEntry $entry): CoveredFile
    {
        $origin = \sprintf('Test coverage "%s", %s', $this->directory, $entry->href);
        $document = self::document($this->directory . '/' . $entry->href, $origin);
        if (null === $document->getElementsByTagNameNS('*', 'file')->item(0)) {
            throw new InvalidInputException($origin . ': no <file> element.');
        }

        $lines = [];
        // Only <coverage> lines: the optional <source> section has <line no="…"> too.
        $coverage = $document->getElementsByTagNameNS('*', 'coverage')->item(0);
        foreach (null === $coverage ? [] : $coverage->getElementsByTagNameNS('*', 'line') as $line) {
            $number = (int) $line->getAttribute('nr');
            if ($number < 1) {
                continue;
            }
            foreach ($line->getElementsByTagNameNS('*', 'covered') as $covered) {
                $test = trim($covered->getAttribute('by'));
                if ('' !== $test) {
                    $lines[$number][] = $test;
                }
            }
        }
        ksort($lines);

        return new CoveredFile($entry->path, $entry->sha1, $lines);
    }

    /**
     * A file's path below the source root: the names of its enclosing <directory> elements (the
     * root one is "/") and its own name.
     */
    private static function pathOf(\DOMElement $file): string
    {
        $parts = [$file->getAttribute('name')];
        for ($node = $file->parentNode; $node instanceof \DOMElement && 'project' !== $node->localName; $node = $node->parentNode) {
            if ('directory' === $node->localName) {
                $parts[] = trim(str_replace('\\', '/', $node->getAttribute('name')), '/');
            }
        }

        return implode('/', array_filter(array_reverse($parts), static fn(string $part): bool => '' !== $part));
    }

    private static function document(string $path, string $origin): \DOMDocument
    {
        $xml = is_file($path) ? @file_get_contents($path) : false;
        if (false === $xml) {
            throw new InvalidInputException(\sprintf('%s: cannot read %s.', $origin, $path));
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$document->loadXML($xml, \LIBXML_NONET)) {
                throw new InvalidInputException(\sprintf('%s: %s is not well-formed XML.', $origin, $path));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }
}
