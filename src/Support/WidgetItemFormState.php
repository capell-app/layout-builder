<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * An open form names the related rows of the item it was opened on: translations and attachments by their ids,
 * pictures by their uuids. This gives those entries the names the same rows have on a copy of the item, so saving
 * the form onto the copy changes the copy's rows instead of adding more.
 */
final class WidgetItemFormState
{
    private const string ROW_PREFIX = 'record-';

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    public static function onCopy(array $state, Model $item, Model $copy): array
    {
        foreach ($state as $name => $rows) {
            if (is_string($name) && is_array($rows) && self::namesRows($rows)) {
                $state[$name] = self::rowsOnCopy($name, $rows, $item, $copy);
            }
        }

        return self::picturesOnCopy($state, $item, $copy);
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    public static function picturesOnCopy(array $state, Model $item, Model $copy): array
    {
        $uuids = self::copiedPictures($item, $copy);

        return $uuids === [] ? $state : self::replaceUuids($state, $uuids);
    }

    /** @param  array<array-key, mixed>  $rows */
    private static function namesRows(array $rows): bool
    {
        return array_any(array_keys($rows), static fn (int|string $key): bool => str_starts_with((string) $key, self::ROW_PREFIX));
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return array<array-key, mixed>
     */
    private static function rowsOnCopy(string $relation, array $rows, Model $item, Model $copy): array
    {
        $copied = self::relatedRows($copy, $relation)->all();
        $names = [];

        foreach (self::relatedRows($item, $relation) as $row) {
            $match = array_find_key($copied, static fn (Model $candidate): bool => self::isCopyOf($candidate, $row));

            if ($match === null) {
                continue;
            }

            $names[self::rowName($row)] = self::rowName($copied[$match]);
            unset($copied[$match]);
        }

        $renamed = [];

        foreach ($rows as $key => $row) {
            $renamed[$names[$key] ?? $key] = $row;
        }

        return $renamed;
    }

    private static function rowName(Model $row): string
    {
        $key = $row->getKey();

        return self::ROW_PREFIX . (is_scalar($key) ? (string) $key : '');
    }

    /** @return Collection<int, Model> */
    private static function relatedRows(Model $item, string $relation): Collection
    {
        $query = method_exists($item, $relation) ? $item->{$relation}() : null;

        if (! $query instanceof HasMany && ! $query instanceof MorphMany) {
            return new Collection;
        }

        return $query
            ->withoutGlobalScopes()
            ->get()
            ->reject(static fn (Model $row): bool => ($row->getAttributes()['deleted_at'] ?? null) !== null)
            ->sortBy(static fn (Model $row): mixed => $row->getKey())
            ->values();
    }

    /** An item has one translation in each language; any other row's copy holds the same values. */
    private static function isCopyOf(Model $candidate, Model $row): bool
    {
        if (array_key_exists('translatable_id', $row->getAttributes())) {
            return $candidate->getAttribute('language_id') === $row->getAttribute('language_id');
        }

        $values = static fn (Model $model): array => Arr::except($model->getAttributes(), [
            $model->getKeyName(), 'uuid', 'related_id', 'workspace_id', 'shadowed_by_workspace_id', 'created_at', 'updated_at',
        ]);

        return $values($candidate) === $values($row);
    }

    /** @return list<Media> */
    private static function pictures(HasMedia $item): array
    {
        return array_values(array_filter(
            $item->media()->orderBy('id')->get()->all(),
            static fn (mixed $picture): bool => $picture instanceof Media,
        ));
    }

    /** @return array<string, string> */
    private static function copiedPictures(Model $item, Model $copy): array
    {
        if (! $item instanceof HasMedia || ! $copy instanceof HasMedia) {
            return [];
        }

        $copies = self::pictures($copy);
        $uuids = [];

        foreach (self::pictures($item) as $picture) {
            $match = array_find_key($copies, static fn (Media $candidate): bool => $candidate->collection_name === $picture->collection_name
                && $candidate->name === $picture->name
                && (int) $candidate->size === (int) $picture->size);

            if ($match !== null) {
                $uuids[(string) $picture->uuid] = (string) $copies[$match]->uuid;
                unset($copies[$match]);
            }
        }

        return $uuids;
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @param  array<string, string>  $uuids
     * @return array<array-key, mixed>
     */
    private static function replaceUuids(array $state, array $uuids): array
    {
        $replaced = [];

        foreach ($state as $key => $value) {
            $replaced[$uuids[$key] ?? $key] = match (true) {
                is_array($value) => self::replaceUuids($value, $uuids),
                is_string($value) => $uuids[$value] ?? $value,
                default => $value,
            };
        }

        return $replaced;
    }
}
