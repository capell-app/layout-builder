<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\WidgetComponentEnum;
use Capell\LayoutBuilder\Models\Widget;

/**
 * What a widget's page does about a setting that is on or off while the widget has nothing stored for it. A form that
 * showed such a setting as off would say the opposite of what visitors see, and could not switch it off.
 */
final class WidgetSwitches
{
    /** Read from the views that draw these widgets; tests compare the two. */
    private const array CAROUSEL = ['carousel_arrows', 'carousel_auto_play', 'carousel_drag', 'carousel_loop', 'carousel_touch', 'carousel_wheel'];

    private const array PLAIN_LIST = ['carousel_drag', 'carousel_pagination', 'carousel_rewind', 'carousel_touch', 'with_image'];

    /** The theme draws testimonials, features and widgets as a plain list, unless the widget names a view of its own. */
    private const array ON_WHILE_UNSET = [
        WidgetComponentEnum::AssetCarousel->value => self::CAROUSEL,
        WidgetComponentEnum::AssetTestimonials->value => self::PLAIN_LIST,
        WidgetComponentEnum::Hero->value => ['carousel_arrows', 'carousel_auto_play', 'carousel_drag', 'carousel_loop', 'carousel_pagination', 'carousel_touch', 'carousel_wheel'],
        WidgetComponentEnum::Assets->value => self::PLAIN_LIST,
        WidgetComponentEnum::AssetFeatures->value => self::PLAIN_LIST,
        WidgetComponentEnum::AssetWidget->value => self::PLAIN_LIST,
        WidgetComponentEnum::PageBreadcrumbs->value => ['show_current_page', 'show_home', 'show_parent'],
    ];

    /** By the end of the name of a view that a widget can choose. */
    private const array ON_WHILE_UNSET_IN_VIEW = [
        'widget.asset.index' => self::PLAIN_LIST,
        'widget.asset.carousel' => self::CAROUSEL,
        'widget.asset.testimonials' => ['carousel_auto_play', 'carousel_fade', 'carousel_loop', 'carousel_pagination'],
        'widget.asset.features' => ['with_image'],
        'widget.asset.widgets' => ['with_image'],
    ];

    /** @return array<string, mixed> The widget as its form opens, with each unset switch as the page behaves. */
    public static function formState(Widget $widget): array
    {
        $state = $widget->attributesToArray();
        $meta = is_array($state['meta'] ?? null) ? $state['meta'] : [];

        foreach (self::whileUnset($widget) as $key => $on) {
            $meta[$key] ??= $on;
        }

        return $meta === [] ? $state : [...$state, 'meta' => $meta];
    }

    /**
     * The kind of widget may set a switch for all its widgets, and comes before what the page does by itself.
     *
     * @return array<array-key, bool>
     */
    public static function whileUnset(Widget $widget): array
    {
        $blueprint = $widget->loadMissing('blueprint')->getRelation('blueprint');
        $component = $widget->getMetaComponent() ?? config('capell-layout-builder.default_widget');
        $on = is_string($component) ? self::ON_WHILE_UNSET[$component] ?? [] : [];
        $view = (string) $widget->getViewFile();

        foreach (self::ON_WHILE_UNSET_IN_VIEW as $name => $onInView) {
            $on = str_ends_with($view, $name) ? $onInView : $on;
        }

        $onByKind = $blueprint instanceof Blueprint && is_array($blueprint->meta) ? array_filter($blueprint->meta, is_bool(...)) : [];

        return [
            ...array_fill_keys($on, true),
            ...$onByKind,
        ];
    }
}
