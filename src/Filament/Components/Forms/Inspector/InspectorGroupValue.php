<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use BackedEnum;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\AssetsRepeater;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Capell\LayoutBuilder\Support\WidgetSwitches;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

/**
 * The line on a closed group. It reads what is stored, not what the form shows: a switch with nothing stored shows as
 * the page behaves, which is not something anyone set.
 */
final class InspectorGroupValue
{
    private const int SHOWN = 2;

    /** What was set in the group, such as "Space inside: Large", or the words for "nothing was". */
    public static function of(Section $group, ?string $whenUnset = null): string
    {
        return self::sentence(self::changes($group)) ?? $whenUnset ?? (string) __('capell-layout-builder::generic.inspector_standard');
    }

    /** What was chosen in the group, then what else was set in it, with the background, whose picture is stored outside `meta`. */
    public static function look(Section $group): string
    {
        $own = self::ownFields($group);
        // How a background picture lies says nothing by itself. The background is named as a whole, below.
        $look = array_values(array_filter($own, static fn (Field $field): bool => ! str_starts_with($field->getName(), 'background_')));
        $changes = [...self::choices($look), ...self::changes($group, $own)];
        $background = self::backgroundKind(self::stored($group));

        if ($background !== null) {
            $changes[] = __('capell-layout-builder::tab.background') . ': ' . $background;
        }

        return self::sentence($changes) ?? (string) __('capell-layout-builder::generic.inspector_standard');
    }

    /** What a part of the widget holds: how many rows, or else the words typed in it, as the form shows them now. */
    public static function held(Section $group, string $whenEmpty = 'inspector_nothing_yet'): string
    {
        $fields = self::ownFields($group);

        foreach ($fields as $field) {
            $rows = $field instanceof Repeater ? $field->getRawState() : null;

            if (is_array($rows) && $rows !== []) {
                return trans_choice('capell-layout-builder::generic.inspector_row_count', count($rows), ['count' => count($rows)]);
            }
        }

        return self::sentence(self::choices($fields)) ?? (string) __('capell-layout-builder::generic.' . $whenEmpty);
    }

    /** @param  string|null  $otherwise  the name in `meta` of the address that the page shows while no picture is chosen */
    public static function picture(Section $group, ?string $otherwise = null): string
    {
        return (string) match (true) {
            self::hasPicture(self::stored($group)) => __('capell-layout-builder::generic.inspector_set'),
            PictureFromElsewhere::address(self::stored($group), $otherwise) !== null => __('capell-layout-builder::generic.inspector_picture_from_design'),
            default => __('capell-layout-builder::generic.inspector_no_picture'),
        };
    }

    /**
     * The settings that are changed and stand in none of these places, so the panel can say that they are there.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function changedOutside(Schema $form, array $paths): array
    {
        $root = $form->getStatePath();
        $shown = array_filter(
            $form->getFlatFields(withHidden: true),
            static fn (Field $field): bool => WidgetContentFields::isMainChoice($field)
                || array_any($paths, static fn (string $path): bool => Str::is([$root . '.' . $path, $root . '.' . $path . '.*'], (string) $field->getStatePath())),
        );
        $changes = self::changes($form, array_values($shown));
        $background = self::backgroundKind($form->getRecord());

        return $background === null ? $changes : [...$changes, __('capell-layout-builder::tab.background') . ': ' . $background];
    }

    /** Whether the picture that any widget can have is set. */
    public static function hasPicture(mixed $record): bool
    {
        // The source alone, such as "media", is only where a picture would come from.
        $source = data_get($record, 'meta.image_source');

        return (is_array($source) && filled(array_filter(Arr::except($source, 'type'))))
            || filled(data_get($record, 'meta.image_id'))
            || ($record instanceof HasMedia && $record->hasMedia(MediaCollectionEnum::Image->value));
    }

