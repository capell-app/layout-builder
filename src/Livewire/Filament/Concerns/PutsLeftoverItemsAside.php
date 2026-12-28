<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\LayoutBuilder\Data\WidgetAssetSlotData;
use Capell\LayoutBuilder\Data\WidgetPositionData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\LayoutBuilder\Support\FreeWidgetNumber;
use Capell\LayoutBuilder\Support\KeptWidgetItems;
use Capell\LayoutBuilder\Support\LayoutWidgetData;
use Capell\LayoutBuilder\Support\ParkedWidgetItems;
use Illuminate\Database\Eloquent\Collection;

/**
 * A stored item belongs to a position, not to a widget. When its widget goes, or moves without it, the next widget can
 * take that position and would show the item. Such an item is kept, at a position no widget can have.
 */
trait PutsLeftoverItemsAside
{
    /**
     * A widget added where one of its kind was removed takes back what that one held. Any other starts with what it shares
     * with other layouts and nothing else: what is stored on this page at its position was left by an earlier widget, or
     * still belongs to one that moved.
     */
    protected function loadNewWidget(string $containerKey, int $widgetIndex): Widget
    {
        $set = $this->noteWhatItTakesBack($containerKey, $widgetIndex);

        if ($set !== null) {
            return $this->loadReturningWidget($containerKey, $widgetIndex, $set);
        }

        $widget = $this->loadWidget($containerKey, $widgetIndex);
        $placement = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);

        // Visitors would see a shared item here that this person cannot, so the widget goes where none is stored.
        if ($this->pageOrSharedRows(LayoutWidgetData::hiddenAssetIds($placement))->whereNull('pageable_id')->exists()) {
            $this->containers[$containerKey]['widgets'][$widgetIndex]['occurrence'] = FreeWidgetNumber::after($this->containerWidgets($containerKey), $widget->key);
            $widget = $this->loadWidget($containerKey, $widgetIndex);
        }

        $this->rememberHiddenAssets($containerKey, $widgetIndex, [], replace: true);

