<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Support\ContentRights;

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPicture;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\DefaultWidgetConfigurator;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\PageHeadline;
use Capell\LayoutBuilder\Support\StoredJson;
use Capell\LayoutBuilder\Support\Words\WordsByLanguage;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;

/**
 * Which of a widget's settings are its words, pictures and links. The panel offers these, a save writes these and Publish
 * lets these through for somebody who may edit content and not arrange layouts. What is not known here is not content.
 */
final class WidgetContentFields
{
    /**
     * Set this on a field, with `->meta('widget-main-choice', true)`, to keep it beside the page although it is a choice,
     * because the widget is nothing without it: which form a form widget shows, or which menu.
     */
    public const string MAIN_CHOICE = 'widget-main-choice';

    /** Set on a part that is no field and shows what the content field beside it is about, so it stays wherever that field stays. */
    public const string SHOWS_CONTENT = 'widget-shows-content';

    /** What any widget can say and show, beside its translations and its picture. */
    private const array GENERAL = [
        'actions', 'image_source', 'image_id', 'eyebrow', 'summary', 'primary_button_text', 'primary_button_url', 'secondary_button_text', 'secondary_button_url',
    ];

    /** A choice says how something is drawn or where it comes from. */
    private const array CHOICES = [Select::class, Checkbox::class, CheckboxList::class, Toggle::class, ToggleButtons::class, Radio::class, ColorPicker::class];

    /**
     * The places in `meta`, such as `heading` or `content.cards`. A list counts with all that its rows hold.
     *
     * @return list<string>
     */
    public static function pathsOf(Widget $widget): array
    {
        $names = self::namesIn(DefaultWidgetConfigurator::contentComponentsOf($widget));
        $paths = array_map(static fn (string $name): string => substr($name, 5), array_filter($names, static fn (string $name): bool => str_starts_with($name, 'meta.')));

        return array_values(array_unique([...self::GENERAL, ...$paths]));
    }

    /**
     * What is stored, with the content of this instead of its own.
     *
     * @param  array<array-key, mixed>  $stored
     * @param  array<array-key, mixed>  $changed
     * @return array<array-key, mixed>
     */
    public static function put(Widget $widget, array $stored, array $changed): array
    {
        foreach (self::pathsOf($widget) as $path) {
            if (Arr::has($changed, $path)) {
                Arr::set($stored, $path, Arr::get($changed, $path));
            } else {
                Arr::forget($stored, $path);
            }
        }

        return $stored;
    }

    /**
     * Whether nothing but content differs.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    public static function areAllThatDiffers(Widget $widget, array $before, array $after): bool
    {
        return StoredJson::same(self::withoutContent($widget, $before), self::withoutContent($widget, $after));
    }

    /** Leaves out of a widget's form what is not content. */
    public static function keepIn(Schema $schema, Widget $widget): Schema
    {
        $paths = array_map(static fn (string $path): string => 'meta.' . $path, self::pathsOf($widget));

        return self::holding($schema, self::contentAmong($schema->getComponents(withHidden: true), $paths));
    }

    /**
     * Leaves in a widget's form what belongs beside the page: its content, the rows and items in it, and the one choice that
     * makes it what it is. How it is drawn, and what only a developer needs, stands in the whole form.
     */
    public static function keepBesidePage(Schema $schema, Widget $widget): Schema
    {
        return self::holding($schema, self::contentAmong($schema->getComponents(withHidden: true), self::pathsBesidePage($widget), besidePage: true));
    }

    /**
     * The places of the fields beside the page, as the form names them.
     *
     * @return list<string>
     */
    public static function pathsBesidePage(Widget $widget): array
    {
        $own = array_filter(
            self::namesIn(DefaultWidgetConfigurator::contentComponentsOf($widget), withChoices: true),
            static fn (string $name): bool => str_starts_with($name, 'meta.'),
        );

        return array_values(array_unique([...array_map(static fn (string $path): string => 'meta.' . $path, self::pathsOf($widget)), ...$own]));
    }

    public static function isMainChoice(Component $component): bool
    {
        return $component->getMeta(self::MAIN_CHOICE) === true;
    }

    /**
     * Several groups of the form keep their fields in `meta`. While all of those are hidden, Filament leaves the whole of
     * `meta` out of what is saved, also the fields that stand elsewhere. One place for it that is never hidden keeps it.
     *
     * @param  list<Component>  $components
     */
    private static function holding(Schema $schema, array $components): Schema
    {
        return $schema->components($components === [] ? [] : [...$components, Group::make()->statePath('meta')]);
    }

    /**
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed>
     */
    private static function withoutContent(Widget $widget, array $meta): array
    {
        Arr::forget($meta, self::pathsOf($widget));

        // The words of a language stand two steps down, so what is left of a language without them is empty itself.
        if (is_array($meta[WordsByLanguage::KEY] ?? null) && array_filter(Arr::dot($meta[WordsByLanguage::KEY])) === []) {
            unset($meta[WordsByLanguage::KEY]);
        }

        // A part that held only content is not there when it is empty, and that is no difference.
        return array_filter($meta, static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @param  array<array-key, mixed>  $components
     * @param  list<string>  $paths
     * @return list<Component>
     */
    private static function contentAmong(array $components, array $paths, string $within = '', bool $besidePage = false): array
    {
        $kept = [];

        foreach ($components as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $path = trim($within . '.' . $component->getStatePath(isAbsolute: false), '.');

            $isContent = match (true) {
                $besidePage && (self::isMainChoice($component) || $component instanceof Repeater || $component instanceof View) => true,
                $component->getMeta(self::SHOWS_CONTENT) === true => true,
                $component instanceof RepeaterTabs => $path === 'translations',
                $component instanceof ImageSourcePicker => true,
                $component instanceof WidgetPicture => array_intersect(self::namesIn([$component]), $paths) !== [],
                $component instanceof Field => in_array($path, [...$paths, PageHeadline::FIELD, PageHeadline::SEEN_FIELD, PageHeadline::FORMATTED_FIELD, PageHeadline::FORMATTED_SEEN_FIELD], true),
                default => null,
            };

            if ($isContent === null) {
                $children = $component->getDefaultChildComponents();
                $children = self::contentAmong(is_array($children) ? $children : [], $paths, $path, $besidePage);

                if ($children !== []) {
                    $kept[] = $component->childComponents($children);
                }
            } elseif ($isContent) {
                $kept[] = $component;
            }
        }

        return $kept;
    }

    /**
     * @param  array<array-key, Component|Htmlable|string>  $components
     * @return list<string>
     */
    private static function namesIn(array $components, bool $withChoices = false): array
    {
        $names = [];

        foreach ($components as $component) {
            if ($component instanceof WidgetPicture) {
                // Where a picture is cut and what it is called belong to the picture.
                array_push($names, ...array_map(static fn (Field $field): string => $field->getName(), WidgetPart::fields([$component])));
            } elseif ($component instanceof Field) {
                if ($withChoices || ! array_any(self::CHOICES, static fn (string $choice): bool => $component instanceof $choice)) {
                    $names[] = $component->getName();
                }
            } elseif ($component instanceof Component && $component->getMeta(WidgetPart::PART) !== WidgetPart::LOOK) {
                $children = $component->getDefaultChildComponents();
                array_push($names, ...self::namesIn(is_array($children) ? $children : [], $withChoices));
            }
        }

        return $names;
    }
}
