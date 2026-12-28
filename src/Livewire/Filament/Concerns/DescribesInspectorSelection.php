<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Livewire\Filament\Concerns;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\Widgets\WidgetPickerCopyRegistry;

/**
 * What the visual editor's panel says about the selected widget: what it shows, what can be done with it, and whether
 * a change to it is seen anywhere else.
 */
trait DescribesInspectorSelection
{
    /** One plain sentence: the owner's own note first, then what the package that made the widget says it does. */
    public function widgetSummary(Widget $widget): ?string
    {
        $notes = $widget->admin['notes'] ?? null;
        $component = $widget->getMetaComponent() ?? config('capell-layout-builder.default_widget');
        $copy = resolve(WidgetPickerCopyRegistry::class)->forComponent(is_string($component) ? $component : null);

        foreach ([$notes, $copy['description'] ?? null] as $sentence) {
            $sentence = is_string($sentence) ? trim(strip_tags($sentence)) : '';

            if ($sentence !== '') {
                return $sentence;
            }
        }

        return null;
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
}
