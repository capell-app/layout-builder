<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageTypeEnum;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Livewire\Component as LivewireComponent;

/**
 * Says where a widget's own fields belong, for a widget with more than a few of them.
 *
 * A field that is given as it is stays in sight: keep those to what the widget says and shows, in the order of the
 * page, and to {@see self::MOST_IN_SIGHT}. `look()` holds how it is drawn, and joins the panel's one Look group.
 * `group()` holds a part that only some styles or pages use. Both are closed at first, with a line on what they hold.
 */
final class WidgetPart extends Section
{
    /** Names what a part is, for a layout that shows the parts in its own way. */
    public const string PART = 'widget-part';

    public const string LOOK = 'look';

    public const string GROUP = 'group';

    public const string LANGUAGE = 'language';

    public const string GENERAL_PICTURE = 'general-picture';

    /** Names the stored address of the picture that a widget draws while nobody chose one for it. */
    public const string OTHERWISE = 'widget-picture-otherwise';

    /** How many fields a widget's form may show at first. */
    public const int MOST_IN_SIGHT = 6;

    /** How the widget is drawn: its style, its colours, and the small things that only belong to a style. */
    public static function look(Component ...$fields): self
    {
        return self::closed((string) __('capell-layout-builder::generic.inspector_look'), array_values($fields), self::LOOK);
    }

    /**
     * A part with a name of its own. With a condition it is there only while that is true, or while it holds something:
     * what somebody typed never goes out of sight without a trace.
     *
     * @param  list<Component>  $fields
     */
    public static function group(string $name, array $fields, ?Closure $when = null): self
    {
        $part = self::closed($name, $fields, self::GROUP);

        return $when instanceof Closure ? self::onlyWhen($part, $when) : $part;
    }

    /**
     * The same words in another language of the site.
     *
     * @param  list<Component>  $fields
     */
    public static function language(string $name, array $fields): self
    {
        return self::closed($name, $fields, self::LANGUAGE);
    }

    /**
     * Shows a field, or a part, only while the condition is true or something is stored or typed in it.
     *
     * @template TComponent of Component
     *
     * @param  TComponent  $component
     * @return TComponent
     */
    public static function onlyWhen(Component $component, Closure $when): Component
    {
        // A choice is not something that somebody typed, and a form may store the usual one by itself.
        $typed = array_filter(self::fields([$component]), static fn (Field $field): bool => ! $field instanceof Select && ! $field instanceof Checkbox && ! $field instanceof Toggle);
        $names = array_values(array_map(static fn (Field $field): string => $field->getName(), $typed));

        return $component->visible(static fn (Component $component): bool => (bool) $component->evaluate($when) || self::holds($component, $names));
    }

    /**
     * Says that the widget draws the picture that any widget can have, so the panel keeps offering it. A widget that
     * uses parts and does not say so is taken to draw only what it has a field for.
     *
     * @param  string|null  $otherwise  the name in `meta` of the address that the widget draws while it has no picture of its own
     */
    public static function drawsGeneralPicture(?string $otherwise = null): self
    {
        return self::closed('', [], self::GENERAL_PICTURE)->meta(self::OTHERWISE, $otherwise)->hidden();
    }

    /** For a part that leads to the page above. The home page has none. A widget's own screen belongs to no page, so it is there too. */
    public static function belowHomePage(): Closure
    {
        return static function (LivewireComponent $livewire): bool {
            $page = $livewire instanceof LayoutBuilder && $livewire->inPageContext() ? $livewire->pageContext() : null;

            return ! $page instanceof Pageable || data_get($page->getRelationValue('blueprint'), 'key') !== PageTypeEnum::Home->value;
        };
    }

    /**
     * The fields among these components and inside their grids and parts, but not the ones inside a row of a list.
     *
     * @param  array<array-key, mixed>  $components
     * @return list<Field>
     */
    public static function fields(array $components): array
    {
        $fields = [];

        foreach ($components as $component) {
            if ($component instanceof Field) {
                $fields[] = $component;
            } elseif ($component instanceof WidgetPicture) {
                array_push($fields, ...self::fields($component->allComponents()));
            } elseif ($component instanceof Component) {
                $children = $component->getDefaultChildComponents();
                array_push($fields, ...self::fields(is_array($children) ? $children : []));
            }
        }

        return $fields;
    }

    /** @param  list<string>  $names */
    private static function holds(Component $component, array $names): bool
    {
        $get = $component->makeGetUtility();
        $stored = $component->getRecord();

        return array_any($names, static fn (string $name): bool => filled($get($name)) || filled(data_get($stored, $name)));
    }

    /** @param  list<Component>  $fields */
    private static function closed(string $name, array $fields, string $part): self
    {
        return self::make($name)
            ->meta(self::PART, $part)
            ->schema($fields)
            ->collapsible()
            ->collapsed();
    }
}
