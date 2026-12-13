<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use QaImpact\Adapter\Laravel\ComposerFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\ParseIssue;

/**
 * The project's composer.json (what it requires, its PSR-4 namespaces) and composer.lock (the
 * installed versions), read as data. Only the files at the repository root.
 */
final class ComposerExtractor implements FileExtractor
{
    public function id(): string
    {
        return 'laravel-composer@1';
    }

    public function supports(string $path): bool
    {
        return 'composer.json' === $path || 'composer.lock' === $path;
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        try {
            $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return FileFacts::failed([new ParseIssue('Invalid JSON: ' . $e->getMessage(), 1)]);
        }
        if (!\is_array($data)) {
            return new FileFacts();
        }

        return new FileFacts(config: 'composer.lock' === $path ? self::lock($data, $content) : self::manifest($data, $content));
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<ConfigFact>
     */
    private static function lock(array $data, string $content): array
    {
        $facts = [];
        foreach (['packages' => false, 'packages-dev' => true] as $key => $dev) {
            foreach (\is_array($data[$key] ?? null) ? $data[$key] : [] as $package) {
                $name = \is_array($package) ? ($package['name'] ?? null) : null;
                $version = \is_array($package) ? ($package['version'] ?? null) : null;
                if (\is_string($name) && \is_string($version)) {
                    $providers = self::providers($package);
                    $facts[] = new ConfigFact(ComposerFacts::PACKAGE, '*', $name, '', $version, ['dev' => $dev, ...[] === $providers ? [] : ['providers' => $providers]], self::line($content, '/"name"\s*:\s*"' . preg_quote($name, '/') . '"/'));
                }
            }
        }

        return $facts;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<ConfigFact>
     */
    private static function manifest(array $data, string $content): array
    {
        $facts = [];
        foreach (['require' => false, 'require-dev' => true] as $key => $dev) {
            foreach (\is_array($data[$key] ?? null) ? $data[$key] : [] as $name => $constraint) {
                if (\is_string($name) && \is_string($constraint)) {
                    $facts[] = new ConfigFact(ComposerFacts::REQUIRE, '*', $name, '', $constraint, ['dev' => $dev], self::line($content, '/"' . preg_quote($name, '/') . '"\s*:/'));
                }
            }
        }
        $extra = \is_array($data['extra'] ?? null) && \is_array($data['extra']['laravel'] ?? null) ? $data['extra']['laravel'] : [];
        foreach (\is_array($extra['dont-discover'] ?? null) ? $extra['dont-discover'] : [] as $package) {
            if (\is_string($package)) {
                $facts[] = new ConfigFact(ComposerFacts::DONT_DISCOVER, '*', $package, '', '', [], self::line($content, '/"dont-discover"\s*:/'));
            }
        }
        foreach (['autoload' => false, 'autoload-dev' => true] as $key => $dev) {
            $psr4 = \is_array($data[$key] ?? null) && \is_array($data[$key]['psr-4'] ?? null) ? $data[$key]['psr-4'] : [];
            foreach ($psr4 as $namespace => $paths) {
                $paths = array_values(array_filter(\is_array($paths) ? $paths : [$paths], 'is_string'));
                if (\is_string($namespace) && [] !== $paths) {
                    $facts[] = new ConfigFact(ComposerFacts::AUTOLOAD, '*', $namespace, '', $paths[0], ['paths' => $paths, 'dev' => $dev], self::line($content, '/"' . preg_quote(addcslashes($namespace, '\\'), '/') . '"\s*:/'));
                }
            }
        }

        return $facts;
    }

    /**
     * The service providers Laravel discovers in a package (`extra.laravel.providers`).
     *
     * @param array<mixed> $package
     *
     * @return list<string>
     */
    private static function providers(array $package): array
    {
        $laravel = \is_array($package['extra'] ?? null) && \is_array($package['extra']['laravel'] ?? null) ? $package['extra']['laravel'] : [];

        return array_values(array_filter(\is_array($laravel['providers'] ?? null) ? $laravel['providers'] : [], 'is_string'));
    }

    /** The line of the first match, or 1. */
    private static function line(string $content, string $pattern): int
    {
        return 1 === preg_match($pattern, $content, $m, \PREG_OFFSET_CAPTURE) ? substr_count($content, "\n", 0, $m[0][1]) + 1 : 1;
    }
}
