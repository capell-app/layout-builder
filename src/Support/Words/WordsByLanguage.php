<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Words;

use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Arr;

/**
 * The words of a widget that keeps them in `meta`, in the other languages of a site. They stand beside the words they
 * translate, under {@see self::KEY} and the code of the language, and in a list within each row: a row that is moved or
 * copied keeps its own. A word that is not translated stays as it is, so nothing of a page goes away.
 */
final class WordsByLanguage
{
    public const string KEY = 'in_language';

    /** The widget as a page in this language shows it. A copy is changed, so what is stored stays. */
    public static function show(Widget $widget, ?string $language): Widget
    {
        $meta = is_array($widget->meta) ? $widget->meta : [];
        $shown = self::in($meta, $language);

        if ($shown === $meta) {
            return $widget;
        }

        $copy = clone $widget;
        $copy->setAttribute('meta', $shown);
        $copy->syncOriginalAttribute('meta');

        return $copy;
    }

    /**
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed> without the words of any other language
     */
    public static function in(array $meta, ?string $language): array
    {
        $languages = $meta[self::KEY] ?? null;
        $translated = $language !== null && is_array($languages) ? ($languages[$language] ?? null) : null;
        unset($meta[self::KEY]);

        $meta = array_map(static fn (mixed $value): mixed => is_array($value) ? self::in($value, $language) : $value, $meta);

        foreach (Arr::dot(is_array($translated) ? $translated : []) as $path => $words) {
            if (is_string($words) && trim($words) !== '') {
                Arr::set($meta, $path, $words);
            }
        }

        return $meta;
    }
}
