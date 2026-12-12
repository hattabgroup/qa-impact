<?php

declare(strict_types=1);

namespace QaImpact\Php;

/**
 * Which files are PHP code: `.php` files, except those an adapter knows to be templates in
 * another language (e.g. Laravel's `.blade.php`).
 */
final readonly class PhpFiles
{
    /** @var list<string> lower-case */
    private array $notPhp;

    /**
     * @param list<string> $notPhpSuffixes file name endings of `.php` files that are not PHP code, e.g. ".blade.php"
     */
    public function __construct(array $notPhpSuffixes = [])
    {
        $this->notPhp = array_values(array_unique(array_map('strtolower', $notPhpSuffixes)));
    }

    public function isPhp(string $path): bool
    {
        $lower = strtolower($path);
        if ('php' !== pathinfo($lower, \PATHINFO_EXTENSION)) {
            return false;
        }
        foreach ($this->notPhp as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return false;
            }
        }

        return true;
    }
}
