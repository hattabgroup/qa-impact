<?php

declare(strict_types=1);

namespace QaImpact\Git;

/**
 * Lists the files of a commit's tree (`git ls-tree -r`), without a checkout.
 */
final class TreeLister
{
    public function __construct(private readonly GitRunner $git) {}

    /**
     * @param list<string> $paths optional path prefixes to restrict the listing to
     *
     * @return list<array{path: string, blob: string, mode: string}> regular files and symlinks, sorted by path
     */
    public function files(string $commit, array $paths = []): array
    {
        $output = $this->git->mustRun(['ls-tree', '-r', '-z', '--full-tree', $commit, '--', ...$paths]);

        $files = [];
        foreach (explode("\0", $output) as $record) {
            if ('' === $record) {
                continue;
            }
            // "<mode> <type> <object>\t<path>"
            [$meta, $path] = explode("\t", $record, 2) + [1 => ''];
            [$mode, $type, $object] = explode(' ', $meta) + [1 => '', 2 => ''];
            if ('blob' === $type) {
                $files[] = ['path' => $path, 'blob' => $object, 'mode' => $mode];
            }
        }
        usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }
}
