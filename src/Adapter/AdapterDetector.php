<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Config\Config;
use QaImpact\Exception\InvalidInputException;
use QaImpact\Git\GitRunner;

/**
 * Chooses the adapters for `adapters: [auto]` by running every shipped adapter's detect() on the
 * head tree, read-only and from Git (ADR 0003). An explicit list always wins and detection does
 * not run. Several matches run together; no match runs magento, as v0.1 did; both with a warning.
 */
final class AdapterDetector
{
    public const string AUTO = 'auto';

    private const string FALLBACK = 'magento';

    /**
     * @param list<string> $configured the `adapters` setting
     * @param ?string      $commit     the head commit; null when the repository has none
     */
    public static function select(array $configured, string $repositoryRoot, ?string $commit): AdapterSelection
    {
        if (\in_array(self::AUTO, $configured, true)) {
            if ([self::AUTO] !== array_values(array_unique($configured))) {
                throw new InvalidInputException(\sprintf('adapters: "%s" detects the framework and cannot be combined with adapter names (%s).', self::AUTO, implode(', ', $configured)));
            }

            return self::detect($repositoryRoot, $commit);
        }

        return new AdapterSelection(AdapterRegistry::create($configured), AdapterSelection::CONFIGURED);
    }

    /**
     * @param ?string $commit the head commit; null: HEAD, when the repository has one
     */
    public static function forConfig(Config $config, ?string $commit = null): AdapterSelection
    {
        $configured = $config->get('adapters');
        \assert(\is_array($configured));
        $root = $config->repository->root;
        if (null === $commit && \in_array(self::AUTO, $configured, true)) {
            $head = (new GitRunner($root))->run(['rev-parse', '--verify', '--quiet', 'HEAD^{commit}']);
            $commit = $head->isSuccessful() ? trim($head->stdout) : null;
        }

        return self::select(array_values(array_map('strval', $configured)), $root, $commit);
    }

    private static function detect(string $repositoryRoot, ?string $commit): AdapterSelection
    {
        $matched = [];
        if (null !== $commit) {
            $tree = new RepositoryTree($repositoryRoot, $commit);
            foreach (AdapterRegistry::create(AdapterRegistry::NAMES) as $adapter) {
                if ($adapter->detect($tree)) {
                    $matched[] = $adapter;
                }
            }
        }
        $at = null === $commit ? 'the repository has no commit' : 'at ' . substr($commit, 0, 7);
        if ([] === $matched) {
            return new AdapterSelection(AdapterRegistry::create([self::FALLBACK]), AdapterSelection::FALLBACK, [\sprintf(
                'adapters: auto detected no framework (%s); using %s, as v0.1 did. Set "adapters" in qa-impact.yml to choose.',
                $at,
                self::FALLBACK,
            )]);
        }
        $selection = new AdapterSelection($matched, AdapterSelection::DETECTED);
        if (\count($matched) > 1) {
            return new AdapterSelection($matched, AdapterSelection::DETECTED, [\sprintf(
                'adapters: auto detected several frameworks (%s, %s); all of them run. Set "adapters" in qa-impact.yml to choose.',
                implode(', ', $selection->names()),
                $at,
            )]);
        }

        return $selection;
    }
}
