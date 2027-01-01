<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Enums;

use Filament\Support\Contracts\HasLabel;

/** Where a widget's fields open when it is clicked in the visual editor. */
enum WidgetOpeningEnum: string implements HasLabel
{
    case Automatic = 'automatic';

    case Panel = 'panel';

    case FullScreen = 'full_screen';

    public function getLabel(): string
    {
        return match ($this) {
            self::Automatic => (string) __('capell-layout-builder::form.opens_in_automatic'),
            self::Panel => (string) __('capell-layout-builder::form.opens_in_panel'),
            self::FullScreen => (string) __('capell-layout-builder::form.opens_in_full_screen'),
        };
    }
}
