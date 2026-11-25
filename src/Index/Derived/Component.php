<?php

declare(strict_types=1);

namespace QaImpact\Index\Derived;

/**
 * A unit of code an adapter discovered (a Magento module, theme, library or language pack) and
 * the directory it owns.
 */
final readonly class Component implements \JsonSerializable
{
    public const string ENABLED = 'enabled';
    public const string DISABLED = 'disabled';
    /** Registered but absent from the module list; Magento enables it on the next setup:upgrade. */
    public const string UNLISTED = 'unlisted';
    /** Listed in the module list but no registration was found (e.g. vendor/ not indexed). */
    public const string MISSING = 'missing';
    /** Themes, libraries, language packs: registered, no enabled flag. */
    public const string REGISTERED = 'registered';

    public function __construct(
        public string $name,
        /** module, theme, library, language, setup */
        public string $type,
        /** Repository-relative directory, '' when not found */
        public string $root,
        public string $status,
        /** Load order of modules; -1 for other components */
        public int $sequence,
        /** registration.php, '' when not found */
        public string $path,
        public int $line,
    ) {}

    public function isActive(): bool
    {
        return self::ENABLED === $this->status || self::UNLISTED === $this->status || self::REGISTERED === $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'status' => $this->status,
            'sequence' => $this->sequence,
            'root' => $this->root,
            'registration' => '' === $this->path ? null : $this->path . ':' . $this->line,
        ];
    }
}
