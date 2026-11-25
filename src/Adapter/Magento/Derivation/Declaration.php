<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Derivation;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * A raw declaration placed in merge order: the module that declares it, that module's load order
 * (-1 for app/etc), and the file it came from.
 */
final readonly class Declaration
{
    public function __construct(
        public ConfigFact $fact,
        public string $path,
        public string $module,
        public int $order,
    ) {}

    /**
     * Collects facts of one file type from enabled modules, in merge order: module order, then file, then line.
     *
     * @param list<array{path: string, fact: ConfigFact}> $facts
     *
     * @return list<self>
     */
    public static function inMergeOrder(array $facts, ModuleMap $modules, string $fileName, bool $areaScoped = true): array
    {
        $declarations = [];
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            $file = $modules->configFile($path, $fileName, $areaScoped);
            if (null !== $file) {
                $declarations[] = new self($fact, $path, $file['module'], $file['order']);
            }
        }
        usort($declarations, static fn(self $a, self $b): int => [$a->order, $a->path, $a->fact->line] <=> [$b->order, $b->path, $b->fact->line]);

        return $declarations;
    }

    /**
     * The effective declarations per area: global ones first, then the area's own, later ones
     * overriding earlier ones with the same key. `$merge` combines a previous value with a declaration.
     *
     * @template T
     *
     * @param list<self>                      $declarations in merge order
     * @param callable(self): ?string         $key          null to ignore the declaration
     * @param callable(T|null, self): T        $merge
     * @param list<string>                     $areas
     *
     * @return array<string, array<string, T>> area → key → merged value
     */
    public static function effectivePerArea(array $declarations, callable $key, callable $merge, array $areas): array
    {
        $byArea = [];
        foreach ($declarations as $declaration) {
            $byArea[$declaration->fact->area][] = $declaration;
        }

        $apply = static function (array $values, array $declarations) use ($key, $merge): array {
            foreach ($declarations as $declaration) {
                $k = $key($declaration);
                if (null !== $k) {
                    $values[$k] = $merge($values[$k] ?? null, $declaration);
                }
            }

            return $values;
        };

        $global = $apply([], $byArea['global'] ?? []);
        $effective = [];
        foreach ($areas as $area) {
            $effective[$area] = 'global' === $area ? $global : $apply($global, $byArea[$area] ?? []);
        }

        return $effective;
    }
}
