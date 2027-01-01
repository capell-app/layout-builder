<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\LayoutBuilder\Enums\LayoutBulkChangeResultStatus;
use Capell\LayoutBuilder\Models\LayoutBulkChangeResult;
use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Str;

/** What a person reads about a change across many layouts before they approve it, with the names they know. */
final class LayoutBulkChangeReview
{
    /** @return list<array{layout: string|null, key: string|null, pages: int, status: string, before: list<string>, after: list<string>, notes: list<string>, warnings: list<string>, isReady: bool}> */
    public static function rows(LayoutBulkChangeRun $run): array
    {
        $results = $run->loadMissing('results.layout')->results;
        $widgetNames = self::widgetNames(array_values(array_unique($results->flatMap(self::widgetKeys(...))->all())));
        $rows = [];

        foreach ($results as $result) {
            $areaNames = self::areaNames($result);
            $show = static fn (string $note): string => LayoutBulkChangeNote::show($note, $widgetNames, $areaNames);
            $warnings = array_map($show, self::strings($result->warnings));

            $rows[] = [
                'layout' => $result->layout?->name,
                'key' => $result->layout?->key,
                'pages' => $result->page_count,
                'status' => $result->status->getLabel(),
                'before' => self::side($result, 'before', $widgetNames, $areaNames),
                'after' => self::side($result, 'after', $widgetNames, $areaNames),
                // Nothing happens on a layout where the change is not possible, so only the reason is shown.
                'notes' => $result->status === LayoutBulkChangeResultStatus::Blocked ? [] : array_map($show, self::notes($result)),
                'warnings' => $warnings,
                'isReady' => $result->status === LayoutBulkChangeResultStatus::Changed && $warnings === [],
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    private static function notes(LayoutBulkChangeResult $result): array
    {
        return [...self::strings([$result->skipped_reason]), ...self::strings($result->changes['messages'] ?? null)];
    }

    /** @return list<string> */
    private static function widgetKeys(LayoutBulkChangeResult $result): array
    {
        $keys = [];

        foreach ([...self::notes($result), ...self::strings($result->warnings)] as $note) {
            array_push($keys, ...LayoutBulkChangeNote::widgetKeys($note));
        }

        foreach (self::diffs($result) as $diff) {
            foreach ([...self::strings($diff['before'] ?? null), ...self::strings($diff['after'] ?? null)] as $widget) {
                $keys[] = Str::beforeLast($widget, '#');
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, string>  $widgetNames
     * @param  array<string, string>  $areaNames
     * @return list<string> one line for each area
     */
    private static function side(LayoutBulkChangeResult $result, string $side, array $widgetNames, array $areaNames): array
    {
        $lines = [];

        foreach (self::diffs($result) as $diff) {
            $area = is_string($diff['container'] ?? null) ? $diff['container'] : '';
            $widgets = array_map(static function (string $widget) use ($widgetNames): string {
                $key = Str::beforeLast($widget, '#');
                $number = Str::afterLast($widget, '#');
                $name = $widgetNames[$key] ?? $key;

                // A layout can hold the same widget more than once, each with its own items.
                return in_array($number, ['1', $widget], true) ? $name : $name . ' (' . $number . ')';
            }, self::strings($diff[$side] ?? null));

            $lines[] = ($areaNames[$area] ?? Str::headline($area)) . ': ' . ($widgets === [] ? '–' : implode(', ', $widgets));
        }

        return $lines;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private static function widgetNames(array $keys): array
    {
        $names = [];

        foreach (Widget::query()->whereIn('key', $keys)->get(['id', 'key', 'name']) as $widget) {
            if (trim($widget->name) !== '') {
                $names[$widget->key] = $widget->name;
            }
        }

        return $names;
    }

    /** @return array<string, string> */
    private static function areaNames(LayoutBulkChangeResult $result): array
    {
        $names = [];

        foreach ($result->original_containers ?? [] as $key => $area) {
            $name = data_get($area, 'meta.name');
            $names[$key] = is_string($name) && trim($name) !== '' ? $name : Str::headline($key);
        }

        return $names;
    }

    /** @return list<array<array-key, mixed>> */
    private static function diffs(LayoutBulkChangeResult $result): array
    {
        $diffs = $result->changes['container_diffs'] ?? null;

        return is_array($diffs) ? array_values(array_filter($diffs, is_array(...))) : [];
    }

    /** @return list<string> */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== '')) : [];
    }
}
