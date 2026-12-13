<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Data;

/**
 * The middleware Laravel 11+ applies when bootstrap/app.php changes nothing, from
 * Illuminate\Foundation\Configuration\Middleware (getGlobalMiddleware(), getMiddlewareGroups(),
 * defaultAliases()) on the 11.x, 12.x and 13.x branches. Conditional entries (TrustHosts,
 * auth.session, Sanctum's stateful API, the API limiter) come from the calls that turn them on.
 *
 * Laravel 10 and before have no defaults here: the application's HTTP Kernel lists everything.
 */
final class FrameworkDefaults
{
    public const int OLDEST = 11;
    public const int NEWEST = 13;

    /**
     * @return list<string>
     */
    public static function global(int $major): array
    {
        return [
            ...$major >= 12 ? ['Illuminate\Http\Middleware\ValidatePathEncoding'] : [],
            'Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks',
            'Illuminate\Http\Middleware\TrustProxies',
            'Illuminate\Http\Middleware\HandleCors',
            'Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance',
            'Illuminate\Http\Middleware\ValidatePostSize',
            'Illuminate\Foundation\Http\Middleware\TrimStrings',
            'Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function groups(int $major): array
    {
        return [
            'web' => [
                'Illuminate\Cookie\Middleware\EncryptCookies',
                'Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse',
                'Illuminate\Session\Middleware\StartSession',
                'Illuminate\View\Middleware\ShareErrorsFromSession',
                $major >= 13 ? 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery' : 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
                'Illuminate\Routing\Middleware\SubstituteBindings',
            ],
            'api' => [
                'Illuminate\Routing\Middleware\SubstituteBindings',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function aliases(): array
    {
        return [
            'auth' => 'Illuminate\Auth\Middleware\Authenticate',
            'auth.basic' => 'Illuminate\Auth\Middleware\AuthenticateWithBasicAuth',
            'auth.session' => 'Illuminate\Session\Middleware\AuthenticateSession',
            'cache.headers' => 'Illuminate\Http\Middleware\SetCacheHeaders',
            'can' => 'Illuminate\Auth\Middleware\Authorize',
            'guest' => 'Illuminate\Auth\Middleware\RedirectIfAuthenticated',
            'password.confirm' => 'Illuminate\Auth\Middleware\RequirePassword',
            'precognitive' => 'Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests',
            'signed' => 'Illuminate\Routing\Middleware\ValidateSignature',
            'throttle' => 'Illuminate\Routing\Middleware\ThrottleRequests',
            'verified' => 'Illuminate\Auth\Middleware\EnsureEmailIsVerified',
        ];
    }

    /** The defaults to use for a version: 11–13 as is, anything else the nearest. */
    public static function major(?int $major): int
    {
        return null === $major ? 12 : max(self::OLDEST, min(self::NEWEST, $major));
    }
}
