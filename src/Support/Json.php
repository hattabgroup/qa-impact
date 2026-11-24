<?php

declare(strict_types=1);

namespace QaImpact\Support;

/**
 * Deterministic, review-friendly JSON: objects are pretty-printed with 4-space indentation,
 * while lists that contain only scalars (line ranges, hunks, tags) stay on one line.
 * Output always ends with a newline.
 */
final class Json
{
    private const int SCALAR_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR;

    public static function encode(mixed $data): string
    {
        // Normalise JsonSerializable objects; decoding to stdClass keeps {} distinct from [].
        $normalised = json_decode(json_encode($data, self::SCALAR_FLAGS), false, 512, \JSON_THROW_ON_ERROR);

        return self::render($normalised, 0) . "\n";
    }

    private static function render(mixed $value, int $depth): string
    {
        if ($value instanceof \stdClass) {
            $members = get_object_vars($value);
            if ([] === $members) {
                return '{}';
            }
            $pad = str_repeat('    ', $depth + 1);
            $lines = [];
            foreach ($members as $key => $member) {
                $lines[] = $pad . json_encode((string) $key, self::SCALAR_FLAGS) . ': ' . self::render($member, $depth + 1);
            }

            return "{\n" . implode(",\n", $lines) . "\n" . str_repeat('    ', $depth) . '}';
        }

        if (\is_array($value)) {
            if ([] === $value) {
                return '[]';
            }
            if (self::onlyScalars($value)) {
                return json_encode($value, self::SCALAR_FLAGS);
            }
            $pad = str_repeat('    ', $depth + 1);
            $lines = array_map(static fn(mixed $item): string => $pad . self::render($item, $depth + 1), $value);

            return "[\n" . implode(",\n", $lines) . "\n" . str_repeat('    ', $depth) . ']';
        }

        return json_encode($value, self::SCALAR_FLAGS);
    }

    /**
     * @param array<mixed> $values
     */
    private static function onlyScalars(array $values): bool
    {
        // (array_all() would do, but it needs PHP 8.4.)
        foreach ($values as $item) {
            if (null !== $item && !\is_scalar($item)) {
                return false;
            }
        }

        return true;
    }
}
