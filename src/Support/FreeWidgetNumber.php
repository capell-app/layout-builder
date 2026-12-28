<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Models\WidgetAsset;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alike widgets in one area are told apart by a number, and stored items belong to that number. So a widget keeps its
 * number for as long as it is on the layout, and one that needs a new number never gets one that already holds items.
 */
final class FreeWidgetNumber
{
    /** @param array<array-key, mixed> $widgets the widgets it must differ from */
    public static function after(array $widgets, string $widgetKey): int
    {
        $number = max([0, ...LayoutWidgetData::numbersOf($widgets, $widgetKey)]) + 1;

        // Shared items show on every layout that has this widget with their number.
        $taken = WidgetAsset::query()
            ->whereHas('widget', static fn (Builder $query): Builder => $query->where('key', $widgetKey))
            ->whereNull(['pageable_id', 'pageable_type'])
            ->whereBetween('occurrence', [$number, ParkedWidgetItems::FIRST_POSITION - 1])
            ->distinct()
            ->pluck('occurrence')
            ->all();

        while (in_array($number, $taken, true)) {
            $number++;
        }

        return $number;
    }

    /**
     * The first of its kind in an area shows what the widget shares with every layout, which is stored under 1.
     *
     * @param  array<array-key, mixed>  $widgets  the widgets already there
     */
    public static function forNew(array $widgets, string $widgetKey): int
    {
        return LayoutWidgetData::numbersOf($widgets, $widgetKey) === [] ? 1 : self::after($widgets, $widgetKey);
    }

    /**
     * A widget that arrives from elsewhere keeps its number where it can.
     *
     * @param  array<array-key, mixed>  $widgets  the widgets already there
     */
    public static function arriving(array $widgets, string $widgetKey, int $ownNumber): int
    {
        return in_array($ownNumber, LayoutWidgetData::numbersOf($widgets, $widgetKey), true) ? self::after($widgets, $widgetKey) : $ownNumber;
    }
}
