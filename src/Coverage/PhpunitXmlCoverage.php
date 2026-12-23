<?php

declare(strict_types=1);

namespace QaImpact\Coverage;

use QaImpact\Exception\InvalidInputException;

/**
 * Reads a PHPUnit XML coverage report (`phpunit --coverage-xml <dir>`), the format that records
 * which test executed each line. A Clover report only counts executions, so it cannot link a test
 * to a change.
 *
 * The report is only read: index.xml lists the files, and each file's XML holds its path, the SHA-1
 * of the measured contents and, per executed line, `<covered by="Test::method"/>`. A file an
 * index entry points outside the report directory is rejected.
 */
final readonly class PhpunitXmlCoverage
{
    private const string INDEX = 'index.xml';

    /**
     * @param list<CoveredFile> $files sorted by path
     */
    private function __construct(
        public string $directory,
        public array $files,
    ) {}

    /**
     * @throws InvalidInputException when the directory is not a readable PHPUnit XML coverage report
     */
    public static function load(string $directory): self
    {
        $directory = rtrim($directory, '/\\');
        $index = self::document($directory . '/' . self::INDEX, \sprintf('Test coverage "%s"', $directory));
        if ('phpunit' !== $index->documentElement?->localName || 0 === $index->getElementsByTagNameNS('*', 'project')->length) {
            throw new InvalidInputException(\sprintf('Test coverage "%s": %s is not a PHPUnit XML coverage index (run phpunit --coverage-xml %s).', $directory, self::INDEX, $directory));
        }

        $files = [];
        foreach ($index->getElementsByTagNameNS('*', 'file') as $entry) {
            $href = $entry->getAttribute('href');
            if ('' === $href || str_contains($href, '..') || str_starts_with($href, '/') || str_contains($href, ':') || str_contains($href, '\\')) {
                throw new InvalidInputException(\sprintf('Test coverage "%s": %s lists a file outside the report: "%s".', $directory, self::INDEX, $href));
            }
            $files[] = self::file($directory, $href);
        }
        usort($files, static fn(CoveredFile $a, CoveredFile $b): int => strcmp($a->path, $b->path));

        return new self($directory, $files);
    }

    /**
     * The report's files that are this repository path, most specific first.
     *
     * @return list<CoveredFile>
     */
    public function candidates(string $repositoryPath): array
    {
        $found = array_values(array_filter($this->files, static fn(CoveredFile $file): bool => $file->matchesPath($repositoryPath)));
        usort($found, static fn(CoveredFile $a, CoveredFile $b): int => [\strlen($b->path), $a->path] <=> [\strlen($a->path), $b->path]);

        return $found;
    }

    private static function file(string $directory, string $href): CoveredFile
    {
        $origin = \sprintf('Test coverage "%s", %s', $directory, $href);
        $document = self::document($directory . '/' . $href, $origin);
        $file = $document->getElementsByTagNameNS('*', 'file')->item(0);
        if (null === $file) {
            throw new InvalidInputException($origin . ': no <file> element.');
        }
        $name = $file->getAttribute('name');
        $sha1 = strtolower($file->getAttribute('hash'));
        if ('' === $name || 1 !== preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            throw new InvalidInputException($origin . ': the <file> element needs a name and a SHA-1 hash.');
        }
        $path = trim(str_replace('\\', '/', $file->getAttribute('path')), '/');

        $lines = [];
        // Only <coverage> lines: the optional <source> section (--coverage-xml with source) has <line no="…"> too.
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

        return new CoveredFile(('' === $path ? '' : $path . '/') . $name, $sha1, $lines);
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
