<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

/** Where what a widget shows comes from, so nobody has to guess whether it fills itself. */
enum WidgetSourceEnum: string
{
    /** Its words, pictures and rows are typed into the widget. */
    case Written = 'written';

    /** It shows things that exist elsewhere, such as pages or a menu, and somebody chooses which. */
    case Chosen = 'chosen';

    /** It finds what it shows, by a rule. */
    case Automatic = 'automatic';

    /** It shows the text of the page it stands on. */
    case Page = 'page';

    public function label(): string
    {
        return (string) match ($this) {
            self::Written => __('capell-layout-builder::generic.widget_source_written'),
            self::Chosen => __('capell-layout-builder::generic.widget_source_chosen'),
            self::Automatic => __('capell-layout-builder::generic.widget_source_automatic'),
            self::Page => __('capell-layout-builder::generic.widget_source_page'),
        };
    }

    /** What somebody who has just added the widget does with it. Only who may change the whole widget can add items. */
    public function nextStep(bool $mayAddItems = true): string
    {
        if ($this === self::Chosen && ! $mayAddItems) {
            return (string) __('capell-layout-builder::message.widget_next_ask');
        }

        return (string) match ($this) {
            self::Written => __('capell-layout-builder::message.widget_next_written'),
            self::Chosen => __('capell-layout-builder::message.widget_next_chosen'),
            self::Automatic => __('capell-layout-builder::message.widget_next_automatic'),
            self::Page => __('capell-layout-builder::message.widget_next_page'),
        };
    }
}
