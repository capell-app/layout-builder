<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Inspector;

use Capell\Admin\Filament\Components\Forms\RepeaterTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Makes the wide form's fields fit the visual editor's narrow panel: the language is chosen in one slim row, a list
 * shows one line for each of its rows, and a text field's toolbar is one row. What the fields store stays the same.
 */
final class InspectorFields
{
    /** The class that the panel's styles look for on a list. */
    public const string ROWS = 'layout-builder-inspector-rows';

    private const string FITTED = 'layoutBuilderInspectorFitted';

    /** @var list<string> What stays on the toolbar; every other tool goes behind More. */
    private const array TOOLBAR = ['bold', 'italic', 'link'];

    public static function fit(Schema $schema): Schema
    {
        self::fitAll($schema->getComponents(withHidden: true));

        return $schema;
    }

    /** @param  array<array-key, mixed>  $components */
    private static function fitAll(array $components): void
    {
        foreach ($components as $component) {
            if (! $component instanceof Component || $component->getMeta(self::FITTED) === true) {
                continue;
            }

            $component->meta(self::FITTED, true);

            match (true) {
                $component instanceof RepeaterTabs => $component->view('capell-layout-builder::filament.components.inspector-translations'),
                $component instanceof Repeater, $component instanceof Builder => self::fitRows($component),
                $component instanceof RichEditor => self::fitToolbar($component),
                default => null,
            };

            self::fitChildren($component);
        }
    }

    /**
     * Fields that a function gives are fitted when the form asks for them. Before that, the function may need a form
     * that is not there yet.
     */
    private static function fitChildren(Component $component): void
    {
        $children = self::setting($component, Component::class, 'childComponents');
        $children = is_array($children) ? ($children['default'] ?? []) : [];

        if (is_array($children)) {
            self::fitAll($children);
        }

        if ($children instanceof Closure) {
            $component->childComponents(static function (Component $component) use ($children): mixed {
                $fields = $component->evaluate($children);

                if (is_array($fields)) {
                    self::fitAll($fields);
                }

                return $fields;
            });
        }
    }

    /**
     * What was set on a component, without running it.
     *
     * @param  class-string  $scope
     */
    private static function setting(Component $component, string $scope, string $name): mixed
    {
        return Closure::bind(fn (): mixed => $this->{$name} ?? null, $component, $scope)();
    }

    private static function fitRows(Repeater|Builder $rows): void
    {
        $hide = static fn (Action $action): Action => $action->hidden();

        $rows->extraAttributes(['class' => self::ROWS], merge: true)
            ->extraItemActions([InspectorRowMenu::make('inspectorRowMenu')])
            ->collapsed()
            ->collapseAllAction($hide)
            ->expandAllAction($hide);

        // The group above the list already says what it holds.
        if ($rows instanceof ActionsRepeater) {
            $rows->hiddenLabel();
        }

        if ($rows instanceof Repeater && ! $rows->hasItemLabels()) {
            $rows->itemLabel(static fn (array $state, string $key, Repeater $component): string => self::rowName($state) ?? self::rowNumber($component, $key));
        }
    }

    /** @param  array<array-key, mixed>  $state */
    private static function rowName(array $state): ?string
    {
        foreach (['heading', 'title', 'name', 'label', 'question', 'alt', 'caption'] as $field) {
            if (is_string($state[$field] ?? null) && trim($state[$field]) !== '') {
                return $state[$field];
            }
        }

        return null;
    }

    /** A row without words is told from the others by its place, such as "Slide 2". */
    private static function rowNumber(Repeater $rows, string $key): string
    {
        $label = $rows->getLabel();
        $label = $label instanceof Htmlable ? strip_tags($label->toHtml()) : (string) $label;
        $state = $rows->getRawState();
        $place = array_search($key, is_array($state) ? array_map(strval(...), array_keys($state)) : [], true);

        return (string) __('capell-layout-builder::generic.inspector_row_number', ['name' => Str::singular($label), 'number' => (int) $place + 1]);
    }

    private static function fitToolbar(RichEditor $editor): void
    {
        if (self::setting($editor, RichEditor::class, 'toolbarButtons') !== null) {
            return;
        }

        $editor->toolbarButtons(static function (RichEditor $component): array {
            $tools = [];
            $menu = null;

            foreach (Arr::flatten($component->getDefaultToolbarButtons()) as $tool) {
                if ($tool instanceof ToolbarButtonGroup) {
                    $menu ??= $tool;
                    $tools = [...$tools, ...array_filter($tool->getButtons(), is_string(...))];
                } elseif (is_string($tool)) {
                    $tools[] = $tool;
                }
            }

            $menu ??= ToolbarButtonGroup::make((string) __('capell-admin::button.more'))
                ->icon('heroicon-m-ellipsis-horizontal');

            return [[
                ...array_values(array_intersect(self::TOOLBAR, $tools)),
                $menu->textualButtons()->buttons(array_values(array_diff($tools, self::TOOLBAR))),
            ]];
        });
    }
}
