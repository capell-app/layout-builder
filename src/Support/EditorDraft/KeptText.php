<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\EditorDraft;

use Filament\Forms\Components\RichEditor\RichContentRenderer;

/**
 * Compares two texts of a page, whichever way each is kept: the page keeps HTML or blocks, the page form a document, and
 * blocks under other keys. A link, a picture, bold words and everything in a block count, as well as the words.
 */
final class KeptText
{
    public static function isSame(mixed $one, mixed $other): bool
    {
        if ($one === $other) {
            return true;
        }

        if (! is_array($one) && ! is_array($other)) {
            return self::isNothing($one) && self::isNothing($other);
        }

        return self::comparable($one, isDocument: self::isDocument($other)) === self::comparable($other, isDocument: self::isDocument($one));
    }

    /** Without what is empty, and in one order: the order of blocks counts, the order of the settings of one does not. */
    private static function comparable(mixed $value, bool $isDocument = false): mixed
    {
        if ($isDocument && is_string($value)) {
            $value = RichContentRenderer::make($value)->toArray();
        }

        if (is_string($value) && str_contains($value, '<')) {
            // Inside blocks one side can be HTML and the other a document.
            $value = RichContentRenderer::make($value)->toArray();
        }

        if (! is_array($value)) {
            if (self::isNothing($value)) {
                return null;
            }

            return is_bool($value) || is_int($value) || is_float($value) ? (string) (is_bool($value) ? (int) $value : $value) : $value;
        }

        $kept = array_filter(array_map(static fn (mixed $item): mixed => self::comparable($item), $value), static fn (mixed $item): bool => ! self::isNothing($item));

        if (in_array($value['type'] ?? null, ['doc', 'paragraph'], true) && ! isset($kept['content'])) {
            return null;
        }

        if (($value['type'] ?? null) === 'image' && is_array($kept['attrs'] ?? null) && isset($kept['attrs']['id'])) {
            // The address of a stored picture is made anew each time it is shown.
            $kept['attrs'] = array_diff_key($kept['attrs'], ['src' => true]);
        }

        if ($kept === []) {
            return null;
        }

        if (self::isList($value)) {
            return array_values($kept);
        }

        ksort($kept);

        return $kept;
    }

    private static function isDocument(mixed $value): bool
    {
        return is_array($value) && ($value['type'] ?? null) === 'doc';
    }

    /**
     * The form gives each block a name of its own while it is open.
     *
     * @param  array<array-key, mixed>  $value
     */
    private static function isList(array $value): bool
    {
        return array_is_list($value) || array_all(array_keys($value), static fn (int|string $key): bool => is_int($key) || preg_match('/^[0-9a-f-]{36}$/i', $key) === 1);
    }

    private static function isNothing(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }
}
