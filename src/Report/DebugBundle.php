<?php

declare(strict_types=1);

namespace QaImpact\Report;

use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\BlobReader;
use QaImpact\Git\GitRunner;
use QaImpact\Result\JsonWriter;
use QaImpact\Support\Json;

/**
 * A zip file to attach to a report of an inaccurate finding: the result, the report, the resolved configuration,
 * and the versions of the tool, PHP and Git. Source files are included only on request: the files the change
 * touched and the files the evidence cites, at the revisions it cites them.
 *
 * Absolute paths of the repository and the home directory are replaced with <repo> and ~.
 */
final class DebugBundle
{
    public const string DEFAULT_FILE = 'qa-impact-bundle.zip';

    /** Larger source files are listed in sources-skipped.txt instead of being included. */
    private const int MAX_SOURCE_BYTES = 1 << 20;

    /**
     * @param string       $json    the result document, as JsonWriter encodes it
     * @param list<string> $command the command line
     *
     * @return array{files: int, sources: int} what the bundle holds
     */
    public static function write(string $file, string $json, Config $config, array $command, bool $includeSources): array
    {
        if (!str_ends_with(strtolower($file), '.zip')) {
            throw new InvalidInputException(\sprintf('The debug bundle must be a .zip file, not %s.', $file));
        }
        if (!class_exists(\PharData::class)) {
            throw new InvalidInputException('The debug bundle needs PHP\'s phar extension.');
        }
        $directory = \dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create the directory %s.', $directory));
        }

