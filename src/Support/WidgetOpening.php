<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support;

use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Enums\WidgetOpeningEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;

/**
 * Whether a click on a widget opens the panel beside the page or the whole form over it. The choice on the widget's type
 * comes first: a package can set it on the types it ships, and an administrator can change it. Without one, a widget with
 * rows or with more than a few fields of its own opens full screen.
 */
final class WidgetOpening
{
    /** Where a widget's type keeps that choice, in its admin settings. */
    public const string ADMIN_KEY = 'opens_in';

    /** How many fields of its own a widget may have and still open in the panel. */
    public const int MOST_IN_PANEL = 5;

    /** @param Schema $form The widget's whole form, as the full-screen edit shows it. */
    public static function isFullScreen(Widget $widget, Schema $form): bool
    {
        $chosen = self::chosen($widget);

        if ($chosen !== WidgetOpeningEnum::Automatic) {
            return $chosen === WidgetOpeningEnum::FullScreen;
        }

        return self::weigh($form->getComponents()) > self::MOST_IN_PANEL;
    }

    private static function chosen(Widget $widget): WidgetOpeningEnum
    {
        $blueprint = $widget->loadMissing('blueprint')->getRelation('blueprint');
        $stored = $blueprint instanceof Blueprint ? $blueprint->admin[self::ADMIN_KEY] ?? null : null;

        return (is_string($stored) ? WidgetOpeningEnum::tryFrom($stored) : null) ?? WidgetOpeningEnum::Automatic;
    }

    /**
     * Counts the fields a person comes for. How the widget looks, its key and its developer settings are left out: every
     * widget has them. A list of rows counts as too many at once.
     *
     * @param  array<array-key, mixed>  $components
     */
    private static function weigh(array $components): int
    {
        $weight = 0;

        foreach ($components as $component) {
            if (! $component instanceof Component || $component->getMeta(WidgetAdvancedTab::PART) !== null || $component->getMeta(SettingsSchema::IDENTITY) === true) {
                continue;
            }

            if (($component instanceof Repeater && ! $component instanceof TranslationsRepeater) || $component instanceof Builder) {
                return self::MOST_IN_PANEL + 1;
            }

            if ($component instanceof TranslationsRepeater) {
                // The same fields once per language: one language tells how many there are.
                $language = array_values($component->getChildSchemas())[0] ?? null;
                $weight += $language instanceof Schema ? self::weigh($language->getComponents()) : 1;

                continue;
            }

            if ($component instanceof Field && ! $component instanceof Hidden) {
                $weight++;

                continue;
            }

            foreach ($component->getChildSchemas() as $children) {
                $weight += self::weigh($children->getComponents());
            }
        }

        return $weight;
    }
}
