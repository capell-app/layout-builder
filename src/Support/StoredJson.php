<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

/**
 * Compares arrays that went through a JSON column. MySQL sorts the keys of a JSON object, so `===` finds a difference
 * between what was saved and what comes back. The order of a list is kept by every database, and counts.
 */
final class StoredJson
{
    public static function same(mixed $one, mixed $other): bool
    {
        return self::sorted($one) === self::sorted($other);
    }

    /** The value with the keys of every object in it in one fixed order. */
    public static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
