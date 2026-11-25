<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento;

/**
 * Magento application areas. Configuration in `etc/<file>` is global (the base of every area);
 * `etc/<area>/<file>` is merged on top of it for that area only.
 */
final class Area
{
    /** In every area (PHP code, configuration nothing overrides). */
    public const string ALL = '*';

    public const string GLOBAL = 'global';

    public const array AREAS = ['global', 'frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'];

    /**
     * The area of a configuration file, judged from its path alone: "…/etc/di.xml" is global,
     * "…/etc/frontend/di.xml" is frontend. Null when the path is not that file.
     */
    public static function ofConfigFile(string $path, string $fileName, bool $areaScoped = true): ?string
    {
        if ($path === 'etc/' . $fileName || str_ends_with($path, '/etc/' . $fileName)) {
            return self::GLOBAL;
        }
        if ($areaScoped && 1 === preg_match('#(?:^|/)etc/([a-z_]+)/' . preg_quote($fileName, '#') . '$#', $path, $m) && self::GLOBAL !== $m[1] && \in_array($m[1], self::AREAS, true)) {
            return $m[1];
        }

        return null;
    }
}