        $document = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($document));
        $redact = self::redactor($config);

        $entries = [
            'README.txt' => self::readme($includeSources),
            JsonWriter::JSON_FILE => $json,
            JsonWriter::MARKDOWN_FILE => (new MarkdownRenderer())->render($document),
            'config.json' => $redact(Json::encode(self::configuration($config))),
            'environment.json' => $redact(Json::encode(self::environment($document, $command))),
        ];
        $sources = 0;
        if ($includeSources) {
            $skipped = [];
            foreach (self::sources($document, $config->repository->root, $skipped) as $name => $content) {
                $entries[$name] = $content;
                ++$sources;
            }
            if ([] !== $skipped) {
                $entries['sources-skipped.txt'] = implode("\n", $skipped) . "\n";
            }
        }

        $temporary = $directory . '/.qa-impact-bundle-' . getmypid() . '.zip';
        @unlink($temporary);

        try {
            $zip = new \PharData($temporary, 0, null, \Phar::ZIP);
            foreach ($entries as $name => $content) {
                $zip->addFromString('qa-impact-bundle/' . $name, $content);
            }
            unset($zip);
        } catch (\Exception $e) {
            @unlink($temporary);

            throw new InvalidInputException(\sprintf('Cannot write the debug bundle %s: %s', $file, $e->getMessage()), $e);
        }
        if (!@rename($temporary, $file)) {
            @unlink($temporary);

            throw new InvalidInputException(\sprintf('Cannot write the debug bundle %s.', $file));
        }

        return ['files' => \count($entries), 'sources' => $sources];
    }

    private static function readme(bool $includeSources): string
    {
        $sources = $includeSources
            ? "sources/<commit>/<path>  The files the change touched and the files the evidence cites, at those commits.\n"
                . "                         These are your project's code: check you may share them.\n"
            : "No source files: run analyze again with --include-sources to add them.\n";

        return <<<TXT
            QA Impact debug bundle
            ======================

            qa-impact.json     The result. It names your classes, methods, files and modules, and quotes
                               short code excerpts (the "expression" of possible callers).
            qa-impact.md       The report rendered from it. The finding ids (ep:..., sym:..., scn:...) are its anchors.
            config.json        The resolved configuration, and where each value came from.
            environment.json   The versions of QA Impact, PHP, the PHP extensions it uses and Git, and the command line.
            {$sources}
            Check everything before you attach this file to a public issue.
            https://github.com/hattabgroup/qa-impact/blob/main/docs/reporting-inaccurate-findings.md

            TXT;
    }

    /**
     * @return array<string, mixed>
     */
    private static function configuration(Config $config): array
    {
        $settings = [];
        foreach ($config->values() as $key => $value) {
            $settings[$key] = ['value' => $value, 'source' => $config->source($key)];
        }

        return ['repo' => $config->repository->root, 'config_file' => $config->configFile, 'settings' => $settings];
    }

    /**
     * @param array<mixed> $document
     * @param list<string> $command
     *
     * @return array<string, mixed>
     */
    private static function environment(array $document, array $command): array
    {
        $git = (new GitRunner(sys_get_temp_dir(), 10.0))->run(['--version']);
        $sqlite = null;
        if (\extension_loaded('pdo_sqlite')) {
            $version = (new \PDO('sqlite::memory:'))->query('select sqlite_version()');
            $sqlite = false === $version ? null : $version->fetchColumn();
        }
        $extensions = [];
        foreach (['dom', 'libxml', 'pdo_sqlite', 'phar'] as $extension) {
            $extensions[$extension] = phpversion($extension);
        }

        return [
            'tool' => $document['tool'] ?? null,
            'php' => \PHP_VERSION,
            'php_extensions' => $extensions,
            'sqlite' => $sqlite,
            'git' => $git->isSuccessful() ? trim($git->stdout) : null,
            'os' => \PHP_OS_FAMILY,
            'command' => $command,
        ];
    }

    /**
     * The files the change touched (base and head) and the files every location in the result cites, at the
     * commit it cites them.
     *
     * @param array<mixed> $document
     * @param list<string> $skipped  files left out, with the reason
     *
     * @return array<string, string> zip entry => content
     */
    private static function sources(array $document, string $repository, array &$skipped): array
    {
        $input = \is_array($document['input'] ?? null) ? $document['input'] : [];
        $base = self::commit($input['base'] ?? null);
        $head = self::commit($input['head'] ?? null);

        $wanted = [];
        foreach (\is_array($document['changes'] ?? null) ? $document['changes'] : [] as $change) {
            if (!\is_array($change) || !\is_string($change['path'] ?? null)) {
                continue;
            }
            $status = $change['status'] ?? null;
            if (null !== $head && 'D' !== $status) {
                $wanted[$head . ':' . $change['path']] = [$head, $change['path']];
            }
            $old = \is_string($change['old_path'] ?? null) ? $change['old_path'] : $change['path'];
            if (null !== $base && 'A' !== $status) {
                $wanted[$base . ':' . $old] = [$base, $old];
            }
        }
        self::locations($document, $wanted);
        ksort($wanted);

        $reader = new BlobReader($repository);
        $files = [];
        foreach ($wanted as [$commit, $path]) {
            if (str_starts_with($path, '/') || \in_array('..', explode('/', $path), true)) {
                continue;
            }
            $content = $reader->read($commit . ':' . $path);
            if (null === $content) {
                continue;
            }
            if (\strlen($content) > self::MAX_SOURCE_BYTES) {
                $skipped[] = \sprintf('%s:%s (%d bytes, over %d)', $commit, $path, \strlen($content), self::MAX_SOURCE_BYTES);

                continue;
            }
            $files['sources/' . $commit . '/' . $path] = $content;
        }
        $reader->close();

        return $files;
    }

    /**
     * Every {rev, path} location anywhere in the result.
     *
     * @param array<mixed>                            $node
     * @param array<string, array{0: string, 1: string}> $wanted
     */
    private static function locations(array $node, array &$wanted): void
    {
        if (\is_string($node['rev'] ?? null) && \is_string($node['path'] ?? null) && 1 === preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/', $node['rev'])) {
            $wanted[$node['rev'] . ':' . $node['path']] = [$node['rev'], $node['path']];
        }
        foreach ($node as $child) {
            if (\is_array($child)) {
                self::locations($child, $wanted);
            }
        }
    }

    private static function commit(mixed $revision): ?string
    {
        return \is_array($revision) && \is_string($revision['commit'] ?? null) ? $revision['commit'] : null;
    }

    /**
     * Replaces the repository's absolute path with <repo> and the home directory with ~, in JSON text. Only whole
     * path segments match: a home of /home/al leaves /home/alice alone.
     *
     * @return \Closure(string): string
     */
    private static function redactor(Config $config): \Closure
    {
        $paths = [$config->repository->root => '<repo>'];
        $home = getenv('HOME');
        if (\is_string($home) && '' !== trim($home, '/')) {
            $paths[rtrim($home, '/')] = '~';
        }
        $patterns = [];
        foreach ($paths as $path => $replacement) {
            $escaped = substr(json_encode($path, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), 1, -1);
            $patterns['~' . preg_quote($escaped, '~') . '(?=/|"|$)~'] = $replacement;
        }

        // The repository first: it is usually inside the home directory.
        return static fn(string $text): string => (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }
}
