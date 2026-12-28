<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Illuminate\Support\Str;

/**
 * A stored item belongs to a position, not to a widget, so an item whose widget is gone is kept at a position no widget
 * can have. Its area then names the layout it was taken from, so putting that layout back also puts the item back.
 */
final class ParkedWidgetItems
{
    /** Far above any widget count. The row's id is added, so two parked rows never collide. */
    public const int FIRST_POSITION = 1_000_000;

    /** Instead of a layout: found where a widget arrived, so nobody can tell which widget it belongs to. */
    public const string LEFT = 'left';

    /** Instead of a layout: the same widget was removed from that layout again since. */
    public const string OLDER = 'older';

    private const array NOT_PART_OF_THE_WIDGET = ['container', 'container_key', 'occurrence', 'pageable_id', 'pageable_type'];

    /** @return int<1000000, max> */
    public static function position(int $rowId): int
    {
        return self::FIRST_POSITION + max(0, $rowId);
    }

    /** No area key can contain "#". The mark leads, so it survives when a long area key is cut to fit the column. */
    public static function area(string $layoutMark, string $containerKey, int $occurrence): string
    {
        return Str::substr(sprintf('#%s#%d#%s', $layoutMark, $occurrence, $containerKey), 0, 100);
    }

    public static function isParked(string $area): bool
    {
        return str_starts_with($area, '#');
    }

    /** The number of the widget that left items in this parked area, if it was removed from the given area. */
    public static function numberIn(string $parkedArea, string $containerKey): ?int
    {
        [, $mark, $number] = [...explode('#', $parkedArea), '', '', ''];

        return ctype_digit($number) && $mark !== self::LEFT && self::area($mark, $containerKey, (int) $number) === $parkedArea ? (int) $number : null;
    }

    /**
     * Names one arrangement of widgets, with their settings. Two layouts get the same mark only when a visitor would
     * find the same widgets in the same places.
     *
     * @param  array<array-key, mixed>  $containers
     */
    public static function layoutMark(array $containers): string
    {
        return self::mark($containers, StoredJson::sorted(...));
    }

    /**
     * The mark that items parked by an earlier release carry. It took the order of the settings inside a setting into
     * account, which MySQL changes.
     *
     * @param  array<array-key, mixed>  $containers
     */
    public static function earlierLayoutMark(array $containers): string
    {
        return self::mark($containers, static function (array $settings): array {
            ksort($settings);

            return $settings;
        });
    }

    /**
     * @param  array<array-key, mixed>  $containers
     * @param  callable(array<string, mixed>): mixed  $sorted
     */
    private static function mark(array $containers, callable $sorted): string
    {
        $arrangement = [];

        foreach (LayoutWidgetData::withoutOrigins(LayoutWidgetData::withoutEditorState($containers)) as $containerKey => $container) {
            foreach (LayoutWidgetData::fromContainer(is_array($container) ? $container : []) as $placement) {
                $settings = array_filter(
                    array_diff_key($placement, array_flip(self::NOT_PART_OF_THE_WIDGET)),
                    static fn (mixed $value): bool => $value !== null && $value !== [],
                );
                $arrangement[(string) $containerKey][] = [LayoutWidgetData::occurrence($placement), $sorted($settings)];
            }
        }

        ksort($arrangement);

        return hash('xxh32', serialize($arrangement));
    }
}
