<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Closure;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * A list asks its policy about every row. Rows that were read together are asked about together here, so the list runs
 * one query for all of them. A record that was read alone is asked about alone, and nothing outlives the records.
 *
 * Core has the same as `AskedTogether`, which this package can use once it requires that Core.
 */
final class RowsReadTogether
{
    /** @var WeakMap<Model, self>|null */
    private static ?WeakMap $lists = null;

    /** @var array<string, mixed> */
    private array $answers = [];

    /** @param  list<int>  $keys */
    private function __construct(private readonly array $keys) {}

    /**
     * @param  iterable<mixed>  $records  one page of a list, as read from the database
     * @param  Closure(Model): ?int  $keyOf  what is asked about for this row, or null when nothing is
     */
    public static function remember(iterable $records, Closure $keyOf): void
    {
        $keys = [];

        foreach ($records as $record) {
            $key = $record instanceof Model ? $keyOf($record) : null;

            if ($record instanceof Model && $key !== null) {
                $keys[$key] = $key;
                $models[] = $record;
            }
        }

        self::$lists ??= new WeakMap;
        $list = new self(array_values($keys));

        foreach ($models ?? [] as $model) {
            self::$lists[$model] = $list;
        }
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(list<int>): TAnswer  $ask  gets the keys of every row of the list the record is in
     * @return TAnswer
     */
    public static function answer(Model $record, int $key, string $question, Closure $ask): mixed
    {
        $list = self::$lists[$record] ?? null;

        if (! $list instanceof self || ! in_array($key, $list->keys, true)) {
            return $ask([$key]);
        }

        if (! array_key_exists($question, $list->answers)) {
            $list->answers[$question] = $ask($list->keys);
        }

        /** @var TAnswer $answer */
        $answer = $list->answers[$question];

        return $answer;
    }
}
