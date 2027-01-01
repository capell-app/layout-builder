<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetContentExtender;
use Capell\LayoutBuilder\Contracts\Extenders\WidgetSchemaExtender;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\SchemaExtenderEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\ActionsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\ColorSchemeComponent;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\CreateDetailsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\PageHeadlineInput;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdminTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetPresentationTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetSettingsTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\TranslationsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WidgetPart;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\WordsInOtherLanguages;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class DefaultWidgetConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::Widget;

    public static function getKey(): string
    {
        return preg_replace('/WidgetConfigurator$/', '', class_basename(static::class)) ?? class_basename(static::class);
    }

    /**
     * @return iterable<int, mixed>
     */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::Widget->value);
    }

    /** @return list<Component> */
    public static function contentComponentsOf(Widget $widget, ?Schema $configurator = null): array
    {
        $component = $widget->getMetaComponent();

        if ($component === null) {
            return [];
        }

        $configurator ??= Schema::make()->record($widget);
        $components = [];
        $asked = [];

        foreach (static::getExtenders() as $extender) {
            // A package that is registered twice would otherwise give each of its fields twice.
            if ($extender instanceof WidgetContentExtender && ! in_array($extender::class, $asked, true)) {
                $asked[] = $extender::class;
                array_push($components, ...$extender->contentComponents($configurator, $component));
            }
        }

        return WordsInOtherLanguages::offer($components);
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    public function make(Schema $configurator): array
    {
        return match ($configurator->getOperation()) {
            'createOption', 'replicate' => $this->getCreateOptionSchema($configurator),
            'editOption' => $this->getEditOptionSchema($configurator),
            default => $this->getFormSchema($configurator),
        };
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getFormSchema(Schema $configurator): array
    {
        return [
            CreateDetailsSchema::make($configurator),
            FixedWidthSidebar::make()
                ->mainSchema([
                    ...$this->contentComponents($configurator) ?: [
                        TranslationsRepeater::make($configurator)
                            ->contained(),
                    ],
                    ...$this->getExtraSchema($configurator),
                ])
                ->sidebarSchema([
                    ...$this->publishPanel($configurator),
                    Section::make()
                        ->gridContainer()
                        ->columns(['@md' => 2])
                        ->schema([
                            ...SettingsSchema::make($configurator),
                            ImageSourcePicker::make('image')
                                ->sourceStatePath('meta.image_source')
                                ->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($configurator, 'image')),
                        ]),
                ]),
        ];
    }

    /**
     * The shared WordPress-style publish panel, pinned to the top of the widget
     * editor sidebar. Edit only — on create there is no record to act on yet, so
     * the slim inline publish/status fields in SettingsSchema cover that case.
     *
     * @return array<int, Livewire>
     */
    protected function publishPanel(Schema $configurator): array
    {
        $record = $configurator->getRecord();

        if ($configurator->getOperation() !== 'edit' || ! $record instanceof Widget) {
            return [];
        }

        $key = $record->getKey();

        return [
            Livewire::make(PublishStatusPanel::class, [
                'recordClass' => Widget::class,
                'recordId' => is_scalar($key) ? (int) $key : 0,
            ]),
        ];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getEditOptionSchema(Schema $configurator): array
    {
        return [
            // Shown only for a Hero, in the visual editor: the page's headline is the first thing a new user wants to change.
            PageHeadlineInput::make(),
            ...PageHeadlineInput::companions(),
            ...$this->contentComponents($configurator) ?: [TranslationsRepeater::make($configurator)],
            ...$this->getExtraSchema($configurator, withSettingsTab: true),
        ];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getCreateOptionSchema(Schema $configurator): array
    {
        return [
            CreateDetailsSchema::make($configurator),
            TranslationsRepeater::make($configurator),
            ...$this->getExtraSchema($configurator),
        ];
    }

    /**
     * The fields of a widget whose package keeps its words in `meta`. Empty for every other widget.
     *
     * @return list<Component>
     */
    protected function contentComponents(Schema $configurator): array
    {
        $record = $configurator->getRecord();

        return $record instanceof Widget ? self::contentComponentsOf($record, $configurator) : [];
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getExtraSchema(Schema $configurator, bool $withSettingsTab = false): array
    {
        return [
            $this->getTabs($configurator, $withSettingsTab),
        ];
    }

    protected function getTabs(Schema $configurator, bool $withSettingsTab = false): Tabs
    {
        return WidgetAdvancedTab::apply(Tabs::make()
            ->columnSpanFull()
            ->tabs([
                ...$this->detailsTabs($configurator),
                ...$this->displayTabs($configurator),
                ...$withSettingsTab ? [$this->settingsTab($configurator)] : [],
                WidgetAdminTab::make(),
            ]));
    }

    /**
     * @return array<int, Tab>
     */
    protected function displayTabs(Schema $configurator): array
    {
        return WidgetPresentationTabs::make(
            styleFields: [
                ...$this->extendDisplayComponents($configurator, [
                    ColorSchemeComponent::make('color'),
                    Checkbox::make('reverse_order')
                        ->label(__('capell-layout-builder::form.reverse_order'))
                        ->whenTruthy('image'),
                ]),
            ],
        );
    }

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $components
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function extendDisplayComponents(Schema $configurator, array $components): array
    {
        foreach (static::getExtenders() as $extender) {
            if ($extender instanceof WidgetSchemaExtender) {
                $components = $extender->extendDisplayComponents($configurator, $components);
            }
        }

        // Two fields for one value would each check it against their own list, so the widget's own field wins.
        $own = $this->ownFieldNames($configurator);

        return array_values(array_filter(
            $components,
            static fn (mixed $component): bool => ! $component instanceof Field || ! in_array('meta.' . $component->getName(), $own, true),
        ));
    }

    protected function detailsTab(): Tab
    {
        return Tab::make('details')
            ->label(__('capell-admin::tab.details'))
            ->icon('heroicon-o-information-circle')
            ->statePath('meta')
            ->schema([
                ActionsRepeater::make('actions'),
            ]);
    }

    protected function settingsTab(Schema $configurator): Tab
    {
        return WidgetSettingsTab::make($configurator, [
            ImageSourcePicker::make('image')
                ->sourceStatePath('meta.image_source')
                ->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($configurator, 'image')),
        ]);
    }

    /**
     * @return list<ImageSourceType|string>|string|null
     */
    protected function blueprintImageSourcePolicy(Schema $schema, string $field): string|array|null
    {
        $record = $schema->getRecord();
        $blueprint = null;

        if ($record instanceof Model && $record->relationLoaded('blueprint')) {
            $relation = $record->getRelation('blueprint');
            $blueprint = $relation instanceof Blueprint ? $relation : null;
        }

        $policy = data_get($blueprint?->admin, 'image_source_policy.' . $field);

        if (is_string($policy)) {
            return $policy;
        }

        if (! is_array($policy)) {
            return null;
        }

        return array_values(array_filter(
            $policy,
            static fn (mixed $source): bool => is_string($source) || $source instanceof ImageSourceType,
        ));
    }

    /**
     * The details without the buttons when the widget has its own list of them: with two lists for one value, a button
     * that is added shows in neither.
     *
     * @return list<Tab>
     */
    private function detailsTabs(Schema $configurator): array
    {
        $tab = $this->detailsTab();
        $fields = $tab->getDefaultChildComponents();

        if (! is_array($fields) || ! in_array('meta.actions', $this->ownFieldNames($configurator), true)) {
            return [$tab];
        }

        $others = array_values(array_filter($fields, static fn (mixed $field): bool => ! $field instanceof ActionsRepeater));

        return $others === [] ? [] : [$tab->schema($others)];
    }

    /** @return list<string> */
    private function ownFieldNames(Schema $configurator): array
    {
        return array_map(
            static fn (Field $field): string => $field->getName(),
            WidgetPart::fields($this->contentComponents($configurator)),
        );
    }
}
