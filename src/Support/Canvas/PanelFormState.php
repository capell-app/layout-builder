<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Canvas;

use BackedEnum;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The raw state of a panel form between two drawings of the canvas: which of its values cannot be drawn, and what to
 * draw in their place.
 */
final class PanelFormState
{
    /**
     * Puts the last value that could be drawn in the place of each refused one. A refused row that was never drawn is
     * left out.
     *
     * @param  array<array-key, mixed>  $typed
     * @param  array<array-key, mixed>  $good  as {@see self::pack()} returned it
     * @param  list<string>  $refused  dot paths
     * @return array<array-key, mixed>
     */
    public static function withLastGood(array $typed, array $good, array $refused): array
    {
        foreach ($refused as $path) {
            $segments = explode('.', $path);
            $known = $good;

            foreach ($segments as $depth => $segment) {
                if (! is_array($known) || ! array_key_exists($segment, $known)) {
                    Arr::forget($typed, implode('.', array_slice($segments, 0, $depth + 1)));

                    continue 2;
                }

                $known = $known[$segment];
            }

            Arr::set($typed, $path, $known);
        }

        return $typed;
    }

    /**
     * The state in plain values, so that it can be kept in any cache. A file that was just chosen is not kept: it has
     * no address to draw before it is saved.
     *
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    public static function pack(array $state): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            is_array($value) => self::pack($value),
            $value instanceof Arrayable => self::pack($value->toArray()),
            $value instanceof BackedEnum => $value->value,
            is_object($value) => null,
            default => $value,
        }, self::withoutChosenFiles($state));
    }

    /**
     * What a form was read as, with the stored value in the place of each file that was just chosen, or nothing where
     * none is stored. A view expects the path that a save would write, not the file.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function withoutChosenFiles(array $values, mixed $stored = null): array
    {
        $kept = [];

        foreach ($values as $key => $value) {
            $before = is_array($stored) ? ($stored[$key] ?? null) : null;

            if ($value instanceof TemporaryUploadedFile) {
                if ($before !== null) {
                    $kept[$key] = $before;
                }

                continue;
            }

            $kept[$key] = is_array($value) ? self::withoutChosenFiles($value, $before) : $value;
        }

        return array_is_list($values) ? array_values($kept) : $kept;
    }
}
