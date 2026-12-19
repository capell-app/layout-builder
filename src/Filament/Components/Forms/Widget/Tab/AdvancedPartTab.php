<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab;

use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * A widget tab that people rarely need, such as Rendering or Admin. A tab list passed
 * through WidgetAdvancedTab::fold() shows these parts as sections of one Advanced tab.
 */
class AdvancedPartTab extends Tab
{
    /**
     * The same fields as a section without a card, read before the tab joins a form. A hidden or
     * visible condition carries across; a section has no badge, and no Advanced part sets one.
     */
    public function toAdvancedSection(): Section
    {
        $section = Section::make($this->getLabel())
            ->statePath($this->getStatePath(isAbsolute: false))
            ->contained(false)
            ->hidden($this->isHidden)
            ->schema($this->getDefaultChildComponents());

        foreach ($this->columns ?? [] as $breakpoint => $columns) {
            if (is_string($breakpoint)) {
                $section->columns([$breakpoint => $columns]);
            }
        }

        return $section;
    }
}
