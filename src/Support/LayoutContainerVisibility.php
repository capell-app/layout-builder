<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

/**
 * A hidden container or widget stays in the saved layout and in the editor, but
 * public output treats it as absent: no markup, widgets, assets or fragments.
 */
final class LayoutContainerVisibility
{
    public const string META_KEY = 'hidden';

    /** Whether a container, or a widget placed in one, is hidden. */
    public static function isHidden(mixed $placed): bool
    {
        if (! is_array($placed) || ! is_array($placed['meta'] ?? null)) {
            return false;
        }

        return filter_var($placed['meta'][self::META_KEY] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
    }

    /**
     * The containers public output may render, keyed and ordered as saved, with the widgets it may render.
     *
     * @return array<array-key, mixed>
     */
    public static function visible(mixed $containers): array
    {
        if (! is_array($containers)) {
            return [];
        }

        return array_map(
            static fn (mixed $container): mixed => self::hidesWidget($container)
                ? self::withWidgets($container, hidden: false)
                : $container,
            array_filter($containers, static fn (mixed $container): bool => ! self::isHidden($container)),
        );
    }

    /**
     * What {@see self::visible()} leaves out: hidden containers whole, and the others with only their hidden widgets.
     *
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, array<array-key, mixed>>
     */
    public static function withheld(array $containers): array
    {
        $withheld = [];

        foreach ($containers as $containerKey => $container) {
            if (is_array($container) && self::isHidden($container)) {
                $withheld[$containerKey] = $container;
            } elseif (self::hidesWidget($container)) {
                $withheld[$containerKey] = self::withWidgets($container, hidden: true);
            }
        }

        return $withheld;
    }

    /**
     * The same containers with nothing marked hidden, for the editor's canvas, which has to draw what can be shown again.
     *
     * @param  array<array-key, mixed>  $containers
     * @return array<array-key, mixed>
     */
    public static function allShown(array $containers): array
    {
        return array_map(static function (mixed $container): mixed {
            $container = self::shown($container);

            if (is_array($container) && is_array($container['widgets'] ?? null)) {
                $container['widgets'] = array_map(self::shown(...), $container['widgets']);
            }

            return $container;
        }, $containers);
    }

    private static function shown(mixed $placed): mixed
    {
        if (is_array($placed) && is_array($placed['meta'] ?? null)) {
            unset($placed['meta'][self::META_KEY]);
        }

        return $placed;
    }

    /** @phpstan-assert-if-true array{widgets: array<array-key, mixed>, ...} $container */
    private static function hidesWidget(mixed $container): bool
    {
        return is_array($container)
            && is_array($container['widgets'] ?? null)
            && array_any($container['widgets'], self::isHidden(...));
    }

    /**
     * @param  array{widgets: array<array-key, mixed>, ...}  $container
     * @return array<array-key, mixed>
     */
    private static function withWidgets(array $container, bool $hidden): array
    {
        $container['widgets'] = array_values(array_filter(
            $container['widgets'],
            static fn (mixed $widget): bool => self::isHidden($widget) === $hidden,
        ));

        return $container;
    }
}
