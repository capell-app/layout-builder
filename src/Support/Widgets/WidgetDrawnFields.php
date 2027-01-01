<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\Widgets;

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\LayoutBuilder\Enums\WidgetGeneralFieldEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroupValue;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Takes the general fields that change nothing on the page out of a widget's form. A field that already holds something
 * stays: a theme's own view may draw it, and what somebody typed never goes out of sight without a trace.
 */
final class WidgetDrawnFields
{
    public static function keep(Schema $schema, Widget $widget): Schema
    {
        $component = $widget->getMetaComponent() ?? config('capell-layout-builder.default_widget');
        $draws = resolve(WidgetPickerCopyRegistry::class)->drawnBy(is_string($component) ? $component : null);

        // A widget that does not say what it draws keeps every field.
        if ($draws === null) {
            return $schema;
        }

        $unused = array_filter(
            WidgetGeneralFieldEnum::cases(),
            static fn (WidgetGeneralFieldEnum $field): bool => ! in_array($field, $draws, true) && ! self::holds($widget, $field),
        );

        return $unused === [] ? $schema : $schema->components(self::without($schema->getComponents(withHidden: true), $unused));
    }

    private static function holds(Widget $widget, WidgetGeneralFieldEnum $field): bool
    {
        return match ($field) {
            WidgetGeneralFieldEnum::Words => self::hasTypedWords($widget),
            WidgetGeneralFieldEnum::Buttons => filled($widget->getMeta('actions')),
            WidgetGeneralFieldEnum::Picture => InspectorGroupValue::hasPicture($widget),
        };
    }

    private static function hasTypedWords(Widget $widget): bool
    {
        $translations = $widget->loadMissing('translations')->getRelation('translations');

        return $translations instanceof Collection
            && $translations->contains(static fn (Model $words): bool => filled($words->getAttribute('title')) || filled($words->getAttribute('content')));
    }

    /**
     * @param  array<array-key, mixed>  $components
     * @param  array<int, WidgetGeneralFieldEnum>  $unused
     * @return list<Component|Action|ActionGroup|Htmlable|string>
     */
    private static function without(array $components, array $unused): array
    {
        $kept = [];

        foreach ($components as $component) {
            if (! $component instanceof Component) {
                if ($component instanceof Action || $component instanceof ActionGroup || $component instanceof Htmlable || is_string($component)) {
                    $kept[] = $component;
                }

                continue;
            }

            $field = match (true) {
                $component instanceof TranslationsRepeater => WidgetGeneralFieldEnum::Words,
                $component instanceof ActionsRepeater && $component->getName() === 'actions' => WidgetGeneralFieldEnum::Buttons,
                $component instanceof ImageSourcePicker => WidgetGeneralFieldEnum::Picture,
                default => null,
            };

            if ($field !== null) {
                if (! in_array($field, $unused, true)) {
                    $kept[] = $component;
                }

                continue;
            }

            // What a widget asks for itself stays as it is: a list of rows works out its fields from what is stored in it.
            if ($component instanceof Field || $component instanceof WidgetPart) {
                $kept[] = $component;

                continue;
            }

            $children = $component->getDefaultChildComponents();

            if (is_array($children) && $children !== []) {
                $rest = self::without($children, $unused);

                // A tab or a box that held nothing else goes with it.
                if ($rest === []) {
                    continue;
                }

                $component->childComponents($rest);
            }

            $kept[] = $component;
        }

        return $kept;
    }
}
