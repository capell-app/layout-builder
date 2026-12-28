<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Collection;

/** Says in which layout a widget stands, so that widgets with the same name can be told apart. */
final class WidgetPlaces
{
    /**
     * The keys of the widgets that stand in these containers, in their order.
     *
     * @param  array<array-key, mixed>  $containers
     * @return list<string>
     */
    public static function keysIn(array $containers): array
    {
        $keys = [];
        array_walk_recursive($containers, static function (mixed $value, int|string $name) use (&$keys): void {
            if ($name === 'widget_key' && is_string($value)) {
                $keys[] = $value;
            }
        });

        return $keys;
    }

    /**
     * One line for each widget, by its id. The layouts are read in one go, and only those the reader may see are named.
     *
     * @param  Collection<int, Widget>  $widgets  With their number of layouts loaded.
     * @return array<int, string>
     */
    public static function lines(Collection $widgets): array
    {
        $isUsed = $widgets->contains(static fn (Widget $widget): bool => (int) $widget->layouts_count > 0);
        $places = $isUsed ? self::places($widgets->pluck('key')->all()) : [];
        $first = $widgets->mapWithKeys(static fn (Widget $widget): array => [$widget->id => $places[$widget->key][0] ?? null]);
        $shared = $first->filter()->countBy(static fn (array $place): string => $place['layout']);

        return $widgets->mapWithKeys(static function (Widget $widget) use ($places, $shared): array {
            $place = $places[$widget->key][0] ?? null;

            if ($place === null) {
                return [$widget->id => (int) $widget->layouts_count > 0
                    ? (string) __('capell-layout-builder::table.widget_picker_used_elsewhere')
                    : (string) __('capell-layout-builder::table.widget_picker_not_used')];
            }

            $others = count($places[$widget->key]) - 1;

            return [$widget->id => match (true) {
                $others > 0 => trans_choice('capell-layout-builder::table.widget_picker_used_in_more', $others, ['layout' => $place['layout'], 'count' => $others]),
                // Two of them in one layout: only their place there differs.
                $shared[$place['layout']] > 1 => (string) __('capell-layout-builder::table.widget_picker_used_in_place', $place),
                default => (string) __('capell-layout-builder::table.widget_picker_used_in', $place),
            }];
        })->all();
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @return array<string, non-empty-list<array{layout: string, number: int}>>
     */
    private static function places(array $keys): array
    {
        $places = [];
        $wanted = array_flip(array_filter($keys, is_string(...)));
        $layouts = SiteAccess::current()->query(Layout::class)->with('site:id,name')->orderBy('name')->get(['id', 'name', 'site_id', 'containers']);

        foreach ($layouts as $layout) {
            $site = $layout->site;
            $name = $site instanceof Site ? $layout->name . ' (' . $site->name . ')' : $layout->name;

            foreach (array_unique(self::keysIn($layout->containers ?? [])) as $index => $key) {
                if (isset($wanted[$key])) {
                    $places[$key][] = ['layout' => $name, 'number' => $index + 1];
                }
            }
        }

        return $places;
    }
}
