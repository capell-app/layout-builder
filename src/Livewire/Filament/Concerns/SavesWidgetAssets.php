<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Bridges\PublishingStudio\WidgetItemDraftBridge;
use Capell\LayoutBuilder\Data\WidgetAssetSlotData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Assets\AssetVisibility;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Writes the editor's items to the database.
 *
 * One rule decides what a save may delete: a row the person was shown and took off on purpose. Those are noted here as
 * they happen. A row that is only absent from the state (hidden from this person, or lost on the way) is always kept.
 */
trait SavesWidgetAssets
{
    use PutsLeftoverItemsAside;

    /**
     * What was taken off since the last save, by row id: true for the item itself, false when its widget or area went.
     *
     * @var array<int, bool>
     */
    #[Locked]
    public array $removedAssetRows = [];

    protected int $refusedAssetCount = 0;

    protected bool $leftOutItemChanges = false;

    /** @param array<array-key, mixed> $assets */
    protected function noteRemovedAssets(array $assets, bool $itemItself): void
    {
        foreach ($assets as $asset) {
            $id = is_array($asset) ? ($asset['id'] ?? null) : null;

            if (is_numeric($id)) {
                $this->removedAssetRows[(int) $id] = $itemItself || ($this->removedAssetRows[(int) $id] ?? false);
            }
        }
    }

    protected function noteRemovedContainer(string $containerKey): void
    {
        foreach (is_array($this->assets[$containerKey] ?? null) ? $this->assets[$containerKey] : [] as $widgetAssets) {
            $this->noteRemovedAssets(is_array($widgetAssets) ? $widgetAssets : [], itemItself: false);
        }
    }

    protected function persistWidgetAssets(): void
    {
        if (WidgetItemDraftBridge::savesLivePageToWorkspace($this->page instanceof Model ? $this->page : null)) {
            $this->leftOutItemChanges = $this->itemsWereChanged();

            return;
        }

        $slots = $this->widgetAssetSlots();
        $rows = $this->savedRowsIn($slots);

        $this->deleteRemovedWidgetAssets($slots, $rows);
        $this->giveSlotsTheirOwnItems($slots, $rows);

        $keepers = $this->keepersOf($slots, $rows);
        $stored = $rows->map(fn (WidgetAsset $row): array => ['order' => (int) $row->order, 'meta' => $row->meta ?? []]);
        $this->clearTheWay($slots, $rows, $keepers);

        foreach ($slots as $slotIndex => $slot) {
            $this->saveSlot($slotIndex, $slot, $rows, $keepers, $stored->all());
        }

        $this->putLeftoverItemsAside($slots);
    }

    protected function notifyRefusedAssets(): void
    {
        if ($this->leftOutItemChanges) {
            $this->leftOutItemChanges = false;
            Notification::make('item-changes-not-in-workspace')
                ->title(__('capell-layout-builder::message.item_changes_not_in_workspace'))
                ->body(__('capell-layout-builder::message.item_changes_not_in_workspace_body'))
                ->warning()
                ->persistent()
                ->send();
        }

        if ($this->refusedAssetCount === 0) {
            return;
        }

        Notification::make('assets-not-added')
            ->title(trans_choice('capell-layout-builder::message.assets_not_added', $this->refusedAssetCount))
            ->warning()
            ->send();

        $this->refusedAssetCount = 0;
    }

    /** After a save the state describes what is stored, so nothing about the way there may be used again. */
    protected function forgetAssetHistory(): void
    {
        $this->removedAssetRows = [];

        $containers = $this->containers ?? [];
        $editorAssets = $this->assets;

        foreach ($containers as $containerKey => $container) {
            $widgets = $this->containerWidgets((string) $containerKey);
            $containerAssets = is_array($editorAssets[$containerKey] ?? null) ? $editorAssets[$containerKey] : [];

            foreach ($widgets as $widgetIndex => $widget) {
                if (is_array($widget)) {
                    unset($widget['old_container']);
                    $widgets[$widgetIndex] = $widget;
                }

                $containerAssets[$widgetIndex] = array_map(
                    static fn (array $asset): array => array_diff_key($asset, ['old_container' => true]),
                    $this->slotAssets((string) $containerKey, (int) $widgetIndex),
                );
            }

            $containers[$containerKey] = [...(is_array($container) ? $container : []), 'widgets' => $widgets];
            $editorAssets[$containerKey] = $containerAssets;
        }

        /** @var array<string, array<string, mixed>> $containers */
        $containers = LayoutWidgetData::withOrigins($containers);
        $this->containers = $containers;

        $this->assets = $editorAssets;
    }

