<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab;

use Filament\Schemas\Components\Section;

/**
 * A widget tab about looks rather than content, such as spacing, width or background.
 * A tab list passed through WidgetAdvancedTab::fold() shows these parts as collapsed
 * sections of one Style tab, so a widget form opens on its content.
 */
class StylePartTab extends AdvancedPartTab
{
    public function toStyleSection(): Section
    {
        return $this->toAdvancedSection()
            ->collapsible()
            ->collapsed();
    }
}
