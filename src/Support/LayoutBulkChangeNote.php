<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Illuminate\Support\Facades\Lang;

/**
 * A note of a change across many layouts. Kept as a word with its values and put into a sentence when it is shown, so
 * everybody reads it in their own language.
 */
final class LayoutBulkChangeNote
{
    private const string TEXTS = 'capell-layout-builder::message.bulk_change_notes.';

    /**
     * @param  array<string, int|string|null>  $values  `widget` and `target` are widget keys, `area` is the key of an area
     */
    public static function store(string $note, array $values = []): string
    {
        return json_encode(['note' => $note, 'values' => $values], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, string>  $widgetNames  by key
     * @param  array<string, string>  $areaNames  by key
     */
    public static function show(string $stored, array $widgetNames = [], array $areaNames = []): string
    {
        $note = self::read($stored);

        // An older run kept the finished sentence.
        if ($note === null || ! Lang::has(self::TEXTS . $note['note'])) {
            return $stored;
        }

        $values = $note['values'];

        foreach (['widget' => $widgetNames, 'target' => $widgetNames, 'area' => $areaNames] as $value => $names) {
            if (isset($values[$value])) {
                $values[$value] = $names[$values[$value]] ?? $values[$value];
            }
        }

        return trans_choice(self::TEXTS . $note['note'], is_int($values['count'] ?? null) ? $values['count'] : 1, $values);
    }

    /** @return list<string> the widget keys a note names */
    public static function widgetKeys(string $stored): array
    {
        $values = self::read($stored)['values'] ?? [];

        return array_values(array_map(strval(...), array_filter([$values['widget'] ?? null, $values['target'] ?? null])));
    }

    /** @return array{note: string, values: array<string, int|string>}|null */
    private static function read(string $stored): ?array
    {
        $note = json_decode($stored, true);

        if (! is_array($note) || ! is_string($note['note'] ?? null)) {
            return null;
        }

        $values = [];

        foreach (is_array($note['values'] ?? null) ? $note['values'] : [] as $key => $value) {
            if (is_int($value) || is_string($value)) {
                $values[(string) $key] = $value;
            }
        }

        return ['note' => $note['note'], 'values' => $values];
    }
}
