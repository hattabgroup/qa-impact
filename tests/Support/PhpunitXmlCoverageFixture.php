<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

/**
 * Writes a synthetic PHPUnit XML coverage report (the layout of `phpunit --coverage-xml <dir>`):
 * index.xml with the project's source root and nested directories, and one XML file per source
 * file with its path, SHA-1 and, per executed line, the tests that ran it.
 */
final class PhpunitXmlCoverageFixture
{
    private const string NS = 'https://schema.phpunit.de/coverage/1.0';

    /**
     * @param array<string, array{sha1: string, lines: array<int, list<string>>}> $files path below the source root → file
     */
    public static function write(string $directory, string $sourceRoot, array $files): string
    {
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create ' . $directory);
        }
        ksort($files);
        $tree = [];
        foreach ($files as $path => $file) {
            $parts = explode('/', $path);
            $name = array_pop($parts);
            $href = str_replace('/', '_', $path) . '.xml';
            $tree[implode('/', $parts)][] = ['name' => $name, 'href' => $href, 'sha1' => $file['sha1']];
            file_put_contents($directory . '/' . $href, self::fileXml($name, '/' . implode('/', $parts), $file['sha1'], $file['lines']));
        }

        $entries = '';
        foreach ($tree as $dir => $entriesOfDir) {
            $inner = '';
            foreach ($entriesOfDir as $entry) {
                $inner .= \sprintf('      <file name="%s" href="%s" hash="%s"><totals/></file>' . "\n", $entry['name'], $entry['href'], $entry['sha1']);
            }
            $entries .= '' === $dir
                ? $inner
                : \sprintf('    <directory name="%s">' . "\n" . '%s    </directory>' . "\n", $dir, $inner);
        }
        $ns = self::NS;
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
     * @param array<int, list<string>> $lines
     */
    private static function fileXml(string $name, string $path, string $sha1, array $lines): string
    {
        $coverage = '';
        foreach ($lines as $line => $tests) {
            $coverage .= \sprintf('      <line nr="%d">' . "\n", $line);
            foreach ($tests as $test) {
                $coverage .= \sprintf('        <covered by="%s"/>' . "\n", htmlspecialchars($test, \ENT_XML1 | \ENT_QUOTES));
            }
            $coverage .= '      </line>' . "\n";
        }

        return '<?xml version="1.0"?>' . "\n"
            . '<phpunit xmlns="' . self::NS . '">' . "\n"
            . \sprintf('  <file name="%s" path="%s" hash="%s">', $name, $path, $sha1) . "\n"
            . '    <totals/>' . "\n"
            . '    <coverage>' . "\n" . $coverage . '    </coverage>' . "\n"
            . '  </file>' . "\n"
            . '</phpunit>' . "\n";
    }
}