    /**
     * The only place a save deletes items.
     *
     * @param  list<WidgetAssetSlotData>|null  $slots
     * @param  Collection<int, WidgetAsset>|null  $rowsInUse
     */
    protected function deleteRemovedWidgetAssets(?array $slots = null, ?Collection $rowsInUse = null): void
    {
        $slots ??= $this->widgetAssetSlots();
        $rowsInUse ??= $this->savedRowsIn($slots);
        // Items that only lost their widget are kept, for when it comes back.
        $removed = array_diff(array_keys(array_filter($this->removedAssetRows)), $rowsInUse->modelKeys());

        if ($removed === []) {
            return;
        }

        foreach ($this->pageOrSharedRows($removed)->with(['asset', 'widget'])->get() as $row) {
            $widget = $row->widget;

            if (! $widget instanceof Widget || ! $this->canSeeAsset($row) || $row->workspace_id !== $this->getCurrentWidgetAssetWorkspaceId($widget)) {
                continue;
            }

            if ($row->pageable_id === null) {
                $this->assertCanChangeSharedWidget($widget);
            }

            $row->delete();
        }
    }

    protected function canSeeAsset(WidgetAsset $row): bool
    {
        return $row->asset instanceof Model && AssetVisibility::allows($row->asset);
    }

    /**
     * Ids travel through the editor's state, so they only ever reach this page's own rows and shared ones.
     *
     * @param  array<array-key, int>  $ids
     * @return EloquentBuilder<WidgetAsset>
     */
    protected function pageOrSharedRows(array $ids): EloquentBuilder
    {
        return WidgetAsset::query()->whereKey($ids)->where(function (EloquentBuilder $query): void {
            $query->whereNull(['pageable_id', 'pageable_type']);

            if ($this->inPageContext()) {
                $query->orWhere(fn (EloquentBuilder $query): EloquentBuilder => $query
                    ->where('pageable_type', $this->pageContext()->getMorphClass())
                    ->where('pageable_id', $this->pageContext()->getKey()));
            }
        });
    }

    /** @return list<WidgetAssetSlotData> */
    protected function widgetAssetSlots(): array
    {
        $slots = [];

        foreach (array_keys($this->containers ?? []) as $containerKey) {
            $containerKey = (string) $containerKey;

            foreach ($this->containerWidgets($containerKey) as $widgetIndex => $placement) {
                $placement = LayoutWidgetData::normalize($placement);

                if (LayoutWidgetData::key($placement) === null) {
                    continue;
                }

                $widget = $this->getContainerWidget($containerKey, (int) $widgetIndex);

                if ($widget->isMissingPlaceholder()) {
                    continue;
                }

                $renamedFrom = $placement['old_container'] ?? null;
                $slots[] = new WidgetAssetSlotData(
                    containerKey: $containerKey,
                    widgetIndex: (int) $widgetIndex,
                    widget: $widget,
                    occurrence: LayoutWidgetData::occurrence($placement),
                    storedContainerKey: is_string($renamedFrom) && $renamedFrom !== '' ? $renamedFrom : $containerKey,
                    ownItems: $this->slotAssets($containerKey, (int) $widgetIndex) !== [] && $this->hasPageAssets($containerKey, (int) $widgetIndex),
                    shownIds: $this->rowIds($this->slotAssets($containerKey, (int) $widgetIndex)),
                    hiddenIds: LayoutWidgetData::hiddenAssetIds($placement),
                );
            }
        }

        return $slots;
    }

    /** @return array<array-key, array<array-key, mixed>> */
    protected function slotAssets(string $containerKey, int $widgetIndex): array
    {
        $containerAssets = $this->assets[$containerKey] ?? null;
        $assets = is_array($containerAssets) ? ($containerAssets[$widgetIndex] ?? null) : null;

        return array_filter(is_array($assets) ? $assets : [], is_array(...));
    }

