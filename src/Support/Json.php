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
        return self::render(self::normalise($data), 0) . "\n";
    }

    /**
     * What json_decode(json_encode($value), false) gives, without the encoded copy of the whole
     * document: JsonSerializable and backed enums replaced by their values, objects as stdClass
     * (so {} stays distinct from []), arrays as lists only when json_encode writes them as lists.
     */
    private static function normalise(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::normalise($value->jsonSerialize());
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if (\is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::normalise(...), $value);
            }
            $value = (object) $value;
        }
        if (\is_object($value) && !$value instanceof \UnitEnum) {
            $object = new \stdClass();
            foreach (get_object_vars($value) as $key => $member) {
                $object->{$key} = self::normalise($member);
            }

            return $object;
        }
        if ($value instanceof \UnitEnum || (\is_float($value) && !is_finite($value)) || \is_resource($value)) {
            // json_encode refuses these; keep its error.
            json_encode($value, self::SCALAR_FLAGS);
        }

        return $value;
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
