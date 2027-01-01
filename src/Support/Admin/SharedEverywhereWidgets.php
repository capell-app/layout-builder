<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Admin;

use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Widgets that a copied page goes on sharing. The page content widget prints whatever page it stands on, and other packages
 * look for it by its key. A menu, a trail, a footer or the place for a page's own part is the same on every page, unless it
 * has words, items, a picture or settings of its own. Some widgets keep their words in the settings.
 */
final class SharedEverywhereWidgets
{
    private const string PAGE_CONTENT = 'page-content';

    /** The last part of a component's name, which themes and packages share. */
    private const array SAME_ON_EVERY_PAGE = ['breadcrumbs', 'footer', 'navigation', 'slot'];

    /** @param  Widget  $widget  read with its blueprint, and with whether it has translations and media */
    public static function includes(Widget $widget, bool $hasItems): bool
    {
        if ($widget->key === self::PAGE_CONTENT) {
            return true;
        }

        return ! $hasItems
            && ! $widget->getAttribute('translations_exists')
            && ! $widget->getAttribute('media_exists')
            && array_filter(Arr::except((array) $widget->meta, ['component', 'component_item', 'view_file', 'livewire'])) === []
            && in_array(Str::afterLast($widget->getMetaComponent() ?? '', '.'), self::SAME_ON_EVERY_PAGE, true);
    }
}
