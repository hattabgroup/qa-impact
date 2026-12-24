<?php

declare(strict_types=1);

namespace QaImpact\Config;

use QaImpact\Exception\InvalidInputException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Resolves configuration with the precedence:
 *   CLI flags  >  QA_IMPACT_* environment  >  config file  >  defaults.
 *
 * The config file is --config (or QA_IMPACT_CONFIG) when given, otherwise
 * <repo>/qa-impact.yml when present. Nothing is ever written to the target repository.
 */
final class ConfigLoader
{
    public const string DEFAULT_FILE_NAME = 'qa-impact.yml';
    public const int FILE_FORMAT_VERSION = 1;

    public function __construct(private readonly string $toolRoot) {}

    /**
     * @param array<string, string> $env  usually getenv()
     * @param array<string, string> $sets dotted key => raw value from --set flags
     */
    public function load(
        string $repoPath,
        string $cwd,
        array $env,
        ?string $configPath = null,
        ?string $cacheDirFlag = null,
        array $sets = [],
    ): Config {
        $repository = TargetRepository::resolve($repoPath, $cwd);

        $values = [];
        $sources = [];
        foreach (ConfigSchema::definitions() as $key => $def) {
            $values[$key] = $def['default'];
            $sources[$key] = 'default';
        }

        // 1. Config file.
        $configFile = $this->locateConfigFile($repository, $cwd, $env, $configPath);
        if (null !== $configFile) {
            $label = 'file ' . $configFile;
            foreach ($this->readConfigFile($configFile) as $key => $value) {
                $value = ConfigSchema::validateTyped($key, $value, $label);
                $value = self::absolutizePaths($key, $value, \dirname($configFile));
                $values[$key] = $value;
                $sources[$key] = $label;
            }
        }

        // 2. Environment.
        foreach (array_keys(ConfigSchema::definitions()) as $key) {
            $name = ConfigSchema::envName($key);
            if (isset($env[$name]) && '' !== $env[$name]) {
                $value = ConfigSchema::parseString($key, $env[$name], 'env ' . $name);
                $values[$key] = self::absolutizePaths($key, $value, $cwd);
                $sources[$key] = 'env ' . $name;
            }
        }

        // 3. CLI flags (--set first, then dedicated flags which are more specific).
        foreach ($sets as $key => $raw) {
            $value = ConfigSchema::parseString($key, $raw, '--set ' . $key);
            $values[$key] = self::absolutizePaths($key, $value, $cwd);
            $sources[$key] = 'flag --set ' . $key;
        }
        if (null !== $cacheDirFlag && '' !== $cacheDirFlag) {
            $values['cache_dir'] = TargetRepository::absolutize($cacheDirFlag, $cwd);
            $sources['cache_dir'] = 'flag --cache-dir';
        }

        // 4. Computed default for the cache directory: outside the target repository.
        if (null === $values['cache_dir']) {
            $values['cache_dir'] = $this->defaultCacheBase($env) . '/qa-impact/' . sha1($repository->root);
        }

        return new Config($repository, $this->toolRoot, $configFile, $values, $sources);
    }

    /**
     * Paths in the configuration are relative to the file that sets them (or to the working
     * directory for environment variables and flags): cache_dir, the scenario catalogs and the test coverage.
     */
    private static function absolutizePaths(string $key, mixed $value, string $base): mixed
    {
        return match ($key) {
            'cache_dir', 'tests.coverage_xml' => \is_string($value) ? TargetRepository::absolutize($value, $base) : $value,
            'scenarios.catalogs' => \is_array($value) ? array_map(static fn(mixed $path): mixed => \is_string($path) ? TargetRepository::absolutize($path, $base) : $path, $value) : $value,
            default => $value,
        };
    }

    /**
     * @param array<string, string> $env
     */
    private function locateConfigFile(TargetRepository $repository, string $cwd, array $env, ?string $configPath): ?string
    {
        if (null === $configPath && isset($env['QA_IMPACT_CONFIG']) && '' !== $env['QA_IMPACT_CONFIG']) {
            $configPath = $env['QA_IMPACT_CONFIG'];
        }

        if (null !== $configPath) {
            $absolute = TargetRepository::absolutize($configPath, $cwd);
            if (!is_file($absolute) || !is_readable($absolute)) {
                throw new InvalidInputException(\sprintf('Configuration file not found or not readable: %s', $configPath));
            }

            return realpath($absolute) ?: $absolute;
        }

        $default = $repository->root . '/' . self::DEFAULT_FILE_NAME;

        return is_file($default) ? $default : null;
    }

    /**
     * @return array<string, mixed> dotted key => typed value
     */
    private function readConfigFile(string $file): array
    {
        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException $e) {
            throw new InvalidInputException(\sprintf('Invalid YAML in %s: %s', $file, $e->getMessage()), $e);
        }

        if (null === $data) {
            return [];
        }
        if (!\is_array($data) || ([] !== $data && array_is_list($data))) {
            throw new InvalidInputException(\sprintf('Configuration file %s must contain a map of settings.', $file));
        }

        $version = $data['version'] ?? self::FILE_FORMAT_VERSION;
        if (self::FILE_FORMAT_VERSION !== $version) {
            throw new InvalidInputException(\sprintf(
                'Unsupported configuration version %s in %s; this tool supports version %d.',
                json_encode($version),
                $file,
                self::FILE_FORMAT_VERSION,
            ));
        }
        unset($data['version']);

        return $this->flatten($data, '', $file);
    }

    /**
     * Flattens nested maps into dotted keys, stopping at known keys so list values stay intact.
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private function flatten(array $data, string $prefix, string $file): array
    {
        $flat = [];
        foreach ($data as $name => $value) {
            $key = $prefix . $name;
            if (ConfigSchema::has($key)) {
                $flat[$key] = $value;
            } elseif (\is_array($value) && [] !== $value && !array_is_list($value)) {
                $flat += $this->flatten($value, $key . '.', $file);
            } else {
                throw new InvalidInputException(\sprintf(
                    'Unknown configuration key "%s" in file %s. Known keys: %s.',
                    $key,
                    $file,
                    implode(', ', array_keys(ConfigSchema::definitions())),
                ));
            }
        }

        return $flat;
    }

    /**
     * @param array<string, string> $env
     */
    private function defaultCacheBase(array $env): string
    {
        $xdg = $env['XDG_CACHE_HOME'] ?? '';
        if ('' !== $xdg && str_starts_with($xdg, '/')) {
            return rtrim($xdg, '/');
        }

        $home = $env['HOME'] ?? '';
        if ('' !== $home) {
            return rtrim($home, '/') . '/.cache';
        }

        return rtrim(sys_get_temp_dir(), '/');
    }
}