    /** Whether the person added, took off or changed an item, apart from what they did to the widgets. */
    private function itemsWereChanged(): bool
    {
        $items = static function (array $assets): array {
            $items = [];

            foreach (Arr::flatten($assets, 1) as $widgetAssets) {
                foreach (is_array($widgetAssets) ? $widgetAssets : [] as $asset) {
                    $items[] = is_array($asset) ? [$asset['id'] ?? null, $asset['order'] ?? null, $asset['meta'] ?? []] : null;
                }
            }

            return $items;
        };
        $before = $items($this->savedBaselineState()->assets);

        return in_array(true, $this->removedAssetRows, true)
            || array_any($items($this->assets), static fn (?array $item): bool => $item !== null && ($item[0] === null || ! in_array($item, $before, false)));
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $assets
     * @return list<int>
     */
    private function rowIds(array $assets): array
    {
        return array_values(array_map(intval(...), array_filter(array_column($assets, 'id'), is_numeric(...))));
    }

    /**
     * @param  list<WidgetAssetSlotData>  $slots
     * @return Collection<int, WidgetAsset>
     */
    private function savedRowsIn(array $slots): Collection
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn (WidgetAssetSlotData $slot): array => $slot->ids(), $slots))));

        return $ids === [] ? new Collection : $this->pageOrSharedRows($ids)->get()->keyBy(fn (WidgetAsset $row): int => $row->id);
    }

    /**
     * @param  Collection<int, WidgetAsset>  $rows
     * @return list<WidgetAsset>
     */
    private function rowsOf(WidgetAssetSlotData $slot, Collection $rows): array
    {
        return array_values(array_filter(
            array_map(fn (int $id): ?WidgetAsset => $rows->get($id), $slot->ids()),
            fn (?WidgetAsset $row): bool => $row instanceof WidgetAsset && $this->rowBelongsTo($row, $slot),
        ));
    }

    private function rowBelongsTo(WidgetAsset $row, WidgetAssetSlotData $slot): bool
    {
        return (int) $row->widget_id === $slot->widget->id
            && in_array($row->workspace_id, $this->getReadableWidgetAssetWorkspaceIds($slot->widget), true);
    }

    /**
     * Shared items belong to a widget's position, which every page has in common. When a widget lands on another position
     * its items may only be taken there if nobody else shows them at the old one; otherwise this page gets its own copies.
     *
     * @param  list<WidgetAssetSlotData>  $slots
     * @param  Collection<int, WidgetAsset>  $rows
     */
    private function giveSlotsTheirOwnItems(array $slots, Collection $rows): void
    {
        if (! $this->inPageContext()) {
            return;
        }

        foreach ($slots as $slot) {
            if ($slot->ownItems) {
                continue;
            }

            $needsOwnItems = array_any(
                $this->rowsOf($slot, $rows),
                fn (WidgetAsset $row): bool => $row->pageable_id === null
                    && (int) $row->occurrence !== $slot->occurrence
                    && ! $this->sharedRowMayMove($row, $slot, $slots, $rows),
            );

            if ($needsOwnItems) {
                $slot->ownItems = true;
                $this->updatePageAssets($slot->containerKey, $slot->widgetIndex, true);
            }
        }
    }

    /**
     * @param  list<WidgetAssetSlotData>  $slots
     * @param  Collection<int, WidgetAsset>  $rows
     */
    private function sharedRowMayMove(WidgetAsset $row, WidgetAssetSlotData $slot, array $slots, Collection $rows): bool
    {
        $id = $row->id;
        $holders = array_values(array_filter($slots, fn (WidgetAssetSlotData $candidate): bool => in_array($id, $candidate->ids(), true)));

        if (($holders[0] ?? null) !== $slot || ! $this->sharedRowsMayFollow($slot->widget)) {
            return false;
        }

        if ($this->positionIsShown($slots, $rows, $slot->widget, (int) $row->occurrence)) {
            return false;
        }

        $staying = $rows->filter(fn (WidgetAsset $candidate): bool => array_any(
            $slots,
            fn (WidgetAssetSlotData $holder): bool => $holder->occurrence !== (int) $candidate->occurrence && in_array($candidate->id, $holder->ids(), true),
        ))->modelKeys();

        return ! WidgetAsset::query()
            ->where('widget_id', $slot->widget->getKey())
            ->where('workspace_id', $row->workspace_id)
            ->where('occurrence', $slot->occurrence)
            ->whereNull(['pageable_id', 'pageable_type'])
            ->whereKeyNot($staying)
            ->exists();
    }

    /** Whether this person's layout is the only one that shows the widget, and they may change what it shares. */
    private function sharedRowsMayFollow(Widget $widget): bool
    {
        $otherLayouts = Layout::query()->withoutGlobalScopes()->whereKeyNot($this->layout->getKey());
        $usage = Widget::query()->withoutGlobalScopes()->whereKey($widget->getKey())->withLayoutsCount($otherLayouts)->first()?->getAttribute('layouts_count');

        return is_numeric($usage) && (int) $usage === 0 && SharedWidgetAccess::canChange(Filament::auth()->user(), $widget);
    }

    /**
     * Whether the layout still shows the shared items of this position: some widget sits there that did not come from another one.
     *
     * @param  list<WidgetAssetSlotData>  $slots
     * @param  Collection<int, WidgetAsset>  $rows
     */
    private function positionIsShown(array $slots, Collection $rows, Widget $widget, int $occurrence): bool
    {
        return array_any($slots, function (WidgetAssetSlotData $slot) use ($rows, $widget, $occurrence): bool {
            if ($slot->occurrence !== $occurrence || $slot->widget->id !== $widget->id) {
                return false;
            }

            $shared = array_filter($this->rowsOf($slot, $rows), fn (WidgetAsset $row): bool => $row->pageable_id === null);

            if ($shared === []) {
                return ! $this->tookOverPosition($slot);
            }

            return array_any($shared, fn (WidgetAsset $row): bool => (int) $row->occurrence === $occurrence);
        });
    }

    /**
     * A repeated widget or area names the same rows as the one it was repeated from. The row stays with the widget at its
     * stored position, or else with the first one that names it; the others get copies.
     *
     * @param  list<WidgetAssetSlotData>  $slots
     * @param  Collection<int, WidgetAsset>  $rows
     * @return array<int, list<int>> slot indexes that keep each row
     */
    private function keepersOf(array $slots, Collection $rows): array
    {
        $keepers = [];

        foreach ($rows as $id => $row) {
            $holders = array_filter($slots, fn (WidgetAssetSlotData $slot): bool => in_array($id, $slot->ids(), true)
                && $this->rowBelongsTo($row, $slot)
                && $row->workspace_id === $this->getCurrentWidgetAssetWorkspaceId($slot->widget)
                && ($row->pageable_id !== null || ! $slot->ownItems));
            $inPlace = array_filter($holders, fn (WidgetAssetSlotData $slot): bool => $slot->occurrence === (int) $row->occurrence
                && ($row->pageable_id === null || $slot->storedContainerKey === $row->container));

            // Areas at the same position show one shared row together; a page's own row has one place.
            $keepers[$id] = $row->pageable_id === null && $inPlace !== []
                ? array_keys($inPlace)
                : array_slice(array_keys($inPlace !== [] ? $inPlace : $holders), 0, 1);
        }

        return $keepers;
    }

    /**
     * Two widgets that swap places can hold the same item, which may be stored only once per position. Rows about to move
     * step aside first, and so does a forgotten row in the way of one.
     *
     * @param  list<WidgetAssetSlotData>  $slots
     * @param  Collection<int, WidgetAsset>  $rows
     * @param  array<int, list<int>>  $keepers
     */
    private function clearTheWay(array $slots, Collection $rows, array $keepers): void
    {
        foreach ($rows as $id => $row) {
            $slot = $slots[$keepers[$id][0] ?? -1] ?? null;

            if ($row->pageable_id === null || $slot === null || ($row->container === $slot->containerKey && (int) $row->occurrence === $slot->occurrence)) {
                continue;
            }

            $forgotten = $this->rowAt($slot, $row->asset_type, $row->asset_id, onPage: true);

            foreach (array_filter([$row, $forgotten instanceof WidgetAsset && ! $rows->has($forgotten->id) ? $forgotten : null]) as $inTheWay) {
                $this->putAside($inTheWay);
            }
        }
    }

    /**
     * @param  Collection<int, WidgetAsset>  $rows
     * @param  array<int, list<int>>  $keepers
     * @param  array<int, array{order: int, meta: array<array-key, mixed>}>  $stored
     */
    private function saveSlot(int $slotIndex, WidgetAssetSlotData $slot, Collection $rows, array $keepers, array $stored): void
    {
        $assets = $this->slotAssets($slot->containerKey, $slot->widgetIndex);

        foreach ($assets as $assetIndex => $asset) {
            $id = is_numeric($asset['id'] ?? null) ? (int) $asset['id'] : 0;
            $order = is_numeric($asset['order'] ?? null) ? max(0, (int) $asset['order']) : 0;
            $meta = is_array($asset['meta'] ?? null) ? $asset['meta'] : [];
            $row = $rows->get($id);

            if ($row instanceof WidgetAsset && ! $this->rowBelongsTo($row, $slot)) {
                $row = null;
            }

            if (! $row instanceof WidgetAsset) {
                $row = $this->addRow($slot, $asset, $order, $meta);
            } elseif (! in_array($slotIndex, $keepers[$id] ?? [], true)) {
                $row = $this->copyRow($row, $slot, $slot->ownItems, $order, $meta);
            } elseif ($row->pageable_id !== null || (int) $row->occurrence !== $slot->occurrence || $stored[$id] !== ['order' => $order, 'meta' => $meta]) {
                // Two areas can show one shared row, so only the one it was changed in writes it.
                $this->placeRow($row, $slot, $slot->ownItems, $order, $meta);
            }

            if (! $row instanceof WidgetAsset) {
                $this->refusedAssetCount++;
                unset($assets[$assetIndex]);

                continue;
            }

            $assets[$assetIndex] = [...$asset, 'id' => $row->id, 'occurrence' => $slot->occurrence];

            if ($slot->ownItems) {
                $assets[$assetIndex]['container'] = $slot->containerKey;
            }
        }

        $editorAssets = $this->assets;
        $editorAssets[$slot->containerKey] = array_replace(is_array($editorAssets[$slot->containerKey] ?? null) ? $editorAssets[$slot->containerKey] : [], [$slot->widgetIndex => array_values($assets)]);
        $this->assets = $editorAssets;

        $hiddenIds = [];

        // Items this person may not see go wherever their widget goes, unchanged.
        foreach ($slot->hiddenIds as $id) {
            $row = $rows->get($id);

            if (! $row instanceof WidgetAsset || ! $this->rowBelongsTo($row, $slot)) {
                continue;
            }

            $onPage = $slot->ownItems || $row->pageable_id !== null;

            if (in_array($slotIndex, $keepers[$id] ?? [], true)) {
                $this->placeRow($row, $slot, $onPage, $stored[$id]['order'], $stored[$id]['meta']);
            } else {
                $row = $this->copyRow($row, $slot, $onPage, $stored[$id]['order'], $stored[$id]['meta']);
            }

            $hiddenIds[] = $row->id;
        }

        $this->rememberHiddenAssets($slot->containerKey, $slot->widgetIndex, $hiddenIds, replace: true);
    }

    /** @param array<array-key, mixed> $meta */
    private function placeRow(WidgetAsset $row, WidgetAssetSlotData $slot, bool $onPage, int $order, array $meta): void
    {
        $row->order = max(0, $order);
        $row->occurrence = max(0, $slot->occurrence);

        // A row saved without meta comes back as an empty array, which is not an edit.
        if ($row->meta !== null || $meta !== []) {
            $row->meta = $meta;
        }

        $row->forceFill($this->ownershipFor($slot, $onPage));

        if ($row->isDirty() && ($row->pageable_id === null || ($row->exists && $row->getOriginal('pageable_id') === null))) {
            $this->assertCanChangeSharedWidget($slot->widget);
        }

        $row->save();
    }

    /** @param array<array-key, mixed> $meta */
    private function copyRow(WidgetAsset $source, WidgetAssetSlotData $slot, bool $onPage, int $order, array $meta): WidgetAsset
    {
        $there = $this->rowAt($slot, $source->asset_type, $source->asset_id, $onPage);

        if ($there instanceof WidgetAsset) {
            $this->placeRow($there, $slot, $onPage, $order, $meta);

            return $there;
        }

        if (! $onPage) {
            $this->assertCanChangeSharedWidget($slot->widget);
        }

        $copy = $source->replicate()->unsetRelations();
        $copy->forceFill([
            ...$this->ownershipFor($slot, $onPage),
            'workspace_id' => $this->getCurrentWidgetAssetWorkspaceId($slot->widget),
            'occurrence' => $slot->occurrence,
            'order' => $order,
            'meta' => $meta === [] ? $source->meta : $meta,
        ]);

        // One transaction, so a failed media copy never leaves a row that a retry would duplicate.
        DB::transaction(static function () use ($copy, $source): void {
            $copy->save();

            foreach ($source->media()->get() as $media) {
                /** @var Media $media */
                $media->copy($copy, $media->collection_name, $media->disk);
            }
        });

        return $copy;
    }

    /**
     * A new item is checked against what may be placed here at the moment it is stored, whichever way it got into the state.
     *
     * @param  array<array-key, mixed>  $asset
     * @param  array<array-key, mixed>  $meta
     */
    private function addRow(WidgetAssetSlotData $slot, array $asset, int $order, array $meta): ?WidgetAsset
    {
        $type = $this->normalizeAssetType($asset['asset_type'] ?? null);
        $assetId = $this->getValidatedAssetIds($slot->widget, $type, [$asset['asset_id'] ?? null])[0] ?? null;

        if ($assetId === null) {
            return null;
        }

        return $this->createWidgetAsset($slot, $type, $assetId, $order, $meta);
    }

    /** @param array<array-key, mixed> $meta */
    private function createWidgetAsset(WidgetAssetSlotData $slot, string $type, mixed $assetId, int $order, array $meta): WidgetAsset
    {
        $row = $this->rowAt($slot, $type, $assetId, $slot->ownItems) ?? (new WidgetAsset)->forceFill([
            'widget_id' => $slot->widget->getKey(),
            'workspace_id' => $this->getCurrentWidgetAssetWorkspaceId($slot->widget),
            'asset_type' => $type,
            'asset_id' => $assetId,
            'meta' => $meta,
        ]);

        $this->placeRow($row, $slot, $slot->ownItems, $order, $meta);

        return $row;
    }

    private function rowAt(WidgetAssetSlotData $slot, string $type, mixed $assetId, bool $onPage): ?WidgetAsset
    {
        $query = WidgetAsset::query()->where([
            'widget_id' => $slot->widget->getKey(),
            'workspace_id' => $this->getCurrentWidgetAssetWorkspaceId($slot->widget),
            'asset_type' => $type,
            'asset_id' => $assetId,
            'occurrence' => $slot->occurrence,
        ]);

        foreach ($this->ownershipFor($slot, $onPage) as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query->first();
    }

    /** @return array{container: string|null, pageable_id: mixed, pageable_type: string|null} */
    private function ownershipFor(WidgetAssetSlotData $slot, bool $onPage): array
    {
        return $onPage
            ? ['container' => $slot->containerKey, 'pageable_id' => $this->pageContext()->getKey(), 'pageable_type' => $this->pageContext()->getMorphClass()]
            : ['container' => null, 'pageable_id' => null, 'pageable_type' => null];
    }

    /** @param list<int> $ids */
    private function rememberHiddenAssets(string $containerKey, int $widgetIndex, array $ids, bool $replace = false): void
    {
        $placement = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);
        $before = LayoutWidgetData::hiddenAssetIds($placement);
        $after = array_values(array_unique($replace ? $ids : [...$before, ...$ids]));

        if ($after === $before) {
            return;
        }

        $containers = $this->containers ?? [];
        $container = is_array($containers[$containerKey] ?? null) ? $containers[$containerKey] : [];
        $widgets = is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
        $widgets[$widgetIndex] = LayoutWidgetData::withHiddenAssetIds($placement, $after);
        $container['widgets'] = $widgets;
        $containers[$containerKey] = $container;
        $this->containers = $containers;
    }
}
