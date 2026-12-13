<?php

declare(strict_types=1);

namespace QaImpact\Adapter;

use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Exception\InvalidInputException;

final class AdapterRegistry
{
    /** Every adapter this tool ships. */
    public const array NAMES = ['magento', 'laravel'];

    /**
     * @param list<string> $names the `adapters` configuration key
     *
     * @return list<FrameworkAdapter>
     */
    public static function create(array $names): array
    {
        $adapters = [];
        foreach (array_values(array_unique($names)) as $name) {
            $adapters[] = match ($name) {
                'magento' => new MagentoAdapter(),
                'laravel' => new LaravelAdapter(),
                default => throw new InvalidInputException(\sprintf('Unknown adapter "%s"; supported: %s.', $name, implode(', ', self::NAMES))),
            };
        }

        return $adapters;
    }
}
