<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Creator;

use Illuminate\Database\Eloquent\Model;

/**
 * Remembers what a demo wrote in a record, so that a later run can tell a record nobody touched from one somebody
 * changed. The mark stands in the record's admin data, which neither visitors nor forms show. A record without a mark
 * counts as changed: nobody can say that it was not.
 */
final class DemoFingerprint
{
    public const string KEY = 'demo_fingerprint';

    /**
     * @param  array<string, mixed>  $content  What the record holds now.
     * @param  string  $key  The name of the mark, for an installer whose records are no samples.
     */
    public static function matches(Model $record, array $content, string $key = self::KEY): bool
    {
        $mark = self::admin($record)[$key] ?? null;

        return is_string($mark) && hash_equals($mark, self::of($content));
    }

    /** Whether the record was ever marked, changed since or not. */
    public static function isMarked(Model $record, string $key = self::KEY): bool
    {
        return array_key_exists($key, self::admin($record));
    }

    /**
     * Marks the record without saving it.
     *
     * @param  array<string, mixed>  $content  What the demo wrote.
     */
    public static function mark(Model $record, array $content, string $key = self::KEY): void
    {
        $record->setAttribute('admin', [...self::admin($record), $key => self::of($content)]);
    }

    /** @param  array<string, mixed>  $content */
    private static function of(array $content): string
    {
        $decoded = json_decode(json_encode($content, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return hash('sha256', json_encode(self::sorted($decoded), JSON_THROW_ON_ERROR));
    }

    /** MySQL stores the keys of a JSON object in an order of its own, so their order says nothing. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }

    /** @return array<array-key, mixed> */
    private static function admin(Model $record): array
    {
        $admin = $record->getAttribute('admin');

        return is_array($admin) ? $admin : [];
    }
}
