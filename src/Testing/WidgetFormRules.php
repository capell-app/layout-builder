<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Testing;

use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroup;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPicture;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;

/**
 * What the form of a widget has to keep to in the visual editor's panel. A package with widgets of its own calls it in
 * a test, with the editor open on each of them.
 */
final class WidgetFormRules
{
    /** @return list<string> what is wrong with the form of the open widget, in words; nothing when it is right */
    public static function broken(mixed $editor): array
    {
        $panel = $editor instanceof LayoutBuilder && $editor->inspectorWidgetData !== null ? $editor->getSchema('inspectorWidgetForm') : null;

        // An open form may be empty: a widget that shows the page's own text has nothing to change beside the page.
        if (! $panel instanceof Schema) {
            return ['No form is open'];
        }

        $names = [];
        $labels = [];
        self::read($panel->getComponents(), [], $names, $labels);

        $inSight = array_values(array_filter($labels, static fn (array $label): bool => $label['in'] === []));
        $broken = [];

        if (count($inSight) > WidgetPart::MOST_IN_SIGHT) {
            $broken[] = count($inSight) . ' fields in sight, at most ' . WidgetPart::MOST_IN_SIGHT . ': ' . implode(', ', array_column($inSight, 'label'));
        }

        foreach (array_keys(array_filter(array_count_values($names), static fn (int $times): bool => $times > 1)) as $name) {
            $broken[] = 'Two groups named "' . $name . '"';
        }

        foreach ($labels as $label) {
            if (in_array($label['label'], $names, true) && ! in_array($label['label'], $label['in'], true)) {
                $broken[] = 'A field and a group named "' . $label['label'] . '"';
            }
        }

        return array_values(array_unique($broken));
    }

    /**
     * @param  array<array-key, mixed>  $components
     * @param  list<string>  $in  the groups around these components
     * @param  list<string>  $names  every group
     * @param  list<array{label: string, in: list<string>}>  $labels  every field, but not the ones in a row of a list
     */
    private static function read(array $components, array $in, array &$names, array &$labels): void
    {
        foreach ($components as $component) {
            if (! $component instanceof Component || $component instanceof Hidden) {
                continue;
            }

            if ($component instanceof InspectorGroup) {
                $name = self::text($component->getHeading());
                $names[] = $name;
                self::read(self::visible($component->getChildSchema()), [...$in, $name], $names, $labels);
            } elseif ($component instanceof WidgetPicture) {
                $more = [...$in, (string) __('capell-layout-builder::generic.more_about_picture')];
                self::read(self::visible($component->uploadSchema()), $in, $names, $labels);
                self::read(self::visible($component->descriptionSchema()), $component->descriptionIsInSight() ? $in : $more, $names, $labels);
                self::read(self::visible($component->moreSchema()), $more, $names, $labels);
            } elseif ($component instanceof RepeaterTabs) {
                // One language is in front, and all of its fields are.
                self::read(self::visible(Arr::first($component->getItems())), $in, $names, $labels);
            } elseif ($component instanceof Field) {
                $labels[] = ['label' => self::text($component->getLabel()), 'in' => $in];
            } else {
                self::read(self::visible($component->getChildSchema()), $in, $names, $labels);
            }
        }
    }

    /** @return array<array-key, mixed> */
    private static function visible(?Schema $schema): array
    {
        return $schema?->getComponents() ?? [];
    }

    private static function text(mixed $words): string
    {
        return trim(strip_tags($words instanceof Htmlable ? $words->toHtml() : (is_scalar($words) ? (string) $words : '')));
    }
}