        return $widget->setRelation('assets', $widget->assets->whereNull('pageable_id')->values());
    }

    /** The save reads the note, so every page gets back what the person was shown here. */
    protected function noteWhatItTakesBack(string $containerKey, int $widgetIndex): ?string
    {
        $placement = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);
        $origins = LayoutWidgetData::origins($this->containers ?? []);
        $stored = $this->layout->getAttribute('containers');
        $container = is_array($stored) ? ($stored[$containerKey] ?? null) : null;
        $before = array_map(static fn (array $was): WidgetPositionData => LayoutWidgetData::position($containerKey, $was), array_values(LayoutWidgetData::fromContainer(is_array($container) ? $container : [])));
        $set = KeptWidgetItems::onlySetFor($this->layout, $containerKey, LayoutWidgetData::key($placement) ?? '', $before, $origins);

        if ($set !== null) {
            $this->replacePlacement($containerKey, $widgetIndex, LayoutWidgetData::takingBack($placement, $set));
        }

        return $set;
    }

    private function loadReturningWidget(string $containerKey, int $widgetIndex, string $set): Widget
    {
        $placement = LayoutWidgetData::normalize($this->containerWidgets($containerKey)[$widgetIndex] ?? null);
        $widgetKey = LayoutWidgetData::key($placement) ?? '';
        $parked = ParkedWidgetItems::isParked($set);
        $number = $parked ? (int) ParkedWidgetItems::numberIn($set, $containerKey) : (int) (explode('|', $set)[1] ?? 1);

        // Under its old number it also shows the shared items it showed then.
        $others = array_diff_key($this->containerWidgets($containerKey), [$widgetIndex => true]);
        $placement['occurrence'] = FreeWidgetNumber::arriving($others, $widgetKey, $number);
        $this->replacePlacement($containerKey, $widgetIndex, $placement);

        $widget = $this->loadWidget($containerKey, $widgetIndex, withAssets: false);
        $assets = $this->loadWidgetAssets($widget, $containerKey, $number);

        if ($parked) {
            $own = $this->loadParkedAssets($widget, $set);
            $assets = $own->isEmpty() ? $assets->whereNull('pageable_id')->values() : $own;
        }

        // An item taken off by hand before its widget went is gone.
        $assets = $assets->reject(fn (WidgetAsset $asset): bool => $this->removedAssetRows[$asset->id] ?? false)->values();

        return $widget->setRelation('assets', $this->showOnlyVisibleAssets($assets, $containerKey, $widgetIndex));
    }

    /** @return Collection<int, WidgetAsset> this page's own items in the set */
    private function loadParkedAssets(Widget $widget, string $set): Collection
    {
        if (! $this->inPageContext()) {
            return new Collection;
        }

        return WidgetAsset::query()
            ->with(['asset', 'media'])
            ->where('widget_id', $widget->getKey())
            ->where('workspace_id', $this->getCurrentWidgetAssetWorkspaceId($widget))
            ->where('container', $set)
            ->where('pageable_type', $this->pageContext()->getMorphClass())
            ->where('pageable_id', $this->pageContext()->getKey())
            ->ordered()
            ->get()
            ->each->setRelation('widget', $widget);
    }

    /** @param array<string, mixed> $placement */
    private function replacePlacement(string $containerKey, int $widgetIndex, array $placement): void
    {
        $containers = $this->containers ?? [];
        $container = is_array($containers[$containerKey] ?? null) ? $containers[$containerKey] : [];
        $container['widgets'] = [...$this->containerWidgets($containerKey), $widgetIndex => $placement];
        $containers[$containerKey] = $container;
        $this->containers = $containers;
    }

    /**
     * Runs once every widget's own items are stored.
     *
     * @param  list<WidgetAssetSlotData>  $slots
     */
    private function putLeftoverItemsAside(array $slots): void
    {
        if (! $this->inPageContext()) {
            return;
        }

        foreach ($slots as $slot) {
            if ($this->tookOverPosition($slot)) {
                $this->strangersAt($slot)->each($this->putAside(...));
            }
        }
    }

    private function putAside(WidgetAsset $row): void
    {
        if (ParkedWidgetItems::isParked((string) $row->container)) {
            return;
        }

        $row->container = ParkedWidgetItems::area(ParkedWidgetItems::LEFT, $row->container ?? '', (int) $row->occurrence);
        $row->occurrence = ParkedWidgetItems::position($row->id);
        $row->saveQuietly();
    }

    /** Whether this widget is new at its position, so what is stored there was left by another one. */
    private function tookOverPosition(WidgetAssetSlotData $slot): bool
    {
        $positions = $this->savedPositions();

        if ($positions === null) {
            return false;
        }

        $before = $positions[$this->positionKey($slot->storedContainerKey, $slot->widget->key, $slot->occurrence)] ?? null;

        return $before === null || array_any(
            $before,
            fn (int $id): bool => ! in_array($id, $slot->ids(), true) && ! ($this->removedAssetRows[$id] ?? false),
        );
    }

    /**
     * The rows each widget held when the layout was last read or saved, by position.
     *
     * @return array<string, list<int>>|null
     */
    private function savedPositions(): ?array
    {
        if (! is_array($this->savedBaselineSnapshot['containers'] ?? null)) {
            return null;
        }

        $saved = $this->savedBaselineState();
        $positions = [];

        foreach ($saved->containers as $containerKey => $container) {
            $widgets = is_array($container) && is_array($container['widgets'] ?? null) ? $container['widgets'] : [];
            $containerAssets = is_array($saved->assets[$containerKey] ?? null) ? $saved->assets[$containerKey] : [];

            foreach ($widgets as $widgetIndex => $placement) {
                $placement = LayoutWidgetData::normalize($placement);
                $widgetKey = LayoutWidgetData::key($placement);

                if ($widgetKey === null) {
                    continue;
                }

                $shown = is_array($containerAssets[$widgetIndex] ?? null) ? array_filter($containerAssets[$widgetIndex], is_array(...)) : [];
                $positions[$this->positionKey((string) $containerKey, $widgetKey, LayoutWidgetData::occurrence($placement))] = [...$this->rowIds($shown), ...LayoutWidgetData::hiddenAssetIds($placement)];
            }
        }

        return $positions;
    }

    private function positionKey(string $containerKey, string $widgetKey, int $occurrence): string
    {
        return implode('|', [$containerKey, $widgetKey, $occurrence]);
    }

    /**
     * This page's items at the widget's position that the widget does not hold.
     *
     * @return Collection<int, WidgetAsset>
     */
    private function strangersAt(WidgetAssetSlotData $slot): Collection
    {
        return WidgetAsset::query()
            ->where('widget_id', $slot->widget->getKey())
            ->where('workspace_id', $this->getCurrentWidgetAssetWorkspaceId($slot->widget))
            ->where('occurrence', $slot->occurrence)
            ->where($this->ownershipFor($slot, onPage: true))
            ->whereKeyNot($this->storedRowIds($slot))
            ->get();
    }

    /** @return list<int> */
    private function storedRowIds(WidgetAssetSlotData $slot): array
    {
        $placement = LayoutWidgetData::normalize($this->containerWidgets($slot->containerKey)[$slot->widgetIndex] ?? null);

        return [...$this->rowIds($this->slotAssets($slot->containerKey, $slot->widgetIndex)), ...LayoutWidgetData::hiddenAssetIds($placement)];
    }
}
