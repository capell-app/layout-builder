<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Data\WidgetPositionData;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Finds what removed widgets left on the pages of a layout, for a widget that is added where one was removed. */
final class KeptWidgetItems
{
    /**
     * The items of every page on this layout, whatever its state, that belong to these widgets.
     *
     * @param  Collection<int, Widget>  $widgets
     * @return Builder<WidgetAsset>
     */
    public static function onPagesOf(Layout $layout, Collection $widgets): Builder
    {
        $pages = array_filter(array_unique(CapellCore::getPageVariationModels()), static fn (string $model): bool => is_a($model, Model::class, true));

        return WidgetAsset::query()
            ->whereIn('widget_id', $widgets->modelKeys())
            ->where(static function (Builder $query) use ($pages, $layout): void {
                $query->whereRaw('1 = 0');

                foreach ($pages as $model) {
                    $page = new $model;
                    $query->orWhere(static fn (Builder $query): Builder => $query
                        ->where('pageable_type', $page->getMorphClass())
                        ->whereIn('pageable_id', $page->newQueryWithoutScopes()->select($page->getQualifiedKeyName())->where($page->qualifyColumn('layout_id'), $layout->getKey())));
                }
            });
    }

    /**
     * The set of items a widget added to this area takes back: the one that a widget of its kind left there. With two such
     * sets there is no telling which is meant, so the widget takes neither.
     *
     * @param  list<WidgetPositionData>  $removed  where widgets were that may be gone with this same change
     * @param  list<string>  $taken  sets that another widget has or takes back
     * @return string|null the id of a removed position, or the area the items are parked in
     */
    public static function onlySetFor(Layout $layout, string $containerKey, string $widgetKey, array $removed, array $taken): ?string
    {
        $widgets = Widget::query()->withoutGlobalScopes()->where('key', $widgetKey)->get();
        $areas = self::onPagesOf($layout, $widgets)
            ->where('occurrence', '>=', ParkedWidgetItems::FIRST_POSITION)
            ->distinct()
            ->pluck('container')
            ->all();
        $sets = array_filter(array_filter($areas, is_string(...)), static fn (string $area): bool => ParkedWidgetItems::numberIn($area, $containerKey) !== null);

        foreach ($removed as $position) {
            if ($position->containerKey === $containerKey && $position->widgetKey === $widgetKey && self::holdsItems($layout, $widgets, $position)) {
                $sets[] = $position->id();
            }
        }

        $sets = array_values(array_diff($sets, $taken));

        return count($sets) === 1 ? $sets[0] : null;
    }

    /** @param Collection<int, Widget> $widgets */
    private static function holdsItems(Layout $layout, Collection $widgets, WidgetPositionData $position): bool
    {
        return self::onPagesOf($layout, $widgets)->where('container', $position->containerKey)->where('occurrence', $position->occurrence)->exists()
            || WidgetAsset::query()->whereIn('widget_id', $widgets->modelKeys())->whereNull(['pageable_id', 'pageable_type'])->where('occurrence', $position->occurrence)->exists();
    }
}
