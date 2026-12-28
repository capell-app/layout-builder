<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Components\Forms\TranslationsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\AssetsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPicture;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Lays a widget's form out for the visual editor's narrow panel: no tabs, but closed groups under each other, each with
 * a line saying what it holds now. What a person came for (a widget's own words) stays open at the top. Every field
 * stays, with its own state path and its own condition, so the form saves exactly what the wide one does.
 */
final class InspectorForm
{
    public static function arrange(Schema $schema): Schema
    {
        $open = [];
        $groups = [];
        $ownLook = [];
        $look = [];
        $advanced = [];

        $components = $schema->getComponents(withHidden: true);
        // A widget that sorts its own fields has one for all that it draws, so the general ones are not for it.
        $ownParts = array_map(static fn (WidgetPart $part): mixed => $part->getMeta(WidgetPart::PART), array_filter($components, static fn (mixed $component): bool => $component instanceof WidgetPart));
        $hasAllItsOwn = $ownParts !== [];
        $drawsPicture = ! $hasAllItsOwn || in_array(WidgetPart::GENERAL_PICTURE, $ownParts, true);

        $general = array_find($components, static fn (mixed $component): bool => $component instanceof WidgetPart && $component->getMeta(WidgetPart::PART) === WidgetPart::GENERAL_PICTURE);
        $otherwise = $general instanceof WidgetPart ? $general->getMeta(WidgetPart::OTHERWISE) : null;

        foreach ($components as $component) {
            if ($component instanceof WidgetPart) {
                match ($component->getMeta(WidgetPart::PART)) {
                    WidgetPart::GENERAL_PICTURE => null,
                    WidgetPart::LOOK => array_push($ownLook, ...self::children($component)),
                    default => $groups[] = InspectorGroup::from($component, self::heading($component), static fn (InspectorGroup $group): string => InspectorGroupValue::held($group)),
                };

                continue;
            }

            $parts = match (true) {
                $component instanceof Tabs => $component->isHidden() ? [] : self::children($component),
                $component instanceof Section && $component->isCollapsible() => [$component],
                default => null,
            };

            if ($component instanceof TranslationsRepeater && ! InspectorGroupValue::hasWords($schema->getRecord())) {
                $groups[] = InspectorGroup::make(__('capell-layout-builder::generic.inspector_words'))
                    ->schema([$component->hiddenLabel()])
                    ->value((string) __('capell-admin::generic.none'));

                continue;
            }

            if ($parts === null) {
                $open[] = $component;

                continue;
            }

            foreach ($parts as $part) {
                if (! $part instanceof Component) {
                    $open[] = $part;

                    continue;
                }

                match ($part->getMeta(WidgetAdvancedTab::PART)) {
                    WidgetAdvancedTab::STYLE => array_push($look, ...self::children($part)),
                    WidgetAdvancedTab::ADVANCED => array_push($advanced, ...self::children($part)),
                    default => self::sort($part, $groups, $advanced, $hasAllItsOwn, $drawsPicture, self::ownPicture($open), is_string($otherwise) ? $otherwise : null),
                };
            }
        }

        if ($ownLook !== [] || $look !== []) {
            $groups[] = InspectorGroup::make(__('capell-layout-builder::generic.inspector_look'))
                ->schema([
                    ...$ownLook,
                    ...array_map(self::lookGroup(...), array_filter($look, static fn (Htmlable|string $part): bool => $part instanceof Section)),
                ])
                ->value(static fn (InspectorGroup $component): string => InspectorGroupValue::look($component));
        }

        if ($advanced !== []) {
            $groups[] = InspectorGroup::make(__('capell-layout-builder::tab.advanced'))
                ->schema($advanced)
                ->value(static fn (InspectorGroup $component): ?string => InspectorGroupValue::widgetType($component));
        }

        return InspectorFields::fit($schema->columns(1)->components([...$open, ...$groups]));
    }

    /**
     * The picture among the widget's own fields.
     *
     * @param  list<Htmlable|string>  $open
     */
    private static function ownPicture(array $open): ?WidgetPicture
    {
        return array_find($open, static fn (Htmlable|string $component): bool => $component instanceof WidgetPicture);
    }

    /**
     * One part becomes one group. The widget's name, key, type and dates go to Advanced, wherever a form puts them. The
     * general picture and buttons of a widget with its own are there only while they hold something.
     *
     * @param  list<InspectorGroup>  $groups
     * @param  list<Htmlable|string>  $advanced
     */
    private static function sort(Component $part, array &$groups, array &$advanced, bool $hasAllItsOwn, bool $drawsPicture, ?WidgetPicture $ownPicture, ?string $otherwise): void
    {
        $rest = [];

        foreach (self::children($part) as $child) {
            if ($child instanceof Component && $child->getMeta(SettingsSchema::IDENTITY) === true) {
                $advanced[] = $child;
            } elseif ($child instanceof ImageSourcePicker && $ownPicture instanceof WidgetPicture) {
                $ownPicture->withMore($child->compact()->visible(static fn (Component $component): bool => InspectorGroupValue::hasPicture($component->getRecord())));
            } elseif ($child instanceof ImageSourcePicker) {
                $groups[] = InspectorGroup::make(__('capell-layout-builder::generic.inspector_picture'))
                    ->schema($otherwise === null ? [$child->compact()] : PictureFromElsewhere::with($child->compact(), $otherwise))
                    ->value(static fn (InspectorGroup $component): string => InspectorGroupValue::picture($component, $otherwise))
                    ->visible(static fn (InspectorGroup $component): bool => $drawsPicture || InspectorGroupValue::hasPicture($component->getRecord()));
            } else {
                $rest[] = $child;
            }
        }

        if ($rest === []) {
            return;
        }

        $first = count($rest) === 1 ? $rest[0] : null;

        if ($hasAllItsOwn && $first instanceof ActionsRepeater) {
            $part->visible(static fn (Component $component): bool => filled(data_get($component->getRecord(), 'meta.actions')));
        }

        $groups[] = InspectorGroup::from(
            $part,
            match (true) {
                $first instanceof ActionsRepeater => (string) __('capell-layout-builder::generic.inspector_buttons'),
                $first instanceof AssetsRepeater => (string) __('capell-layout-builder::generic.inspector_shared_items'),
                default => self::heading($part),
            },
            match (true) {
                $first instanceof ActionsRepeater => static fn (InspectorGroup $component): string => InspectorGroupValue::buttons($component),
                $first instanceof AssetsRepeater => static fn (): string => InspectorGroupValue::items($first),
                default => static fn (InspectorGroup $component): string => InspectorGroupValue::of($component),
            },
        )->schema($rest);
    }

    private static function lookGroup(Section $part): InspectorGroup
    {
        $isBackground = self::heading($part) === __('capell-layout-builder::tab.background');

        return InspectorGroup::from(
            $part,
            self::heading($part),
            static fn (InspectorGroup $component): string => $isBackground
                ? InspectorGroupValue::background($component)
                : InspectorGroupValue::of($component, (string) __('capell-layout-builder::form.theme_default')),
        );
    }

    /** @return list<Htmlable|string> */
    private static function children(Component $component): array
    {
        $children = $component->getDefaultChildComponents();

        return is_array($children)
            ? array_values(array_filter($children, static fn (mixed $child): bool => $child instanceof Htmlable || is_string($child)))
            : [];
    }

    private static function heading(Component $part): string
    {
        $heading = match (true) {
            $part instanceof Tab => $part->getLabel(),
            $part instanceof Section => $part->getHeading(),
            default => null,
        };

        return $heading instanceof Htmlable ? trim(strip_tags($heading->toHtml())) : (string) $heading;
    }
}