    /** Whether the widget has words of its own stored, in any language. */
    public static function hasWords(mixed $record): bool
    {
        $words = $record instanceof Widget ? $record->getRelationValue('translations') : null;

        return $words instanceof Collection && $words->isNotEmpty();
    }

    public static function buttons(Section $group): string
    {
        $buttons = data_get(self::stored($group), 'meta.actions');
        $buttons = is_array($buttons) ? array_values(array_filter($buttons, is_array(...))) : [];

        if ($buttons === []) {
            return (string) __('capell-layout-builder::generic.inspector_no_buttons');
        }

        $labels = array_filter(Arr::pluck($buttons, 'label'), static fn (mixed $label): bool => is_string($label) && $label !== '');

        return count($labels) === count($buttons)
            ? (string) self::sentence(array_values($labels))
            : trans_choice('capell-layout-builder::generic.inspector_button_count', count($buttons), ['count' => count($buttons)]);
    }

    public static function items(AssetsRepeater $items): string
    {
        $state = $items->getRawState();
        $count = count(is_countable($state) ? $state : []);

        return trans_choice('capell-layout-builder::generic.inspector_item_count', $count, ['count' => $count]);
    }

    private static function backgroundKind(mixed $stored): ?string
    {
        $colour = filled(data_get($stored, 'meta.background_color'));
        $picture = filled(data_get($stored, 'meta.background_image_id')) || ($stored instanceof HasMedia
            ? $stored->hasMedia(MediaCollectionEnum::BackgroundImage->value)
            : filled(data_get($stored, 'background_image')));

        return match (true) {
            $colour && $picture => (string) __('capell-layout-builder::form.background_mode_color_image'),
            $colour => (string) __('capell-layout-builder::form.background_mode_color'),
            $picture => (string) __('capell-layout-builder::form.background_mode_image'),
            default => null,
        };
    }

    /**
     * The fields that stand in the group itself, also side by side, and not in a group inside it.
     *
     * @return list<Field>
     */
    private static function ownFields(Component $part): array
    {
        $fields = [];

        foreach ($part->getChildSchemas() as $schema) {
            foreach ($schema->getComponents() as $component) {
                if ($component instanceof Field) {
                    $fields[] = $component;
                } elseif ($component instanceof Component && ! $component instanceof InspectorGroup) {
                    array_push($fields, ...self::ownFields($component));
                }
            }
        }

        return $fields;
    }

    /**
     * What is chosen or typed in these fields. A choice that nobody made is named too, by what applies then.
     *
     * @param  list<Field>  $fields
     * @return list<string>
     */
    private static function choices(array $fields): array
    {
        $chosen = [];
        $typed = [];

        foreach ($fields as $field) {
            $value = $field->getRawState();

            if ($field instanceof Hidden || $field instanceof Repeater) {
                continue;
            }

            if ($field instanceof Select || $field instanceof ToggleButtons) {
                $value = blank($value) ? $field->getDefaultState() : $value;
                $chosen[] = filled($value)
                    ? self::optionLabels($field->getOptions(), $value) ?? (is_scalar($value) ? (string) $value : '')
                    : self::whenUnset($field);
            } elseif ($field instanceof Toggle || $field instanceof Checkbox) {
                $typed[] = (bool) $value ? self::text($field->getLabel()) : '';
            } else {
                $typed[] = is_scalar($value) ? Str::limit(trim((string) $value), 24) : '';
            }
        }

        return array_values(array_filter([...$chosen, ...$typed], static fn (string $words): bool => $words !== ''));
    }

    /** What applies while nobody chose. "Select an option" is only Filament's prompt to choose, so it says nothing. */
    private static function whenUnset(Select|ToggleButtons $field): string
    {
        $placeholder = $field instanceof Select ? $field->getPlaceholder() : null;

        return $placeholder === __('filament-forms::components.select.placeholder') ? '' : self::text($placeholder);
    }

