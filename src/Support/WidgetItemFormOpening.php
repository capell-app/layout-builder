<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\HasMedia;

/**
 * What an item's form was opened on: whether its saves are kept as drafts, and the item as it was stored. A save
 * compares the two, so it never goes public when the form promised a draft, or replaces someone's newer text.
 */
final class WidgetItemFormOpening
{
    /** Set by Publishing Studio, or by any save, without a change to what the form holds. */
    private const array IGNORED_COLUMNS = ['updated_at', 'shadowed_by_workspace_id'];

    /**
     * @param  list<string>  $apartFrom  what the form does not hold, so a change to it stops nothing: `item`, `assets`, `pictures` or a column of the item
     * @return array{drafts: bool, version: string}
     */
    public static function of(Model $item, array $apartFrom = []): array
    {
        return [
            'drafts' => WidgetItemDraftBridge::keepsDraftsOf($item),
            'version' => self::version($item, $apartFrom, lock: false),
        ];
    }

    /**
     * Why the form may not be saved any more, in words for the person, or null when nothing has changed. Call it in the
     * save's transaction: it holds the item's rows until the save is done.
     *
     * @param  array{drafts: bool, version: string}|null  $opened  what {@see of()} returned when the form was opened
     * @param  list<string>  $apartFrom
     */
    public static function refusal(?array $opened, Model $item, array $apartFrom = []): ?string
    {
        $drafts = WidgetItemDraftBridge::keepsDraftsOf($item);

        return match (true) {
            $opened !== null && $opened['drafts'] && ! $drafts => (string) __('capell-layout-builder::message.item_drafts_switched_off'),
            $opened !== null && ! $opened['drafts'] && $drafts => (string) __('capell-layout-builder::message.item_drafts_switched_on'),
            $opened === null || $opened['version'] !== self::version($item, $apartFrom, lock: true) => (string) __('capell-layout-builder::message.item_changed'),
            default => null,
        };
    }

    /** @param  list<string>  $apartFrom */
    private static function version(Model $item, array $apartFrom, bool $lock): string
    {
        $stored = [
            'words' => self::relatedRows($item, 'translations', $lock),
            'item' => in_array('item', $apartFrom, true) ? [] : array_map(
                static fn (array $row): array => Arr::except($row, $apartFrom),
                self::rows($item->newQueryWithoutScopes()->whereKey($item->getKey()), $item, $lock),
            ),
            'assets' => in_array('assets', $apartFrom, true) ? [] : self::relatedRows($item, 'assets', $lock),
            // Making a picture's smaller sizes updates its row later, so only what the form can change is compared.
            'pictures' => $item instanceof HasMedia && ! in_array('pictures', $apartFrom, true)
                ? $item->media()->orderBy('id')->toBase()->get(['uuid', 'collection_name', 'name', 'order_column'])->map(static fn (object $row): array => (array) $row)->all()
                : [],
        ];

        return hash('sha256', serialize($stored));
    }

    /** @return array<array-key, array<array-key, mixed>> */
    private static function relatedRows(Model $item, string $relation, bool $lock): array
    {
        $query = method_exists($item, $relation) ? $item->{$relation}() : null;

        return $query instanceof HasMany || $query instanceof MorphMany
            ? self::rows($query->getQuery()->withoutGlobalScopes(), $query->getRelated(), $lock)
            : [];
    }

    /**
     * @param  Builder<Model>  $query
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function rows(Builder $query, Model $model, bool $lock): array
    {
        return $query
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->reorder($model->getQualifiedKeyName())
            ->toBase()
            ->get()
            ->map(static fn (object $row): array => Arr::except((array) $row, self::IGNORED_COLUMNS))
            ->all();
    }
}
