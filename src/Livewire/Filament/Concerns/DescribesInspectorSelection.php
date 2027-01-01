<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Data\LayoutBuilderTreeWidgetData;
use Capell\LayoutBuilder\Enums\WidgetSourceEnum;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentInventory\LayoutContentInventoryItemFactory;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;
use Illuminate\Support\Str;

/**
 * What the visual editor's panel says about the selected widget: what it shows, what can be done with it, and whether
 * a change to it is seen anywhere else.
 */
trait DescribesInspectorSelection
{
    /** One plain sentence: the owner's own note first, then what the package that made the widget says it does. */
    public function widgetSummary(Widget $widget): ?string
    {
        // Only a widget on this screen is described.
        if (! in_array($widget->key, $this->widgetKeysOnScreen(), true)) {
            return null;
        }

        $notes = $widget->admin['notes'] ?? null;

        foreach ([$notes, $this->widgetCopy($widget)['description'] ?? null] as $sentence) {
            $sentence = is_string($sentence) ? trim(strip_tags($sentence)) : '';

            if ($sentence !== '') {
                return $sentence;
            }
        }

        return null;
    }

    /** What visitors read first in the widget, or how many items it has, so that somebody finds it by its own words. */
    public function firstWordsOf(LayoutBuilderTreeWidgetData $placed): ?string
    {
        if ($placed->isMissing) {
            return null;
        }

        if ($placed->usesPageContent) {
            $title = data_get($this->page, 'translation.title', data_get($this->page, 'name'));

            return is_string($title) ? $title : null;
        }

        $words = resolve(LayoutContentInventoryItemFactory::class)->widgetCopy($this->getContainerWidget($placed->containerKey, $placed->widgetIndex))['text'];

        return filled($words)
            ? Str::limit((string) $words, 80)
            : ($placed->assetCount > 0 ? trans_choice('capell-layout-builder::message.layout_tree_asset_count', $placed->assetCount, ['count' => $placed->assetCount]) : null);
    }

    /** Where what the widget shows comes from. Null for a widget whose package does not say. */
    public function widgetSource(Widget $widget): ?WidgetSourceEnum
    {
        return $this->widgetCopy($widget)['source'] ?? null;
    }

    /**
     * Whether the widget shows items that are added to it. Its kind says which; one that already has items keeps the
     * button whatever its kind says.
     */
    public function widgetTakesContent(Widget $widget, int $itemCount): bool
    {
        return $itemCount > 0 || $this->ownAssetTypes($widget) !== [];
    }

    /** Where the page's own words are changed, for someone who may change them. */
    public function pageWordsUrl(): ?string
    {
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $this->page instanceof Page && $resource::canEdit($this->page)
            ? $resource::getUrl('edit', ['record' => $this->page])
            : null;
    }

    /** Whether the open widget also shows somewhere else: again in this layout, on another page, or in another layout. */
    public function inspectorWidgetShowsElsewhere(): bool
    {
        $widget = $this->inspectorWidget();

        if (! $widget instanceof Widget) {
            return false;
        }

        $here = collect($this->containers)
            ->flatMap(static fn (mixed $container): array => is_array($container['widgets'] ?? null) ? $container['widgets'] : [])
            ->where('widget_key', $widget->key)
            ->count();

        if ($here > 1 || $this->layoutIsSharedWithOtherPages()) {
            return true;
        }

        return Widget::query()
            ->whereKey($widget->getKey())
            ->withLayoutsCount(Layout::query()->whereKeyNot($this->layout->getKey()))
            ->get()
            ->where('layouts_count', '>', 0)
            ->isNotEmpty();
    }

    /** @return array{name: string, description: string, icon: string|null, words: string, source: WidgetSourceEnum|null}|null */
    private function widgetCopy(Widget $widget): ?array
    {
        $component = $widget->getMetaComponent() ?? config('capell-layout-builder.default_widget');

        return resolve(WidgetPickerCopyRegistry::class)->forWidget($widget->key, is_string($component) ? $component : null);
    }
}
