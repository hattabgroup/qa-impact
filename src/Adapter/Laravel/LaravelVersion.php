<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel;

use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\SnapshotView;

/**
 * The Laravel version of a project, from the installed laravel/framework in composer.lock, else
 * the highest major its composer.json constraint allows. Decides the framework defaults (D22: 12
 * and 13 fully, 11 works, 10 and older best effort).
 */
final readonly class LaravelVersion
{
    public const string FULL = 'full';
    public const string WORKS = 'works';
    public const string BEST_EFFORT = 'best_effort';
    public const string UNTESTED = 'untested';
    public const string UNKNOWN = 'unknown';

    private function __construct(
        /** e.g. "12.3.0"; null when only the constraint is known */
        public ?string $version,
        public ?int $major,
        /** composer.lock, composer.json, or null when unknown */
        public ?string $source,
    ) {}

    public static function of(SnapshotView $view): self
    {
        return self::fromFacts($view->configFacts([ComposerFacts::PACKAGE, ComposerFacts::REQUIRE]));
    }

    /**
     * @param list<array{path: string, fact: ConfigFact}> $facts
     */
    public static function fromFacts(array $facts): self
    {
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            if (ComposerFacts::PACKAGE === $fact->type && ComposerFacts::FRAMEWORK === $fact->subject && 1 === preg_match('/^v?((\d+)\.\d+(?:\.\d+)?)/', $fact->value, $m)) {
                return new self($m[1], (int) $m[2], $path);
            }
        }
        foreach ($facts as ['path' => $path, 'fact' => $fact]) {
            if (ComposerFacts::REQUIRE === $fact->type && ComposerFacts::FRAMEWORK === $fact->subject) {
                // The majors of "^11.31|^12.0" are 11 and 12: numbers not after a dot.
                preg_match_all('/(?<![\d.])(\d+)/', $fact->value, $m);
                $majors = array_map('intval', $m[1]);

                return [] === $majors ? new self(null, null, null) : new self(null, max($majors), $path);
            }
        }

        return new self(null, null, null);
    }

    /** How well the adapter supports this version (D22). */
    public function support(): string
    {
        return match (true) {
            null === $this->major => self::UNKNOWN,
            $this->major > 13 => self::UNTESTED,
            $this->major >= 12 => self::FULL,
            11 === $this->major => self::WORKS,
            default => self::BEST_EFFORT,
        };
    }
}
