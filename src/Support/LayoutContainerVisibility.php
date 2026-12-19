<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

/**
 * A hidden container stays in the saved layout and in the editor, but public
 * output treats it as absent: no markup, widgets, assets or fragments.
 */
final class LayoutContainerVisibility
{
    public const string META_KEY = 'hidden';

    public static function isHidden(mixed $container): bool
    {
        if (! is_array($container) || ! is_array($container['meta'] ?? null)) {
            return false;
        }

        return filter_var($container['meta'][self::META_KEY] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * The containers public output may render, keyed and ordered as saved.
     *
     * @return array<array-key, mixed>
     */
    public static function visible(mixed $containers): array
    {
        if (! is_array($containers)) {
            return [];
        }

        return array_filter($containers, static fn (mixed $container): bool => ! self::isHidden($container));
    }
}
