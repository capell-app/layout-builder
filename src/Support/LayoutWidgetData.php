<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Data\WidgetPositionData;

final class LayoutWidgetData
{
    // "editor" in the name also keeps it out of saved presets.
    private const string HIDDEN_ASSETS = 'editor_hidden_assets';

    private const string ORIGIN = 'editor_origin';

    /**
     * @return array<string, mixed>
     */
    public static function normalize(mixed $widget): array
    {
        if (is_array($widget)) {
            return $widget;
        }

        if (is_string($widget) && $widget !== '') {
            return ['widget_key' => $widget];
        }

        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeMany(mixed $widgets): array
    {
        if (! is_array($widgets)) {
            return [];
        }

        return collect($widgets)
            ->map(static fn (mixed $widget): array => self::normalize($widget))
            ->filter(static fn (array $widget): bool => self::key($widget) !== null)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $container
     * @return array<int, array<string, mixed>>
     */
    public static function fromContainer(array $container): array
    {
        return self::normalizeMany($container['widgets'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $widget
     */
    public static function key(array $widget): ?string
    {
        $widgetKey = $widget['widget_key'] ?? null;

        return is_string($widgetKey) && $widgetKey !== '' ? $widgetKey : null;
    }

    /**
     * @param  array<string, mixed>  $widget
     */
    public static function occurrence(array $widget): int
    {
        $occurrence = $widget['occurrence'] ?? 1;

        return is_numeric($occurrence) ? max(1, (int) $occurrence) : 1;
    }

    /**
     * @param  array<array-key, mixed>  $widgets
     * @return list<int>
     */
    public static function numbersOf(array $widgets, string $widgetKey): array
    {
        return array_map(self::occurrence(...), array_values(array_filter(self::normalizeMany($widgets), static fn (array $widget): bool => self::key($widget) === $widgetKey)));
    }

    /**
     * Gives a number of its own to a widget that shares one with an alike widget before it. All others keep theirs, in any
     * order and with gaps, because stored items belong to the number.
     *
     * @param  array<array-key, mixed>  $widgets
     * @return array<array-key, mixed>
     */
    public static function numbered(array $widgets): array
    {
        $seen = [];

        foreach ($widgets as $widgetIndex => $widget) {
            $placement = self::normalize($widget);
            $widgetKey = self::key($placement);

            if ($widgetKey === null) {
                continue;
            }

            $number = self::occurrence($placement);

            if (in_array($number, $seen[$widgetKey] ?? [], true)) {
                $number = max([...self::numbersOf($widgets, $widgetKey), ...$seen[$widgetKey]]) + 1;
            }

            $seen[$widgetKey][] = $number;
            $widgets[$widgetIndex] = [...$placement, 'occurrence' => $number];
        }

        return $widgets;
    }

    /** @param array<string, mixed> $widget */
    public static function position(string $containerKey, array $widget): WidgetPositionData
    {
        return new WidgetPositionData($containerKey, self::key($widget) ?? '', self::occurrence($widget));
    }

    /**
     * Notes on each widget where the stored layout has it, so a save can tell where it went. Never stored.
     *
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    public static function withOrigins(array $containers): array
    {
        return self::mapWidgets($containers, static fn (array $widget, string $containerKey): array => self::key($widget) === null
            ? $widget
            : [...$widget, self::ORIGIN => self::position($containerKey, $widget)->id()]);
    }

    /**
     * Notes only where the moved widgets came from; the others are recognised by their place and settings.
     *
     * @param  array<array-key, mixed>  $containers
     * @param  array<string, string>  $origins  ids of earlier positions, by the id of the position a widget has now
     * @return array<array-key, mixed>
     */
    public static function withMovedOrigins(array $containers, array $origins): array
    {
        return self::mapWidgets($containers, static function (array $widget, string $containerKey) use ($origins): array {
            $origin = $origins[self::position($containerKey, $widget)->id()] ?? null;

            return $origin === null ? $widget : [...$widget, self::ORIGIN => $origin];
        });
    }

    /**
     * A widget put on the layout now, which holds no items yet.
     *
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    public static function asNew(array $widget): array
    {
        return [...$widget, self::ORIGIN => null];
    }

    /**
     * A widget put on the layout now, which takes back what a removed one held.
     *
     * @param  array<string, mixed>  $widget
     * @param  string  $set  as KeptWidgetItems names it
     * @return array<string, mixed>
     */
    public static function takingBack(array $widget, string $set): array
    {
        return [...$widget, self::ORIGIN => $set];
    }

    /**
     * @param  array<array-key, mixed>  $container
     * @return array<array-key, mixed>
     */
    public static function containerAsNew(array $container): array
    {
        if (is_array($container['widgets'] ?? null)) {
            $container['widgets'] = array_map(static fn (mixed $widget): mixed => is_array($widget) ? self::asNew(self::normalize($widget)) : $widget, $container['widgets']);
        }

        return $container;
    }

    /** @param array<string, mixed> $widget */
    public static function origin(array $widget): ?string
    {
        $origin = $widget[self::ORIGIN] ?? null;

        return is_string($origin) ? $origin : null;
    }

    /** @param array<string, mixed> $widget */
    public static function knowsOrigin(array $widget): bool
    {
        return array_key_exists(self::ORIGIN, $widget);
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @return list<string>
     */
    public static function origins(array $containers): array
    {
        $origins = [];

        foreach ($containers as $container) {
            foreach (self::fromContainer(is_array($container) ? $container : []) as $widget) {
                $origins[] = self::origin($widget);
            }
        }

        return array_values(array_filter($origins, is_string(...)));
    }

    /**
     * Whether any widget says it came from elsewhere, or is new.
     *
     * @param  array<array-key, mixed>  $containers
     */
    public static function changesPlaces(array $containers): bool
    {
        foreach ($containers as $containerKey => $container) {
            foreach (self::fromContainer(is_array($container) ? $container : []) as $widget) {
                if (self::knowsOrigin($widget) && self::origin($widget) !== self::position((string) $containerKey, $widget)->id()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    public static function withoutOrigins(array $containers): array
    {
        return self::mapWidgets($containers, static fn (array $widget): array => array_diff_key($widget, [self::ORIGIN => true]));
    }

    /**
     * Rows of items the person editing may not see. The editor only carries their ids, and never stores them in a layout.
     *
     * @param  array<string, mixed>  $widget
     * @return list<int>
     */
    public static function hiddenAssetIds(array $widget): array
    {
        $ids = $widget[self::HIDDEN_ASSETS] ?? [];

        return array_values(array_map(intval(...), array_filter(is_array($ids) ? $ids : [], is_numeric(...))));
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    public static function withHiddenAssetIds(array $widget, array $ids): array
    {
        unset($widget[self::HIDDEN_ASSETS]);

        return $ids === [] ? $widget : [...$widget, self::HIDDEN_ASSETS => $ids];
    }

    /**
     * Leaves the origins in: the save that stores the areas reads and removes them.
     *
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    public static function withoutEditorState(array $containers): array
    {
        return self::mapWidgets($containers, static fn (array $widget): array => array_diff_key($widget, [self::HIDDEN_ASSETS => true, 'old_container' => true]));
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @param  callable(array<string, mixed>, string): array<string, mixed>  $change
     * @return array<array-key, mixed>
     */
    private static function mapWidgets(array $containers, callable $change): array
    {
        foreach ($containers as $containerKey => $container) {
            if (! is_array($container) || ! is_array($container['widgets'] ?? null)) {
                continue;
            }

            foreach ($container['widgets'] as $widgetIndex => $widget) {
                if (is_array($widget)) {
                    $container['widgets'][$widgetIndex] = $change(self::normalize($widget), (string) $containerKey);
                }
            }

            $containers[$containerKey] = $container;
        }

        return $containers;
    }
}
