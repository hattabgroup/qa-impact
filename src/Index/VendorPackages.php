<?php

declare(strict_types=1);

namespace QaImpact\Index;

/**
 * Compares the packages of two composer.lock files: the one a revision records and the one the
 * installed vendor/ was built from. A package is "the same" when its version and its source (or
 * dist) reference are equal, so its installed files are exactly the files that revision used.
 *
 * Metapackages are left out: they install no files, and the packages they require are listed
 * on their own.
 *
 * A dev version without a reference (typically a Composer path repository, whose files are a
 * symlink to whatever is checked out now) is never the same: nothing proves its content.
 *
 * A package is inert when its lock entry shows it cannot add framework components: a plain
 * library, Composer plugin or coding standard that registers no Magento component (no
 * registration.php among its autoload files) and no Laravel provider (no extra.laravel), or a
 * Magento language pack (translations only). Leaving one out of the index hides no entry point.
 */
final readonly class VendorPackages
{
    /**
     * @param array<string, array{version: string, fingerprint: ?string, reference: ?string, inert: bool}> $packages lowercase name → version,
     *                                                                                          fingerprint (null: content unknown), the
     *                                                                                          source reference (the Git commit, when installed from Git)
     *                                                                                          and whether the package is inert
     */
    private function __construct(public array $packages) {}

    private const array INERT_TYPES = ['library', 'composer-plugin', 'composer-installer', 'phpcodesniffer-standard'];

    /**
     * Null when the content is not a composer.lock with package objects.
     */
    public static function fromLock(string $json): ?self
    {
        $lock = json_decode($json, true);
        if (!\is_array($lock) || !\is_array($lock['packages'] ?? null)) {
            return null;
        }
        $packages = [];
        foreach ([...$lock['packages'], ...(\is_array($lock['packages-dev'] ?? null) ? $lock['packages-dev'] : [])] as $package) {
            if (!\is_array($package) || !\is_string($package['name'] ?? null) || !\is_string($package['version'] ?? null)) {
                return null;
            }
            if ('metapackage' === ($package['type'] ?? null)) {
                continue;
            }
            $reference = self::reference($package['source'] ?? null) ?? self::reference($package['dist'] ?? null);
            $version = $package['version'];
            $dev = str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');
            $packages[strtolower($package['name'])] = [
                'version' => $version,
                'fingerprint' => null === $reference && $dev ? null : $version . '#' . ($reference ?? ''),
                'reference' => self::reference($package['source'] ?? null),
                'inert' => self::inert($package),
            ];
        }
        ksort($packages);

        return new self($packages);
    }

    /**
     * Splits this revision's packages into those installed at the same version and those that
     * are not (a different version, or not installed at all).
     *
     * @return array{same: list<string>, different: list<array{name: string, version: string, installed: ?string, inert: bool}>}
     */
    public function compareWith(self $installed): array
    {
        $same = [];
        $different = [];
        foreach ($this->packages as $name => $package) {
            $other = $installed->packages[$name] ?? null;
            if (null !== $package['fingerprint'] && null !== $other && $package['fingerprint'] === $other['fingerprint']) {
                $same[] = $name;
            } else {
                $different[] = ['name' => $name, 'version' => $package['version'], 'installed' => $other['version'] ?? null, 'inert' => $package['inert']];
            }
        }

        return ['same' => $same, 'different' => $different];
    }

    /**
     * @param array<mixed> $package a composer.lock package entry
     */
    private static function inert(array $package): bool
    {
        $type = \is_string($package['type'] ?? null) ? $package['type'] : 'library';
        if ('magento2-language' === $type) {
            return true;
        }
        if (!\in_array($type, self::INERT_TYPES, true) || isset($package['extra']['laravel'])) {
            return false;
        }
        foreach ((array) ($package['autoload']['files'] ?? []) as $file) {
            if (\is_string($file) && 'registration.php' === basename($file)) {
                return false;
            }
        }

        return true;
    }

    private static function reference(mixed $source): ?string
    {
        if (!\is_array($source)) {
            return null;
        }
        $reference = $source['reference'] ?? $source['shasum'] ?? null;

        return \is_string($reference) && '' !== $reference ? $reference : null;
    }
}
