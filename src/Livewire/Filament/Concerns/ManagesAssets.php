<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use BackedEnum;
use Capell\ContentSections\Models\Section;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\Assets\AssetVisibility;
use Capell\LayoutBuilder\Support\Assets\PlaceableAssets;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentAccess;
use Capell\LayoutBuilder\Support\LayoutReviewGuard;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\SharedWidgetAccess;
use Exception;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use RuntimeException;

trait ManagesAssets
{
    public function assertCanChangeSharedWidget(Widget $widget): void
    {
        $actor = Filament::auth()->user();

        LayoutReviewGuard::refuseUnreviewedWidgetChange($actor, $widget);
        throw_unless(SharedWidgetAccess::canChange($actor, $widget), AuthorizationException::class);
    }

    public function reorderAssets(string $containerKey, int $widgetIndex, int $index, int $newIndex): void
    {
        $this->assertCanUpdateLayout();

        $assets = $this->assets[$containerKey][$widgetIndex];

        $widgetAsset = $this->getWidgetAsset($containerKey, $widgetIndex, $index);

        throw_if($widgetAsset === null || $widgetAsset === [], Exception::class, sprintf('Asset %d not found for container: %s widget: %d', $index, $containerKey, $widgetIndex));

        unset($assets[$index]);

        $assets = array_values($assets);

        array_splice($assets, $newIndex, 0, [$widgetAsset]);

        $order = 1;
        $assets = array_map(
            function (array $asset) use (&$order): array {
                $asset['order'] = $order;
                $order++;

                return $asset;
            },
            $assets,
        );

        $this->assets[$containerKey][$widgetIndex] = $assets;

        $this->layoutUpdated();
    }

    public function moveAssetUp(string $containerKey, int $widgetIndex, int $assetIndex): void
    {
        if (! $this->canMoveAssetUp($containerKey, $widgetIndex, $assetIndex)) {
            return;
        }

        $this->reorderAssets($containerKey, $widgetIndex, $assetIndex, $assetIndex - 1);
    }

    public function moveAssetDown(string $containerKey, int $widgetIndex, int $assetIndex): void
    {
        if (! $this->canMoveAssetDown($containerKey, $widgetIndex, $assetIndex)) {
            return;
        }

        $this->reorderAssets($containerKey, $widgetIndex, $assetIndex, $assetIndex + 1);
    }

    public function canMoveAssetUp(string $containerKey, int $widgetIndex, int $assetIndex): bool
    {
        return $assetIndex > 0 && isset($this->assets[$containerKey][$widgetIndex][$assetIndex]);
    }

    public function canMoveAssetDown(string $containerKey, int $widgetIndex, int $assetIndex): bool
    {
        return isset($this->assets[$containerKey][$widgetIndex][$assetIndex + 1]);
    }

    public function hasPageAssets(string $containerKey, int $widgetIndex): bool
    {
        if (! $this->inPageContext()) {
            return false;
        }

        $assets = $this->getWidgetAssets($containerKey, $widgetIndex);

        if ($assets === []) {
            return false;
        }

        return collect($assets)
            ->contains(
                fn (array $asset): bool => isset($asset['pageable_type'], $asset['pageable_id'])
                    && $asset['pageable_type'] === $this->pageContext()->getMorphClass()
                    && $asset['pageable_id'] === $this->pageContext()->getKey(),
            );
    }

    public function widgetHasPageAssets(Widget $widget): bool
    {
        if (! $this->inPageContext()) {
            return $widget->assets()->whereNotNull('pageable_type')->whereNotNull('pageable_id')->exists();
        }

        if (property_exists($widget, 'page_assets_count')) {
            return $widget->page_assets_count > 0;
        }

        return $widget
            ->assets()
            ->where([
                'pageable_type' => $this->pageContext()->getMorphClass(),
                'pageable_id' => $this->pageContext()->getKey(),
            ])
            ->exists();
    }

    public function widgetHasGlobalAssets(Widget $widget): bool
    {
        if (property_exists($widget, 'global_assets_count')) {
            return $widget->global_assets_count > 0;
        }

        return $widget->assets()->whereNull(['pageable_type', 'pageable_id'])->exists();
    }

    public function selectAllAssets(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();

        $this->selectedRecords[$containerKey][$widgetIndex] = $this->getAllSelectableAssetsKeys(
            $containerKey,
            $widgetIndex,
        );
    }

