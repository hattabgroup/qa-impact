<?php

declare(strict_types=1);

namespace QaImpact\Config;

use QaImpact\Adapter\AdapterDetector;
use QaImpact\Adapter\AdapterRegistry;
use QaImpact\Exception\InvalidInputException;

/**
 * Declares every supported configuration key, its type and default.
 * Keys are dotted paths; in qa-impact.yml they are written as nested maps.
 */
final class ConfigSchema
{
    public const string TYPE_PATH = 'path';
    public const string TYPE_INT = 'int';
    public const string TYPE_ENUM = 'enum';
    public const string TYPE_LIST = 'list';

    /**
     * @return array<string, array{type: string, default: mixed, choices?: list<string>, min?: int}>
     */
    public static function definitions(): array
    {
        return [
            'cache_dir' => ['type' => self::TYPE_PATH, 'default' => null],
            // "auto" detects the framework on the head commit (ADR 0003); a list of names always wins.
            'adapters' => ['type' => self::TYPE_LIST, 'default' => [AdapterDetector::AUTO], 'choices' => [AdapterDetector::AUTO, ...AdapterRegistry::NAMES]],
            'index.vendor' => ['type' => self::TYPE_ENUM, 'default' => 'all', 'choices' => ['all', 'xml-only', 'none']],
            // Glob patterns (fnmatch, `*` also matches `/`); a trailing `/` means "this directory and everything below".
            // Unset, the adapters' defaults apply (build output, caches, uploads; see config:dump); a list replaces them.
            'index.exclude' => ['type' => self::TYPE_LIST, 'default' => []],
            // PHP files larger than this are recorded as skipped, not parsed (data tables such as PDF fonts).
            'index.max_file_kb' => ['type' => self::TYPE_INT, 'default' => 1024, 'min' => 1],
            // Composer packages (fnmatch on the package name, e.g. acme/*) whose code is compared when composer.lock moves them.
            'vendor.diff_packages' => ['type' => self::TYPE_LIST, 'default' => []],
            // Composer packages (fnmatch) whose installed copy stands in for the version a revision locks when vendor/ holds
            // another one and that version is nowhere on this machine (a dev server on a develop branch ahead of the tag).
            'vendor.use_installed' => ['type' => self::TYPE_LIST, 'default' => []],
            'analysis.max_depth' => ['type' => self::TYPE_INT, 'default' => 8, 'min' => 1],
            'analysis.max_fanout' => ['type' => self::TYPE_INT, 'default' => 200, 'min' => 1],
            'scenarios.catalogs' => ['type' => self::TYPE_LIST, 'default' => []],
            // A PHPUnit XML coverage report of the head commit (phpunit --coverage-xml <dir>): links the tests that executed changed code.
            'tests.coverage_xml' => ['type' => self::TYPE_PATH, 'default' => null],
        ];
    }

    public static function has(string $key): bool
    {
        return \array_key_exists($key, self::definitions());
    }

    /**
     * Environment variable name for a key: cache_dir -> QA_IMPACT_CACHE_DIR,
     * analysis.max_depth -> QA_IMPACT_ANALYSIS_MAX_DEPTH.
     */
    public static function envName(string $key): string
    {
        return 'QA_IMPACT_' . strtoupper(str_replace(['.', '-'], '_', $key));
    }

    /**
     * Validates a value that came from YAML (already typed).
     */
    public static function validateTyped(string $key, mixed $value, string $origin): mixed
    {
        $def = self::definition($key, $origin);

        return match ($def['type']) {
            self::TYPE_PATH => \is_string($value) && '' !== $value
                ? $value
                : throw self::typeError($key, 'a non-empty string path', $value, $origin),
            self::TYPE_INT => \is_int($value)
                ? self::checkMin($key, $value, $def['min'] ?? null, $origin)
                : throw self::typeError($key, 'an integer', $value, $origin),
            self::TYPE_ENUM => \is_string($value)
                ? self::checkChoice($key, $value, $def['choices'] ?? [], $origin)
                : throw self::typeError($key, 'a string', $value, $origin),
            self::TYPE_LIST => self::checkList($key, $value, $def['choices'] ?? null, $origin),
            default => throw new \LogicException(\sprintf('Unknown type "%s" for key "%s".', $def['type'], $key)),
        };
    }

    /**
     * Parses and validates a value that came from a string source (env var or --set flag).
     */
    public static function parseString(string $key, string $raw, string $origin): mixed
    {
        $def = self::definition($key, $origin);
        $raw = trim($raw);

        $typed = match ($def['type']) {
            self::TYPE_INT => 1 === preg_match('/^-?\d+$/', $raw)
                ? (int) $raw
                : throw self::typeError($key, 'an integer', $raw, $origin),
            self::TYPE_LIST => '' === $raw ? [] : array_map('trim', explode(',', $raw)),
            default => $raw,
        };

        return self::validateTyped($key, $typed, $origin);
    }

    /**
     * @return array{type: string, default: mixed, choices?: list<string>, min?: int}
     */
    private static function definition(string $key, string $origin): array
    {
        return self::definitions()[$key]
            ?? throw new InvalidInputException(\sprintf(
                'Unknown configuration key "%s" in %s. Known keys: %s.',
                $key,
                $origin,
                implode(', ', array_keys(self::definitions())),
            ));
    }

    private static function checkMin(string $key, int $value, ?int $min, string $origin): int
    {
        if (null !== $min && $value < $min) {
            throw new InvalidInputException(\sprintf('Configuration key "%s" in %s must be >= %d, got %d.', $key, $origin, $min, $value));
        }

        return $value;
    }

    /**
     * @param list<string> $choices
     */
    private static function checkChoice(string $key, string $value, array $choices, string $origin): string
    {
        if (!\in_array($value, $choices, true)) {
            throw new InvalidInputException(\sprintf(
                'Configuration key "%s" in %s must be one of [%s], got "%s".',
                $key,
                $origin,
                implode(', ', $choices),
                $value,
            ));
        }

        return $value;
    }

    /**
     * @param list<string>|null $choices
     *
     * @return list<string>
     */
    private static function checkList(string $key, mixed $value, ?array $choices, string $origin): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw self::typeError($key, 'a list of strings', $value, $origin);
        }

        $result = [];
        foreach ($value as $item) {
            if (!\is_string($item) || '' === $item) {
                throw self::typeError($key, 'a list of non-empty strings', $value, $origin);
            }
            if (null !== $choices) {
                self::checkChoice($key, $item, $choices, $origin);
            }
            $result[] = $item;
        }

        return $result;
    }

    private static function typeError(string $key, string $expected, mixed $actual, string $origin): InvalidInputException
    {
        return new InvalidInputException(\sprintf(
            'Configuration key "%s" in %s must be %s, got %s.',
            $key,
            $origin,
            $expected,
            get_debug_type($actual),
        ));
    }
}