    /**
     * The options stored in `meta` that differ from what applies while nothing is stored.
     *
     * @param  list<Field>  $without  fields that are named in another way
     * @return list<string>
     */
    private static function changes(Section|Schema $group, array $without = []): array
    {
        $stored = $group instanceof Schema ? $group->getRecord() : self::stored($group);
        $root = $group instanceof Schema ? $group->getStatePath() : $group->getRootContainer()->getStatePath();
        $whileUnset = $stored instanceof Widget ? WidgetSwitches::whileUnset($stored) : [];
        $changes = [];

        foreach (($group instanceof Schema ? $group : $group->getChildSchema())?->getFlatFields() ?? [] as $field) {
            $path = Str::after((string) $field->getStatePath(), $root . '.');

            if (in_array($field, $without, true)) {
                continue;
            }

            // A repeater or builder is a wrapper: its own value says nothing about what was changed inside it.
            if ($field instanceof Hidden || $field instanceof Repeater || $field instanceof Builder
                || ! str_starts_with($path, 'meta.') || str_starts_with($path, 'meta.background_')) {
                continue;
            }

            $value = data_get($stored, $path);
            $default = $whileUnset[Str::after($path, 'meta.')] ?? $field->getDefaultState();
            $default = $default instanceof BackedEnum ? $default->value : $default;

            if (blank($value) || $value === $default || ($value === false && $default === null)) {
                continue;
            }

            $changes[] = self::change($field, $value);
        }

        return array_values(array_unique(array_filter($changes)));
    }

    private static function change(Field $field, mixed $value): string
    {
        $label = self::text($field->getLabel());

        if ($field instanceof Checkbox || $field instanceof Toggle) {
            return $value === false ? (string) __('capell-layout-builder::generic.inspector_off', ['option' => $label]) : $label;
        }

        $chosen = match (true) {
            // A list fetched for searching, or from a relationship, would be loaded just to name one entry.
            $field instanceof Select => $field->isSearchable() || $field->hasRelationship() ? null : self::optionLabels($field->getOptions(), $value),
            $field instanceof ToggleButtons, $field instanceof CheckboxList => self::optionLabels($field->getOptions(), $value),
            $field instanceof TextInput && is_scalar($value) => Str::limit((string) $value, 24),
            default => null,
        };

        if ($chosen === null) {
            return (string) __('capell-layout-builder::generic.inspector_changed', ['option' => $label]);
        }

        return $field instanceof CheckboxList ? $chosen : $label . ': ' . $chosen;
    }

    /** @param array<array-key, mixed> $options */
    private static function optionLabels(array $options, mixed $value): ?string
    {
        $options = Arr::mapWithKeys($options, static fn (mixed $label, int|string $key): array => is_array($label) ? $label : [$key => $label]);
        $labels = [];

        foreach (Arr::wrap($value) as $key) {
            $label = is_string($key) || is_int($key) ? ($options[$key] ?? null) : null;

            if ($label === null) {
                return null;
            }

            $labels[] = self::text($label);
        }

        return implode(', ', $labels);
    }

    /** @param list<string> $changes */
    private static function sentence(array $changes): ?string
    {
        if ($changes === []) {
            return null;
        }

        $more = count($changes) - self::SHOWN;
        $shown = implode(', ', array_slice($changes, 0, self::SHOWN));

        return $more > 0 ? (string) __('capell-layout-builder::generic.inspector_more_set', ['settings' => $shown, 'count' => $more]) : $shown;
    }

    private static function text(mixed $label): string
    {
        return trim(strip_tags($label instanceof Htmlable ? $label->toHtml() : (is_scalar($label) ? (string) $label : '')));
    }

    /** The widget as it is stored. An area is part of its layout, so there it is what the form was opened with. */
    private static function stored(Section $group): mixed
    {
        $record = $group->getRecord();

        return $record instanceof Widget ? $record : $group->getRootContainer()->getRawState();
    }
}
