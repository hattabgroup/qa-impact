<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

/**
 * The config fact types ComposerExtractor records.
 */
final class ComposerFacts
{
    /** composer.lock: subject package name, value installed version, data dev, providers (the package's discovered service providers, when it has any) */
    public const string PACKAGE = 'composer_package';
    /** composer.json require/require-dev: subject package name, value constraint, data dev */
    public const string REQUIRE = 'composer_require';
    /** composer.json autoload psr-4: subject namespace prefix, value first directory, data paths, dev */
    public const string AUTOLOAD = 'composer_autoload';
    /** composer.json extra.laravel.dont-discover: subject a package name, or `*` for every package */
    public const string DONT_DISCOVER = 'composer_dont_discover';

    public const string FRAMEWORK = 'laravel/framework';
}
