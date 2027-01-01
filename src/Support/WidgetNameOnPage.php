<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Core\Models\Page;
use Capell\LayoutBuilder\Models\Widget;
use Illuminate\Support\Str;

/** The name of a widget that was copied with its page, such as "Hero, Prices (2)", so that a list of widgets can be read. */
final class WidgetNameOnPage
{
    /** Two of these fit the column. */
    private const int LONGEST_PART = 80;

    public static function for(Widget $widget, Page $original, Page $copy): string
    {
        // The widget of a page that was a copy itself has that page's name already.
        $name = Str::chopEnd($widget->name, ', ' . self::shorten($original->name));

        return self::shorten($name) . ', ' . self::shorten($copy->name);
    }

    /** Keeps the number at the end, which tells two copies apart. */
    private static function shorten(string $name): string
    {
        $number = Str::match('/ \(\d+\)$/', $name);

        return Str::limit(Str::chopEnd($name, $number), self::LONGEST_PART - 1 - mb_strlen($number), '…') . $number;
    }
}
