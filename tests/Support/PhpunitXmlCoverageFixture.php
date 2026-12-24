<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * Writes a synthetic PHPUnit XML coverage report in the layout of `phpunit --coverage-xml <dir>`
 * (php-code-coverage 12.5): index.xml with the project's source root and one nested <directory>
 * per path segment, and one XML file per source file with its path, SHA-1 and, per executed
 * line, the tests that ran it.
 */
final class PhpunitXmlCoverageFixture
{
    private const string NS = 'https://schema.phpunit.de/coverage/1.0';

    /**
     * @param array<string, array{sha1: string|null, lines: array<int, list<string>>}> $files path below the
     *        source root → file; a null sha1 writes no hash, as php-code-coverage before 12.5.0 did
     */
    public static function write(string $directory, string $sourceRoot, array $files): string
    {
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create ' . $directory);
        }
        ksort($files);
        /** @var list<array{dir: string, name: string, href: string, sha1: string|null}> $entries */
        $entries = [];
        foreach ($files as $path => $file) {
            $dir = \dirname($path);
            $dir = '.' === $dir ? '' : $dir;
            $name = basename($path);
            $href = ('' === $dir ? '' : $dir . '/') . $name . '.xml';
            if ('' !== $dir && !is_dir($directory . '/' . $dir)) {
                mkdir($directory . '/' . $dir, 0o777, true);
            }
            file_put_contents($directory . '/' . $href, self::fileXml($name, '/' . $dir, $file['sha1'], $file['lines']));
            $entries[] = ['dir' => $dir, 'name' => $name, 'href' => $href, 'sha1' => $file['sha1']];
        }

        $ns = self::NS;
        $entries = self::entries($entries, '', '      ');
        file_put_contents($directory . '/index.xml', <<<XML
            <?xml version="1.0"?>
            <phpunit xmlns="{$ns}">
              <build time="Thu, 01 Jan 2026 00:00:00 +0000" phpunit="12.5.0" coverage="12.5.0">
                <runtime name="PHP" version="8.3.0" url="https://php.net"/>
                <driver name="pcov" version="1.0.12"/>
              </build>
              <project source="{$sourceRoot}">
                <tests>
                  <test name="Synthetic::test" size="unknown" status="success" time="0.001"/>
                </tests>
                <directory name="/">
                  <totals/>
            {$entries}    </directory>
              </project>
            </phpunit>

            XML);

        return $directory;
    }

    /**
     * The <directory> and <file> elements below a directory, one <directory> per path segment.
     *
     * @param list<array{dir: string, name: string, href: string, sha1: string|null}> $entries
     */
    private static function entries(array $entries, string $dir, string $indent): string
    {
        $children = [];
        foreach ($entries as $entry) {
            if ($entry['dir'] !== $dir && ('' === $dir || str_starts_with($entry['dir'], $dir . '/'))) {
                $rest = '' === $dir ? $entry['dir'] : substr($entry['dir'], \strlen($dir) + 1);
                $children[explode('/', $rest)[0]] = true;
            }
        }
        $out = '';
        foreach (array_keys($children) as $child) {
            $out .= \sprintf('%s<directory name="%s">' . "\n" . '%s  <totals/>' . "\n", $indent, $child, $indent)
                . self::entries($entries, ('' === $dir ? '' : $dir . '/') . $child, $indent . '  ')
                . $indent . '</directory>' . "\n";
        }
        foreach ($entries as $entry) {
            if ($entry['dir'] === $dir) {
                $hash = null === $entry['sha1'] ? '' : \sprintf(' hash="%s"', $entry['sha1']);
                $out .= \sprintf('%s<file name="%s" href="%s"%s><totals/></file>' . "\n", $indent, $entry['name'], $entry['href'], $hash);
            }
        }

        return $out;
    }

    /**
     * @param array<int, list<string>> $lines
     */
    private static function fileXml(string $name, string $path, ?string $sha1, array $lines): string
    {
        $coverage = '';
        foreach ($lines as $line => $tests) {
            $coverage .= \sprintf('      <line nr="%d">' . "\n", $line);
            foreach ($tests as $test) {
                $coverage .= \sprintf('        <covered by="%s"/>' . "\n", htmlspecialchars($test, \ENT_XML1 | \ENT_QUOTES));
            }
            $coverage .= '      </line>' . "\n";
        }
        $hash = null === $sha1 ? '' : \sprintf(' hash="%s"', $sha1);

        return '<?xml version="1.0"?>' . "\n"
            . '<phpunit xmlns="' . self::NS . '">' . "\n"
            . \sprintf('  <file name="%s" path="%s"%s>', $name, $path, $hash) . "\n"
            . '    <totals/>' . "\n"
            . '    <coverage>' . "\n" . $coverage . '    </coverage>' . "\n"
            . '    <source>' . "\n" . '      <line no="1"><token name="T_OPEN_TAG">&lt;?php</token></line>' . "\n" . '    </source>' . "\n"
            . '  </file>' . "\n"
            . '</phpunit>' . "\n";
    }
}
