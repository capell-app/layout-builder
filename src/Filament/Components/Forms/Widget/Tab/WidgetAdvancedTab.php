<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab;

use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;

/**
 * Puts the look-only widget tabs (spacing, width, appearance, background) behind one
 * Style tab of collapsed sections, and the rarely used ones (Rendering and Admin)
 * behind one Advanced tab, last.
 */
final class WidgetAdvancedTab
{
    /** Names what a folded tab holds, for a layout that shows the parts without tabs. */
    public const string PART = 'widget-form-part';

    public const string STYLE = 'style';

    public const string ADVANCED = 'advanced';

    /** Fields for a hero, which most widgets never use. */
    public const string HERO = 'hero';

    /**
     * Folds the Advanced parts of an already built tab set.
     */
    public static function apply(Tabs $tabs): Tabs
    {
        $children = $tabs->getDefaultChildComponents();

        return is_array($children) ? $tabs->tabs(self::fold($children)) : $tabs;
    }

    /**
     * @param  array<int, mixed>  $tabs
     * @return array<int, Tab>
     */
    public static function fold(array $tabs): array
    {
        $kept = [];
        $styleSections = [];
        $sections = [];

        foreach ($tabs as $tab) {
            if (! $tab instanceof Tab) {
                continue;
            }

            if ($tab instanceof StylePartTab) {
                $styleSections[] = $tab->toStyleSection();

                continue;
            }

            if (! $tab instanceof AdvancedPartTab) {
                $kept[] = $tab;

                continue;
            }

            // The Advanced tab is already a card, so each part draws no card of its own.
            $sections[] = $tab->toAdvancedSection();
        }

        if ($styleSections !== []) {
            $kept[] = Tab::make(__('capell-layout-builder::tab.style'))
                ->icon(Heroicon::OutlinedSwatch)
                ->meta(self::PART, self::STYLE)
                ->schema($styleSections);
        }

        if ($sections === []) {
            return $kept;
        }

        return [
            ...$kept,
            Tab::make(__('capell-layout-builder::tab.advanced'))
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->meta(self::PART, self::ADVANCED)
                ->schema($sections),
        ];
    }
}