    public function deSelectAllAssets(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();

        $this->selectedRecords[$containerKey][$widgetIndex] = [];
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getWidgetAssetTypes(Widget $widget): array
    {
        return $this->getAllowedAssetTypes($widget);
    }

    public function getCurrentWidgetAssetWorkspaceId(?Widget $widget = null): int
    {
        if ($widget instanceof Widget && array_key_exists('workspace_id', $widget->getAttributes())) {
            return (int) $widget->getAttribute('workspace_id');
        }

        return $this->getCurrentWorkspaceId() ?? 0;
    }

    public function togglePageAssets(string $containerKey, int $widgetIndex, ?Pageable $page): void
    {
        $this->assertCanUpdateLayout();

        $hasPageAssets = $page instanceof Pageable;

        // Going back to shared assets drops this page's own copies and shows the shared ones again;
        // only a widget with no shared assets has its page assets promoted to shared.
        if (! $hasPageAssets && $this->inPageContext() && $this->showSharedAssetsInstead($containerKey, $widgetIndex)) {
            $this->layoutUpdated();

            return;
        }

        $this->updatePageAssets($containerKey, $widgetIndex, $hasPageAssets);

        $this->layoutUpdated();
    }

    public function shouldAddPageAssets(string $containerKey, int $widgetIndex): bool
    {
        if (! $this->inPageContext()) {
            return false;
        }

        $assets = $this->getWidgetAssets($containerKey, $widgetIndex);

        if ($assets === []) {
            return true;
        }

        return collect($assets)->contains(
            fn (array $widgetAsset): bool => ($widgetAsset['pageable_id'] ?? null) === $this->pageContext()->getKey()
                && ($widgetAsset['pageable_type'] ?? null) === $this->pageContext()->getMorphClass(),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getWidgetAssets(string $containerKey, int $widgetIndex): array
    {
        return $this->assets[$containerKey][$widgetIndex];
    }

    public function countWidgetAssets(string $containerKey, int $widgetIndex): int
    {
        return count($this->getWidgetAssets($containerKey, $widgetIndex));
    }

    /** The place after the last item, seen or not. Items that were removed leave gaps, so their number does not say where the last one stands. */
    public function nextWidgetAssetOrder(string $containerKey, int $widgetIndex): int
    {
        $orders = array_map(
            static fn (mixed $asset): int => is_array($asset) && is_numeric($asset['order'] ?? null) ? (int) $asset['order'] : 0,
            $this->getWidgetAssets($containerKey, $widgetIndex),
        );

        $placement = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);
        $hiddenIds = LayoutWidgetData::hiddenAssetIds($placement);

        if ($hiddenIds !== []) {
            // Items this person may not see are not in the editor, but keep their places.
            $orders = [...array_values($orders), ...$this->pageOrSharedRows($hiddenIds)->get()->map(static fn (WidgetAsset $row): int => (int) $row->order)->all()];
        }

        return max([count($orders), ...array_values($orders)]) + 1;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getWidgetAsset(string $containerKey, int $widgetIndex, int $index): ?array
    {
        return $this->assets[$containerKey][$widgetIndex][$index] ?? null;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getWidgetAssetsByType(string $containerKey, int $widgetIndex, string $type): array
    {
        if (! isset($this->assets[$containerKey][$widgetIndex])) {
            return [];
        }

        return array_column(
            array_filter($this->assets[$containerKey][$widgetIndex], fn (array $widgetAsset): bool => $widgetAsset['asset_type'] === $type),
            'asset_id',
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getSelectedAssets(string $containerKey, int $widgetIndex): array
    {
        return $this->selectedRecords[$containerKey][$widgetIndex] ?? [];
    }

    public function removeSelectedAssets(string $containerKey, int $widgetIndex): void
    {
        $this->assertCanUpdateLayout();

        $selectedRecords = $this->selectedRecords[$containerKey][$widgetIndex] ?? [];

        if (! is_iterable($selectedRecords)) {
            return;
        }

        foreach ($selectedRecords as $asset) {
            [$type, $uuid] = explode('.', (string) $asset);

            if (is_numeric($uuid)) {
                $uuid = (int) $uuid;
            }

            $this->removeAsset($containerKey, $widgetIndex, $uuid, $type);
        }

        $this->selectedRecords[$containerKey][$widgetIndex] = [];

        $this->layoutUpdated();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function updateWidgetAssetContentState(string $containerKey, int $widgetIndex, int $index, array $data): void
    {
        $this->assertCanEditContent();

        // The browser can call this too, so it changes the item's settings and never which item it is.
        $data = Arr::only($data, ['meta']);

        $widgetAsset = $this->assets[$containerKey][$widgetIndex][$index];

        $this->assets[$containerKey][$widgetIndex][$index] = array_replace_recursive($widgetAsset, $data);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getAssetRelations(): array
    {
        $relations = [];
        foreach (CapellCore::getAssets() as $asset) {
            $model = $asset->model;
            $relations[$model] = method_exists($model, 'getMorphRelations') ? $model::getMorphRelations() : [];

            if (! in_array('site', $relations[$model], true) && method_exists($model, 'site')) {
                $relations[$model][] = 'site';
            }

            if (! in_array('related', $relations[$model], true) && method_exists($model, 'related')) {
                $relations[$model][] = 'related';
            }
        }

        $relations[Page::class] ??= Page::getMorphRelations();
        if (! in_array('related', $relations[Page::class], true)) {
            $relations[Page::class][] = 'related';
        }

        return $relations;
    }

    public function reloadContainerWidgetAsset(string $containerKey, int $widgetIndex, int $index): void
    {
        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        $assets = $widget->assets;
        $asset = $assets->get($index);

        if (! $asset instanceof WidgetAsset) {
            return;
        }

        $freshAsset = $asset->fresh();

        if ($freshAsset instanceof WidgetAsset) {
            $assets->put($index, $freshAsset);
        }

        $widget->setRelation('assets', $assets);
    }

    public function getCurrentWorkspaceId(): ?int
    {
        foreach ([$this->page, $this->layout] as $record) {
            if (! $record instanceof Model) {
                continue;
            }

            if (! array_key_exists('workspace_id', $record->getAttributes())) {
                continue;
            }

            return (int) $record->getAttribute('workspace_id');
        }

        return null;
    }

    protected function moveContainerWidgetAssets(string $originalContainer, int $originalIndex, string $containerKey, int $widgetIndex): void
    {
        $widget = $this->assets[$originalContainer][$originalIndex];
        $widgetSelectedRecords = $this->selectedRecords[$originalContainer][$originalIndex] ?? [];

        $assets = $this->assets[$containerKey] ?? [];
        $assets = array_merge(array_slice($assets, 0, $widgetIndex), [$widget], array_slice($assets, $widgetIndex));
        $this->assets[$containerKey] = $assets;

        if ($containerKey !== $originalContainer) {
            unset($this->assets[$originalContainer][$originalIndex]);
            $this->assets[$originalContainer] = array_values($this->assets[$originalContainer]);
        }

        $selectedRecords = $this->selectedRecords[$containerKey] ?? [];
        $selectedRecords = array_merge(array_slice($selectedRecords, 0, $widgetIndex), [$widgetSelectedRecords], array_slice($selectedRecords, $widgetIndex));
        $this->selectedRecords[$containerKey] = $selectedRecords;

        if ($containerKey !== $originalContainer && isset($this->selectedRecords[$originalContainer][$originalIndex])) {
            unset($this->selectedRecords[$originalContainer][$originalIndex]);
            $this->selectedRecords[$originalContainer] = array_values($this->selectedRecords[$originalContainer]);
        }
    }

    /** Replace this widget's editor state with its shared assets, and note this page's own ones as removed. */
    protected function showSharedAssetsInstead(string $containerKey, int $widgetIndex): bool
    {
        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        $sharedAssets = $widget->assets()
            ->with([
                'asset' => fn (Relation $query): Relation => $query instanceof MorphTo
                    ? $query->morphWith($this->getAssetRelations())
                    : $query,
                'media',
            ])
            ->whereNull(['pageable_type', 'pageable_id'])
            ->where('occurrence', $this->getContainerWidgetOccurrence($containerKey, $widgetIndex))
            ->where('workspace_id', $this->getCurrentWidgetAssetWorkspaceId($widget))
            ->orderBy('order')
            ->get();

        if ($sharedAssets->isEmpty()) {
            return false;
        }

        $this->noteRemovedAssets(
            array_filter($this->slotAssets($containerKey, $widgetIndex), fn (array $asset): bool => ($asset['pageable_id'] ?? null) !== null),
            itemItself: true,
        );

        $display = clone $widget;
        $display->setRelation('assets', $this->showOnlyVisibleAssets($sharedAssets, $containerKey, $widgetIndex));
        /** @var array<string, array<int, mixed>> $editorAssets */
        $editorAssets = $this->assets;
        $editorAssets[$containerKey][$widgetIndex] = $this->mapWidgetAssets($display, $containerKey);
        $this->assets = $editorAssets;
        $this->containerWidgets = $this->withContainerEntry($this->containerWidgets, $containerKey, $widgetIndex, $display);

        return true;
    }

    /**
     * A preset holds widgets and no items, and a widget shows its shared items wherever it is put.
     *
     * @param  array<int, string>  $knownContainerKeys
     */
    protected function showSharedItemsOfNewAreas(array $knownContainerKeys): void
    {
        $hasItems = false;

        foreach (array_diff(array_keys($this->containers ?? []), $knownContainerKeys) as $containerKey) {
            foreach (array_keys($this->containerWidgets($containerKey)) as $widgetIndex) {
                if (! $this->showSharedAssetsInstead($containerKey, $widgetIndex)) {
                    continue;
                }

                $hasItems = true;
                $this->originalAssets = $this->withContainerEntry($this->originalAssets ?? [], $containerKey, $widgetIndex, $this->slotAssets($containerKey, $widgetIndex));
            }
        }

        if ($hasItems) {
            $this->layoutUpdated();
        }
    }

    protected function updatePageAssets(string $containerKey, int $widgetIndex, ?bool $hasPageAssets = null): void
    {
        if (! $this->assets[$containerKey][$widgetIndex]) {
            return;
        }

        $hasPageAssets ??= $this->hasPageAssets($containerKey, $widgetIndex);

        foreach ($this->assets[$containerKey][$widgetIndex] as $assetIndex => $asset) {
            if ($hasPageAssets) {
                $this->assets[$containerKey][$widgetIndex][$assetIndex]['pageable_id'] = $this->pageContext()->getKey();
                $this->assets[$containerKey][$widgetIndex][$assetIndex]['pageable_type'] = $this->pageContext()->getMorphClass();
            } else {
                $this->assets[$containerKey][$widgetIndex][$assetIndex]['pageable_id'] = null;
                $this->assets[$containerKey][$widgetIndex][$assetIndex]['pageable_type'] = null;
            }
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function mapWidgetAssets(Widget $widget, string $containerKey, ?string $oldContainerKey = null): array
    {
        return $widget->assets->map(
            static function (WidgetAsset $widgetAsset) use ($containerKey, $oldContainerKey): array {
                $asset = [
                    'id' => $widgetAsset->id,
                    'widget_id' => $widgetAsset->widget_id,
                    'workspace_id' => $widgetAsset->workspace_id,
                    'asset_id' => $widgetAsset->asset_id,
                    'asset_type' => $widgetAsset->asset_type,
                    'meta' => $widgetAsset->meta,
                    'order' => $widgetAsset->order,
                    'occurrence' => $widgetAsset->occurrence,
                ];

                if ($widgetAsset->pageable_id !== null && $widgetAsset->pageable_type !== null) {
                    $asset['pageable_id'] = $widgetAsset->pageable_id;
                    $asset['pageable_type'] = $widgetAsset->pageable_type;
                    $asset['container'] = $containerKey;
                }

                if ($oldContainerKey !== null && $oldContainerKey !== '') {
                    $asset['old_container'] = $oldContainerKey;
                }

                return $asset;
            },
        )->all();
    }

    /**
     * @param  array<array-key, mixed>  $widgetAssets
     * @param  Collection<int, WidgetAsset>|null  $allWidgetAssets
     * @return Collection<int, WidgetAsset>
     */
    protected function setupWidgetAssets(string $containerKey, int $widgetIndex, array $widgetAssets, ?Collection $allWidgetAssets, Widget $widget): Collection
    {
        $assets = new Collection;

        $allWidgetAssets ??= new Collection;
        $occurrence = $this->getContainerWidgetOccurrence($containerKey, $widgetIndex);
        $placement = $this->containerWidgets($containerKey)[$widgetIndex] ?? null;
        $renamedFrom = is_array($placement) ? ($placement['old_container'] ?? null) : null;
        $slotContainerKey = is_string($renamedFrom) && $renamedFrom !== '' ? $renamedFrom : $containerKey;

        foreach ($widgetAssets as $widgetAssetData) {
            $widgetAssetData = is_array($widgetAssetData) ? $widgetAssetData : [];
            $type = $widgetAssetData['asset_type'];
            $assetId = is_numeric($widgetAssetData['asset_id']) ? (int) $widgetAssetData['asset_id'] : $widgetAssetData['asset_id'];

            // Nothing in the database can stand in for an item added since the last save, so it
            // follows the widget it was added to, wherever that widget is now.
            if (! isset($widgetAssetData['id'])) {
                $unsavedAsset = $this->placeUnsavedWidgetAsset($widgetAssetData, $allWidgetAssets, $widget, $slotContainerKey, $occurrence);

                if ($unsavedAsset instanceof WidgetAsset) {
                    $assets->push($unsavedAsset);

                    continue;
                }
            }

            $oldContainerKey = $widgetAssetData['old_container'] ?? $containerKey;

            /** @var ?WidgetAsset $matchingAsset */
            $matchingAsset = isset($widgetAssetData['id'])
                ? $allWidgetAssets->first(fn (WidgetAsset $asset): bool => $asset->getKey() === (int) $widgetAssetData['id']
                    && $this->widgetAssetMatchesState($asset, $widgetAssetData, $widget))
                : null;

            $matchingAsset ??= $allWidgetAssets->first(function (WidgetAsset $asset) use ($type, $assetId, $oldContainerKey, $occurrence, $widget): bool {
                if ((int) $asset->widget_id !== (int) $widget->getKey()) {
                    return false;
                }

                if (! in_array($asset->workspace_id, $this->getReadableWidgetAssetWorkspaceIds($widget), true)) {
                    return false;
                }

                $matchesWidget = $asset->asset_type === $type
                    && $asset->asset_id === $assetId;

                if (! $matchesWidget) {
                    return false;
                }

                $matchesOccurrence = (int) $asset->occurrence === $occurrence;

                if (! $matchesOccurrence) {
                    return false;
                }

                if (! $this->inPageContext()) {
                    return $asset->pageable_type === null || $asset->pageable_id === null;
                }

                $matchesPage = $asset->pageable_type === $this->pageContext()->getMorphClass()
                    && $asset->pageable_id === $this->pageContext()->getKey();

                $matchesContainer = $asset->container === null || $asset->container === $oldContainerKey;

                return $matchesPage && $matchesContainer;
            });

            if ($matchingAsset === null) {
                // The person can no longer see this item: it leaves the screen, but its row stays with the widget.
                if (is_numeric($widgetAssetData['id'] ?? null)) {
                    $this->rememberHiddenAssets($containerKey, $widgetIndex, [(int) $widgetAssetData['id']]);
                } else {
                    $this->refusedAssetCount++;
                }

                continue;
            }

            $orderValue = $widgetAssetData['order'] ?? null;
            $pageableIdValue = $widgetAssetData['pageable_id'] ?? null;
            $pageableTypeValue = $widgetAssetData['pageable_type'] ?? null;

            $widgetAsset = clone $matchingAsset;
            $widgetAsset->container = $matchingAsset->container === null ? null : $slotContainerKey;
            $widgetAsset->order = is_numeric($orderValue) ? max(0, (int) $orderValue) : $widgetAsset->order;
            $widgetAsset->occurrence = max(0, $occurrence);
            $widgetAsset->pageable_id = is_numeric($pageableIdValue) ? max(0, (int) $pageableIdValue) : null;
            $widgetAsset->pageable_type = is_string($pageableTypeValue) ? $pageableTypeValue : null;

            $assets->push($widgetAsset);
        }

        return $assets;
    }

    /**
     * @param  array<array-key, mixed>  $widgetAssetData
     * @param  SupportCollection<int, WidgetAsset>  $allWidgetAssets
     */
    protected function placeUnsavedWidgetAsset(array $widgetAssetData, SupportCollection $allWidgetAssets, Widget $widget, string $containerKey, int $occurrence): ?WidgetAsset
    {
        $unsavedAsset = $allWidgetAssets->first(
            fn (WidgetAsset $asset): bool => ! $asset->exists
                && $asset->asset_type === $widgetAssetData['asset_type']
                && $this->isSameAssetId($asset->asset_id, $widgetAssetData['asset_id']),
        );

        if (! $unsavedAsset instanceof WidgetAsset) {
            return null;
        }

        $order = $widgetAssetData['order'] ?? null;
        $meta = $widgetAssetData['meta'] ?? null;
        $belongsToPage = $this->inPageContext() && isset($widgetAssetData['pageable_id'], $widgetAssetData['pageable_type']);

        return (clone $unsavedAsset)->forceFill([
            'widget_id' => $widget->getKey(),
            'workspace_id' => $this->getCurrentWidgetAssetWorkspaceId($widget),
            'meta' => is_array($meta) ? $meta : [],
            'order' => is_numeric($order) ? max(0, (int) $order) : 0,
            'occurrence' => $occurrence,
            'container' => $belongsToPage ? $containerKey : null,
            'pageable_id' => $belongsToPage ? $this->pageContext()->getKey() : null,
            'pageable_type' => $belongsToPage ? $this->pageContext()->getMorphClass() : null,
        ]);
    }

    /** The database gives the key back as text, while a new item has a number. */
    protected function isSameAssetId(mixed $first, mixed $second): bool
    {
        return is_scalar($first) && is_scalar($second) && (string) $first === (string) $second;
    }

    /**
     * Drops the items this person may not see, and keeps their row ids with the widget so that saving leaves them be.
     *
     * @param  Collection<int, WidgetAsset>  $assets
     * @return Collection<int, WidgetAsset>
     */
    protected function showOnlyVisibleAssets(Collection $assets, string $containerKey, int $widgetIndex): Collection
    {
        $visible = [];
        $hiddenIds = [];

        foreach ($assets as $asset) {
            if ($this->canSeeAsset($asset)) {
                $visible[] = $asset;
            } elseif ($asset->exists) {
                $hiddenIds[] = $asset->id;
            }
        }

        $this->rememberHiddenAssets($containerKey, $widgetIndex, $hiddenIds);

        return new Collection($visible);
    }

    protected function setupSelectedAssets(): void
    {
        $this->selectedRecords = [];

        foreach (array_keys($this->containers ?? []) as $containerKey) {
            $this->selectedRecords[$containerKey] = [];

            foreach ($this->containerWidgets((string) $containerKey) as $widgetIndex => $widget) {
                $this->selectedRecords[$containerKey][$widgetIndex] = [];
            }
        }
    }

    protected function saveOriginalAssets(): void
    {
        $originalAssets = [];

        foreach ($this->assets as $containerKey => $containerWidgets) {
            foreach ($containerWidgets as $widgetIndex => $widgetAssets) {
                $containerWidget = $this->getContainerWidget($containerKey, $widgetIndex);

                foreach ($widgetAssets as $widgetAssetIndex => $widgetAsset) {
                    $widgetAsset = is_array($widgetAsset) ? $widgetAsset : [];
                    $widgetAsset['original_container_key'] = $containerKey;
                    $widgetAsset['original_widget_id'] = $containerWidget->id;
                    $widgetAsset['original_widget_key'] = $containerWidget->key;

                    $originalAssets[$containerKey][$widgetIndex][$widgetAssetIndex] = $widgetAsset;
                }
            }
        }

        $this->originalAssets = $originalAssets;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getAllSelectableAssetsKeys(string $containerKey, int $widgetIndex): array
    {
        $containerAssets = $this->assets[$containerKey] ?? null;
        $widgetAssets = is_array($containerAssets) ? ($containerAssets[$widgetIndex] ?? null) : null;

        return array_values(array_map(
            function (mixed $widgetAsset): string {
                if (! is_array($widgetAsset)) {
                    return '';
                }

                $assetType = $widgetAsset['asset_type'] ?? null;
                $assetId = $widgetAsset['asset_id'] ?? null;

                return sprintf(
                    '%s.%s',
                    is_scalar($assetType) ? (string) $assetType : '',
                    is_scalar($assetId) ? (string) $assetId : '',
                );
            },
            is_array($widgetAssets) ? $widgetAssets : [],
        ));
    }

    /**
     * @param  array<array-key, mixed>  $assetsMeta
     * @return int How many were added.
     */
    protected function addAssets(string $containerKey, int $widgetIndex, ?bool $hasPageAssets, string $type, mixed $assets, array $assetsMeta = []): int
    {
        $this->assertCanUpdateLayout();

        $this->assets[$containerKey][$widgetIndex] ??= [];

        $widget = $this->getContainerWidget($containerKey, $widgetIndex);

        $validatedAssetIds = $this->getValidatedAssetIds($widget, $type, $assets);

        $placedAssetIds = $this->getWidgetAssetsByType($containerKey, $widgetIndex, $this->normalizeAssetType($type));
        $validatedAssetIds = collect($validatedAssetIds)
            ->unique()
            ->reject(fn (mixed $assetId): bool => array_any($placedAssetIds, fn (mixed $placedAssetId): bool => $this->isSameAssetId($placedAssetId, $assetId)))
            ->all();

        if ($validatedAssetIds === []) {
            return 0;
        }

        $occurrence = $this->getContainerWidgetOccurrence($containerKey, $widgetIndex);

        $order = $this->nextWidgetAssetOrder($containerKey, $widgetIndex) - 1;

        $hasPageAssets = $hasPageAssets === true;

        foreach ($validatedAssetIds as $assetId) {
            $order++;

            $meta = $assetsMeta[$assetId] ?? [];

            $asset = [
                'asset_id' => $assetId,
                'asset_type' => $type,
                'meta' => $meta,
                'widget_id' => $widget->id,
                'order' => $order,
                'occurrence' => $occurrence,
            ];

            if ($hasPageAssets) {
                $asset['pageable_id'] = $this->pageContext()->getKey();
                $asset['pageable_type'] = $this->pageContext()->getMorphClass();
                $asset['container'] = $containerKey;
            }

            $this->assets[$containerKey][$widgetIndex][] = $asset;

            $widgetAsset = $this->addWidgetAsset(
                widget: $widget,
                containerKey: $containerKey,
                type: $type,
                hasPageAssets: $hasPageAssets,
                assetId: $assetId,
                meta: $meta,
                occurrence: $occurrence,
                order: $order,
            );

            $widgetAsset->setRelation('widget', $widget);

            $widget->assets->add($widgetAsset);
        }

        $widget->assets->load([
            'asset' => fn (Relation $query): Relation => $query instanceof MorphTo
                    ? $query->morphWith($this->getAssetRelations())
                    : $query,
        ]);

        $this->containerWidgets[$containerKey][$widgetIndex] = $widget;

        return count($validatedAssetIds);
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getValidatedAssetIds(Widget $widget, string $type, mixed $assetIds): array
    {
        $normalizedType = $this->normalizeAssetType($type);

        if (! in_array($normalizedType, $this->getAllowedAssetTypes($widget), true)) {
            return [];
        }

        return PlaceableAssets::accepted(
            $normalizedType,
            Arr::wrap($assetIds),
            $this->getSite()?->id,
            $this->getCurrentWorkspaceId(),
            $this->page instanceof Model ? $this->page : null,
        );
    }

    /** @return array<array-key, mixed> the types of item the widget is meant to hold; none when it shows content of its own */
    protected function ownAssetTypes(Widget $widget): array
    {
        $blueprint = $widget->relationLoaded('blueprint') ? $widget->getRelation('blueprint') : null;

        $assetTypes = isset($widget->admin['asset_types']) && $widget->admin['asset_types'] !== []
            ? $widget->admin['asset_types']
            : ($blueprint instanceof Blueprint ? ($blueprint->admin['asset_types'] ?? []) : []);

        return is_array($assetTypes) ? $assetTypes : [];
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function getAllowedAssetTypes(Widget $widget): array
    {
        $assetTypes = $this->ownAssetTypes($widget);

        if ($assetTypes === []) {
            return CapellCore::getAssets()
                ->keys()
                ->map(fn (string $assetType): string => $this->normalizeAssetType($assetType))
                ->values()
                ->all();
        }

        $registeredAssetTypes = [];

        foreach ($assetTypes as $assetType) {
            $normalizedAssetType = $this->normalizeAssetType($assetType);

            if ($this->hasRegisteredAssetType($normalizedAssetType)) {
                $registeredAssetTypes[] = $normalizedAssetType;
            }
        }

        return $registeredAssetTypes;
    }

    protected function normalizeAssetType(mixed $assetType): string
    {
        if ($assetType instanceof BackedEnum) {
            $assetType = $assetType->value;
        }

        return mb_strtolower((string) $assetType);
    }

    protected function hasRegisteredAssetType(string $assetType): bool
    {
        return CapellCore::hasAsset(Str::ucfirst($assetType));
    }

    protected function canUseAssetRecord(Model $record): bool
    {
        if (AssetVisibility::allows($record)) {
            return true;
        }

        // Whoever may change the words of this page's sections sees them, without the right to the list of all sections.
        $actor = Filament::auth()->user();

        return $record instanceof Section && $actor !== null && $this->mayEditContentInDraft() && WidgetContentAccess::allowsSection($actor, $record);
    }

    /**
     * @return array<int>
     */
    protected function getReadableWidgetAssetWorkspaceIds(?Widget $widget = null): array
    {
        $workspaceId = $this->getCurrentWidgetAssetWorkspaceId($widget);

        if ($workspaceId === 0) {
            return [0];
        }

        return [$workspaceId, 0];
    }

    /**
     * @return array<int>
     */
    protected function getCurrentContainerWidgetAssetWorkspaceIds(): array
    {
        $workspaceIds = Widget::query()
            ->whereIn('key', $this->getContainerWidgetKeys())
            ->pluck('workspace_id')
            ->map(fn (mixed $workspaceId): int => (int) $workspaceId)
            ->push($this->getCurrentWorkspaceId() ?? 0)
            ->push(0)
            ->unique()
            ->values()
            ->all();

        return array_map(intval(...), $workspaceIds);
    }

    /**
     * @return array<int>
     */
    protected function getCurrentContainerWidgetIds(): array
    {
        return Widget::query()
            ->whereIn('key', $this->getContainerWidgetKeys())
            ->pluck('id')
            ->map(fn (mixed $widgetId): int => (int) $widgetId)
            ->all();
    }

    /**
     * @return array<int, array<array-key, mixed>>
     */
    protected function currentWidgetAssetData(): array
    {
        $widgetAssets = [];

        foreach ($this->assets as $containerWidgets) {
            foreach ($containerWidgets as $containerWidgetAssets) {
                foreach ($containerWidgetAssets as $widgetAsset) {
                    if (is_array($widgetAsset)) {
                        $widgetAssets[] = $widgetAsset;
                    }
                }
            }
        }

        return $widgetAssets;
    }

    /**
     * @param  array<array-key, mixed>  $meta
     */
    protected function addWidgetAsset(
        Widget $widget,
        string $containerKey,
        string $type,
        bool $hasPageAssets,
        int|string $assetId,
        array $meta,
        int $occurrence,
        int $order,
    ): WidgetAsset {
        $pageKey = $hasPageAssets ? $this->pageContext()->getKey() : null;
        $pageId = is_numeric($pageKey) ? max(0, (int) $pageKey) : null;

        $widgetAssets = $widget->assets->filter(
            fn (WidgetAsset $candidate): bool => $candidate->asset_id === $assetId
                && $candidate->asset_type === $type
                && $candidate->occurrence === $occurrence,
        );

        if ($pageId !== null) {
            $widgetAssets = $widgetAssets->filter(
                fn (WidgetAsset $candidate): bool => $candidate->container === $containerKey
                    && $candidate->pageable_id === $pageId
                    && $candidate->pageable_type === $this->pageContext()->getMorphClass(),
            );
        }

        $widgetAsset = $widgetAssets->first();

        if (! $widgetAsset instanceof WidgetAsset) {
            /** @var WidgetAsset $widgetAsset */
            $widgetAsset = $widget->assets()->newModelInstance([
                'meta' => $meta,
                'order' => $order,
                'widget_id' => $widget->id,
                'workspace_id' => $this->getCurrentWidgetAssetWorkspaceId($widget),
                'asset_type' => mb_strtolower($type),
                'asset_id' => $assetId,
                'occurrence' => $occurrence,
            ]);

            if ($pageId !== null) {
                $widgetAsset->pageable_id = $pageId;
                $widgetAsset->pageable_type = $this->pageContext()->getMorphClass();
                $widgetAsset->container = $containerKey;
            }
        }

        return $widgetAsset;
    }

    /** Areas at the same position show one set of shared items, so a shared item leaves all of them together. */
    protected function removeAsset(string $containerKey, int $widgetIndex, mixed $uuid, string $type): void
    {
        $isRemoved = fn (array $asset): bool => $this->isSameAssetId($asset['asset_id'] ?? null, $uuid) && ($asset['asset_type'] ?? null) === $type;
        $removed = array_filter($this->slotAssets($containerKey, $widgetIndex), $isRemoved);
        $this->noteRemovedAssets($removed, itemItself: true);
        $sharedIds = array_column(array_filter($removed, fn (array $asset): bool => ($asset['pageable_id'] ?? null) === null), 'id');

        $editorAssets = $this->assets;

        foreach ($editorAssets as $assetsContainerKey => $containerAssets) {
            $containerAssets = is_array($containerAssets) ? $containerAssets : [];

            foreach ($containerAssets as $assetsWidgetIndex => $widgetAssets) {
                $isThisWidget = (string) $assetsContainerKey === $containerKey && $assetsWidgetIndex === $widgetIndex;
                $kept = array_filter(
                    is_array($widgetAssets) ? $widgetAssets : [],
                    fn (mixed $asset): bool => ! is_array($asset)
                        || ! ($isThisWidget ? $isRemoved($asset) : isset($asset['id']) && ($asset['pageable_id'] ?? null) === null && in_array($asset['id'], $sharedIds, true)),
                );
                $containerAssets[$assetsWidgetIndex] = array_values($kept);
            }

            $editorAssets[$assetsContainerKey] = $containerAssets;
        }

        $this->assets = $editorAssets;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    protected function updateWidgetAsset(string $containerKey, int $widgetIndex, int $index, array $data): void
    {
        $this->assertCanUpdateLayout();

        $widgetAsset = $this->assets[$containerKey][$widgetIndex][$index];

        $this->assets[$containerKey][$widgetIndex][$index] = array_merge_recursive($widgetAsset, $data);
    }

    /**
     * @return Collection<int, WidgetAsset>
     */
    protected function loadWidgetAssets(Widget $widget, string $containerKey, int $widgetOccurrence): Collection
    {
        /** @var class-string<WidgetAsset> $model */
        $model = WidgetAsset::class;

        $assets = $model::query()
            ->with([
                'asset' => function (Relation $query): Relation {
                    if ($query instanceof MorphTo) {
                        $query->morphWith($this->getAssetRelations());
                    }

                    return $query;
                },
                'media',
            ])
            ->where('widget_id', $widget->id)
            ->whereIn('workspace_id', $this->getReadableWidgetAssetWorkspaceIds($widget))
            ->where('occurrence', $widgetOccurrence)
            ->where(
                fn (EloquentBuilder $query): EloquentBuilder => $query->where('container', $containerKey)
                    ->orWhereNull('container'),
            )
            ->when(
                $this->page,
                fn (EloquentBuilder $query): EloquentBuilder => $query->where(
                    fn (EloquentBuilder $query): EloquentBuilder => $query->where([
                        'pageable_type' => $this->pageContext()->getMorphClass(),
                        'pageable_id' => $this->pageContext()->getKey(),
                    ])
                        ->orWhereNull(['pageable_type', 'pageable_id']),
                ),
                fn (EloquentBuilder $query): EloquentBuilder => $query->orWhereNull(['pageable_type', 'pageable_id']),
            )
            ->ordered()
            ->get()
            ->each->setRelation('widget', $widget);

        return $this->filterContainerWidgetAssets($assets, $containerKey, $widgetOccurrence, $widget);
    }

    /**
     * @return Collection<int, WidgetAsset>
     */
    protected function loadWidgetAssetsFor(Widget $widget, string $containerKey, int $widgetIndex, ?int $sourceOccurrence = null): Collection
    {
        $occurrence = $sourceOccurrence ?? $this->getContainerWidgetOccurrence($containerKey, $widgetIndex);

        $widgetAssets = new SupportCollection($this->assets[$containerKey][$widgetIndex] ?? []);

        if ($widgetAssets->isEmpty()) {
            return new Collection;
        }

        $existingIds = $widgetAssets
            ->filter(fn (array $asset): bool => isset($asset['id']))
            ->pluck('id')
            ->all();

        $newAssets = $widgetAssets
            ->reject(fn (array $asset): bool => isset($asset['id']))
            ->all();

        // The rows are still stored where the widget was, so they are read as if at its place now.
        $assets = $this->buildPreloadedWidgetAssets($existingIds, $newAssets)
            ->map(function (WidgetAsset $asset) use ($containerKey, $occurrence): WidgetAsset {
                $placed = clone $asset;
                $placed->occurrence = max(0, $occurrence);
                $placed->container = $asset->container === null ? null : $containerKey;

                return $placed;
            });

        return $this->filterContainerWidgetAssets($assets, $containerKey, $occurrence, $widget)
            ->each(function (WidgetAsset $asset) use ($widget): void {
                $asset->setRelation('widget', $widget);
            });
    }

    /**
     * @return Collection<int, WidgetAsset>|null
     */
    protected function preloadAllWidgetAssets(): ?Collection
    {
        $widgetAssets = new SupportCollection($this->currentWidgetAssetData());

        if ($widgetAssets->isEmpty()) {
            return null;
        }

        $existingIds = $widgetAssets
            ->filter(fn (array $asset): bool => isset($asset['id']))
            ->pluck('id')
            ->all();

        $newAssets = $widgetAssets
            ->reject(fn (array $asset): bool => isset($asset['id']))
            ->all();

        return $this->buildPreloadedWidgetAssets($existingIds, $newAssets);
    }

    /**
     * @param  array<array-key, mixed>  $existingIds
     * @param  array<array-key, mixed>  $newAssets
     * @return Collection<int, WidgetAsset>
     */
    protected function buildPreloadedWidgetAssets(array $existingIds, array $newAssets): Collection
    {
        /** @var class-string<WidgetAsset> $model */
        $model = WidgetAsset::class;

        $existingAssets = $existingIds === []
            ? (new $model)->newCollection()
            : $model::query()
                ->whereKey($existingIds)
                ->whereIn('widget_id', $this->getCurrentContainerWidgetIds())
                ->whereIn('workspace_id', $this->getCurrentContainerWidgetAssetWorkspaceIds())
                ->when(
                    $this->page,
                    fn (EloquentBuilder $query) => $query->where(
                        fn (EloquentBuilder $query) => $query->where([
                            'pageable_type' => $this->pageContext()->getMorphClass(),
                            'pageable_id' => $this->pageContext()->getKey(),
                        ])
                            ->orWhereNull(['pageable_type', 'pageable_id']),
                    ),
                    fn (EloquentBuilder $query) => $query->whereNull(['pageable_type', 'pageable_id']),
                )
                ->tap(function (EloquentBuilder $query) use ($existingIds): void {
                    $cases = [];
                    $bindings = [];

                    foreach (array_values($existingIds) as $position => $existingId) {
                        $cases[] = 'WHEN ? THEN ?';
                        $bindings[] = (int) $existingId;
                        $bindings[] = $position;
                    }

                    new SqlFragment(
                        'CASE id ' . implode(' ', $cases) . ' ELSE ' . count($existingIds) . ' END',
                        $bindings,
                    )->applyOrder($query->getQuery());
                })
                ->get();

        $newAssetsCollection = collect($newAssets)
            ->values()
            ->filter(fn (array $data): bool => in_array((int) ($data['workspace_id'] ?? $this->getCurrentWidgetAssetWorkspaceId()), $this->getCurrentContainerWidgetAssetWorkspaceIds(), true))
            ->map(function (mixed $data) use ($model): WidgetAsset {
                $widgetAsset = $model::query()->newModelInstance();
                $widgetAsset->forceFill(is_array($data) ? $data : []);

                return $widgetAsset;
            });

        $allAssets = (new $model)->newCollection(array_merge($existingAssets->all(), $newAssetsCollection->all()));

        $eloquentCollection = new Collection($allAssets->all());

        return $eloquentCollection->load([
            'asset' => function (Relation $query): Relation {
                if ($query instanceof MorphTo) {
                    $query->morphWith($this->getAssetRelations());
                }

                return $query;
            },
        ])
            ->filter(fn (WidgetAsset $widgetAsset): bool => $widgetAsset->asset instanceof Model && $this->canUseAssetRecord($widgetAsset->asset));
    }

    /**
     * @param  Collection<int, WidgetAsset>  $assets
     * @return Collection<int, WidgetAsset>
     */
    protected function filterContainerWidgetAssets(Collection $assets, string $containerKey, int $widgetOccurrence, ?Widget $widget = null): Collection
    {
        $currentWorkspaceId = $this->getCurrentWidgetAssetWorkspaceId($widget);
        $readableWorkspaceIds = $this->getReadableWidgetAssetWorkspaceIds($widget);

        $filteredAssets = $assets->filter(function (WidgetAsset $widgetAsset) use ($containerKey, $widgetOccurrence, $readableWorkspaceIds): bool {
            if (! in_array($widgetAsset->workspace_id, $readableWorkspaceIds, true)) {
                return false;
            }

            if ((int) $widgetAsset->occurrence !== $widgetOccurrence) {
                return false;
            }

            if ($widgetAsset->container === null) {
                return true;
            }

            if ($widgetAsset->container !== $containerKey) {
                return false;
            }

            if ($widgetAsset->pageable_type === null && $widgetAsset->pageable_id === null) {
                return true;
            }

            if (! $this->inPageContext()) {
                return false;
            }

            return $widgetAsset->pageable_type === $this->pageContext()->getMorphClass()
                && $widgetAsset->pageable_id === $this->pageContext()->getKey();
        })->values();

        // Like public rendering (LayoutLoader), a page's own assets at this position replace the shared ones.
        $pageAssets = $filteredAssets->filter(fn (WidgetAsset $widgetAsset): bool => $widgetAsset->pageable_id !== null && $widgetAsset->pageable_type !== null);

        if ($pageAssets->isNotEmpty()) {
            $filteredAssets = $pageAssets->values();
        }

        $selectedAssets = $filteredAssets
            ->groupBy(fn (WidgetAsset $widgetAsset): string => implode(':', [
                $widgetAsset->asset_type,
                $widgetAsset->asset_id,
                $widgetAsset->occurrence,
            ]))
            ->map(function (SupportCollection $matchingAssets) use ($currentWorkspaceId): WidgetAsset {
                $workspaceAsset = $matchingAssets->first(
                    fn (WidgetAsset $widgetAsset): bool => $widgetAsset->workspace_id === $currentWorkspaceId,
                );

                if ($workspaceAsset instanceof WidgetAsset) {
                    return $workspaceAsset;
                }

                $firstAsset = $matchingAssets->first();

                throw_unless($firstAsset instanceof WidgetAsset, RuntimeException::class, 'Expected a widget asset while filtering container assets.');

                return $firstAsset;
            })
            ->sortBy(fn (WidgetAsset $widgetAsset): int => $widgetAsset->order)
            ->values();

        return new Collection($selectedAssets->all());
    }

    /**
     * @param  array<array-key, mixed>  $widgetAssetData
     */
    protected function widgetAssetMatchesState(WidgetAsset $asset, array $widgetAssetData, Widget $widget): bool
    {
        if ((int) $asset->widget_id !== (int) $widget->getKey()) {
            return false;
        }

        if (isset($widgetAssetData['widget_id']) && (int) $widgetAssetData['widget_id'] !== (int) $asset->widget_id) {
            return false;
        }

        if (isset($widgetAssetData['asset_type']) && $widgetAssetData['asset_type'] !== $asset->asset_type) {
            return false;
        }

        if (isset($widgetAssetData['asset_id']) && (string) $widgetAssetData['asset_id'] !== (string) $asset->asset_id) {
            return false;
        }

        if (! in_array($asset->workspace_id, $this->getReadableWidgetAssetWorkspaceIds($widget), true)) {
            return false;
        }

        if (! $this->inPageContext()) {
            return $asset->pageable_type === null && $asset->pageable_id === null;
        }

        return ($asset->pageable_type === null && $asset->pageable_id === null)
            || ($asset->pageable_type === $this->pageContext()->getMorphClass()
                && $asset->pageable_id === $this->pageContext()->getKey());
    }
}
