<?php

declare(strict_types=1);

namespace Capell\ContentSections\Filament\Configurators\Sections;

use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\IconPicker;
use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Admin\Filament\Components\Forms\PublishSchema;
use Capell\ContentSections\Enums\DividerSpacing;
use Capell\ContentSections\Enums\DividerStyle;
use Capell\ContentSections\Filament\Components\Forms\ActionsRepeater;
use Capell\ContentSections\Filament\Components\Forms\Content\DetailsSchema;
use Capell\ContentSections\Filament\Components\Forms\Content\SettingsSchema;
use Capell\ContentSections\Filament\Components\Forms\Content\TranslationsRepeater;
use Capell\ContentSections\Filament\Components\Forms\CustomColorInput;
use Capell\ContentSections\Filament\Components\Forms\SectionItemsRepeater;
use Capell\ContentSections\Filament\Components\Forms\SectionMediaFields;
use Capell\ContentSections\Models\Section as SectionModel;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Override;

abstract class RichSectionConfigurator extends DefaultSectionConfigurator
{
    abstract protected function sectionKey(): string;

    #[Override]
    protected function getOptionFormSchema(Schema $configurator): array
    {
        return [
            ...DetailsSchema::make($configurator),
            ...($configurator->getOperation() === 'createOption' ? SettingsSchema::make($configurator) : []),
            Tabs::make()
                ->columnSpanFull()
                ->tabs($this->tabs($configurator)),
            PublishSchema::make($configurator),
        ];
    }

    #[Override]
    protected function getFormSchema(Schema $configurator): array
    {
        return [
            Section::make()
                ->hiddenOn('edit')
                ->columnSpanFull()
                ->columns()
                ->schema($this->detailsSchema($configurator))
                ->contained(fn (string $operation): bool => $operation === 'create'),
            FixedWidthSidebar::make()
                ->mainSchema([
                    Tabs::make()
                        ->tabs($this->tabs($configurator)),
                ])
                ->sidebarSchema([
                    ...$this->publishPanel($configurator),
                    Section::make()
                        ->gridContainer()
                        ->columns(['default' => 1, '@lg' => 2])
                        ->schema([
                            ...($configurator->getOperation() !== 'create' ? $this->detailsSchema($configurator) : []),
                            ...$this->settingsSchema($configurator),
                        ]),
                    ...$this->createPublishPanel($configurator),
                ]),
        ];
    }

    /**
     * @return array<int, Tab>
     */
    protected function tabs(Schema $configurator): array
    {
        return [
            Tab::make(__('capell-admin::tab.content'))
                ->icon(Heroicon::Language)
                ->schema([
                    TranslationsRepeater::make(
                        configurator: $configurator,
                        components: $this->translationFields(),
                    )->hiddenLabel(),
                ]),
            Tab::make(__('capell-admin::generic.settings'))
                ->statePath('meta')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->columns()
                ->schema($this->metaFields($configurator)),
        ];
    }

    /**
     * @return array<int, Component>
     */
    protected function translationFields(): array
    {
        return [];
    }

    /**
     * @return array<int, Component>
     */
    protected function metaFields(Schema $configurator): array
    {
        return match ($this->sectionKey()) {
            'accordion' => $this->accordionFields(),
            'call_to_action' => $this->callToActionFields(),
            'comparison' => $this->comparisonFields(),
            'counter' => $this->counterFields(),
            'divider' => $this->dividerFields(),
            'faq' => $this->faqFields(),
            'features' => $this->featuresFields(),
            'logos' => $this->logosFields(),
            'pricing' => $this->pricingFields(),
            'stats' => $this->statsFields(),
            'table' => $this->tableFields(),
            'tabs' => $this->tabsFields(),
            'team' => $this->teamFields(),
            'timeline' => $this->timelineFields(),
            default => [],
        };
    }

    /**
     * @return array<int, Component>
     */
    private function detailsSchema(Schema $configurator): array
    {
        return array_values(array_filter(
            DetailsSchema::make($configurator),
            static fn (mixed $component): bool => $component instanceof Component,
        ));
    }

    /**
     * @return array<int, Component>
     */
    private function settingsSchema(Schema $configurator): array
    {
        return array_values(array_filter(
            SettingsSchema::make($configurator),
            static fn (mixed $component): bool => $component instanceof Component,
        ));
    }

    /**
     * @return array<int, Component>
     */
    private function accordionFields(): array
    {
        return [
            $this->itemsRepeater('items', __('capell-layout-builder::sections.form.panels'), [
                TextInput::make('heading')
                    ->label(__('capell-layout-builder::sections.form.heading'))
                    ->required()
                    ->maxLength(160),
                ContentEditor::make('content')
                    ->label(__('capell-admin::generic.content')),
            ]),
            Toggle::make('first_open')
                ->label(__('capell-layout-builder::sections.form.first_open'))
                ->default(false),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function callToActionFields(): array
    {
        return [
            MediaLibraryFileUpload::make('image')
                ->columnSpanFull(),
            CustomColorInput::make('color', __('capell-admin::form.color')),
            Select::make('alignment')
                ->label(__('capell-layout-builder::sections.form.alignment'))
                ->options($this->alignmentOptions())
                ->default('center'),
            ActionsRepeater::make('actions'),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function comparisonFields(): array
    {
        return [
            $this->itemsRepeater('columns', __('capell-layout-builder::sections.form.columns'), [
                TextInput::make('heading')
                    ->label(__('capell-layout-builder::sections.form.heading'))
                    ->required()
                    ->maxLength(120),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(3),
                Toggle::make('highlighted')
                    ->label(__('capell-layout-builder::sections.form.highlighted')),
            ])->maxItems(4),
            $this->itemsRepeater('rows', __('capell-layout-builder::sections.form.rows'), [
                TextInput::make('label')
                    ->label(__('capell-admin::form.label'))
                    // A row written for a table has cells and no label.
                    ->required(fn (Get $get): bool => blank($get('cells'))),
                TextInput::make('values')
                    ->label(__('capell-layout-builder::sections.form.values'))
                    ->helperText(__('capell-layout-builder::sections.generic.comparison_values_helper')),
                // A table keeps its rows under the same name; its words must survive a save made as a comparison.
                Hidden::make('cells'),
            ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function counterFields(): array
    {
        return [
            $this->itemsRepeater('counters', __('capell-layout-builder::sections.form.counters'), [
                IconPicker::make('icon')
                    ->label(__('capell-admin::form.icon')),
                TextInput::make('value')
                    ->label(__('capell-layout-builder::sections.form.value'))
                    ->required()
                    ->maxLength(40),
                TextInput::make('prefix')
                    ->label(__('capell-layout-builder::sections.form.prefix'))
                    ->maxLength(20),
                TextInput::make('suffix')
                    ->label(__('capell-layout-builder::sections.form.suffix'))
                    ->maxLength(20),
                TextInput::make('label')
                    ->label(__('capell-admin::form.label'))
                    ->required()
                    ->maxLength(120),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(2),
            ]),
            Toggle::make('animate')
                ->label(__('capell-layout-builder::sections.form.animate'))
                ->default(true),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function dividerFields(): array
    {
        return [
            Select::make('style')
                ->label(__('capell-layout-builder::sections.form.style'))
                ->options(DividerStyle::class)
                ->default(DividerStyle::Line->value),
            Select::make('spacing')
                ->label(__('capell-layout-builder::sections.form.spacing'))
                ->options(DividerSpacing::class)
                ->default(DividerSpacing::Medium->value),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function faqFields(): array
    {
        return [
            $this->itemsRepeater('questions', __('capell-layout-builder::sections.form.questions'), [
                TextInput::make('question')
                    ->label(__('capell-layout-builder::sections.form.question'))
                    ->required()
                    ->maxLength(180),
                ContentEditor::make('answer')
                    ->label(__('capell-layout-builder::sections.form.answer')),
            ]),
            Toggle::make('first_open')
                ->label(__('capell-layout-builder::sections.form.first_open'))
                ->default(false),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function featuresFields(): array
    {
        return [
            $this->itemsRepeater('features', __('capell-layout-builder::sections.form.features'), [
                IconPicker::make('icon')
                    ->label(__('capell-admin::form.icon')),
                TextInput::make('heading')
                    ->label(__('capell-layout-builder::sections.form.heading'))
                    ->required(),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(3),
                TextInput::make('url')
                    ->label(__('capell-admin::form.url')),
            ]),
            $this->columnsSelect('3'),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function logosFields(): array
    {
        return [
            SectionMediaFields::upload(),
            $this->itemsRepeater('logos', __('capell-layout-builder::sections.form.logos'), [
                SectionMediaFields::select(),
                TextInput::make('name')
                    ->label(__('capell-admin::form.name'))
                    ->required(),
                TextInput::make('url')
                    ->label(__('capell-admin::form.url')),
            ]),
            $this->columnsSelect('4'),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function pricingFields(): array
    {
        return [
            $this->itemsRepeater('plans', __('capell-layout-builder::sections.form.plans'), [
                TextInput::make('name')
                    ->label(__('capell-admin::form.name'))
                    ->required(),
                TextInput::make('price')
                    ->label(__('capell-layout-builder::sections.form.price'))
                    ->required(),
                TextInput::make('period')
                    ->label(__('capell-layout-builder::sections.form.period')),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(2),
                Textarea::make('features')
                    ->label(__('capell-layout-builder::sections.form.features'))
                    ->helperText(__('capell-layout-builder::sections.generic.line_separated_helper'))
                    ->rows(5),
                TextInput::make('action_label')
                    ->label(__('capell-layout-builder::sections.form.action_label')),
                TextInput::make('action_url')
                    ->label(__('capell-layout-builder::sections.form.action_url')),
                Toggle::make('highlighted')
                    ->label(__('capell-layout-builder::sections.form.highlighted')),
            ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function statsFields(): array
    {
        return [
            $this->itemsRepeater('stats', __('capell-layout-builder::sections.form.stats'), [
                TextInput::make('value')
                    ->label(__('capell-layout-builder::sections.form.value'))
                    ->required(),
                TextInput::make('label')
                    ->label(__('capell-admin::form.label'))
                    ->required(),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(2),
            ]),
            $this->columnsSelect('4'),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function tableFields(): array
    {
        return [
            TextInput::make('caption')
                ->label(__('capell-layout-builder::sections.form.caption'))
                ->columnSpanFull(),
            $this->itemsRepeater('headers', __('capell-layout-builder::sections.form.headers'), [
                TextInput::make('label')
                    ->label(__('capell-admin::form.label'))
                    ->required(),
            ]),
            $this->itemsRepeater('rows', __('capell-layout-builder::sections.form.rows'), [
                TextInput::make('cells')
                    ->label(__('capell-layout-builder::sections.form.cells'))
                    ->helperText(__('capell-layout-builder::sections.generic.table_cells_helper'))
                    // A row written for a comparison has no cells, and must not stop the section being saved.
                    ->required(fn (Get $get): bool => blank($get('label')) && blank($get('values'))),
                // A comparison keeps its rows under the same name; their words must survive a save made as a table.
                Hidden::make('label'),
                Hidden::make('values'),
            ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function tabsFields(): array
    {
        return [
            $this->itemsRepeater('tabs', __('capell-layout-builder::sections.form.tabs'), [
                IconPicker::make('icon')
                    ->label(__('capell-admin::form.icon')),
                TextInput::make('label')
                    ->label(__('capell-admin::form.label'))
                    ->required(),
                ContentEditor::make('content')
                    ->label(__('capell-admin::generic.content')),
            ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function teamFields(): array
    {
        return [
            SectionMediaFields::upload(),
            $this->itemsRepeater('members', __('capell-layout-builder::sections.form.members'), [
                SectionMediaFields::select(),
                TextInput::make('name')
                    ->label(__('capell-admin::form.name'))
                    ->required(),
                TextInput::make('role')
                    ->label(__('capell-layout-builder::sections.form.role')),
                Textarea::make('bio')
                    ->label(__('capell-layout-builder::sections.form.bio'))
                    ->rows(3),
                TextInput::make('url')
                    ->label(__('capell-admin::form.url')),
            ]),
            $this->columnsSelect('3'),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private function timelineFields(): array
    {
        return [
            $this->itemsRepeater('milestones', __('capell-layout-builder::sections.form.milestones'), [
                TextInput::make('date')
                    ->label(__('capell-layout-builder::sections.form.date'))
                    ->required(),
                TextInput::make('heading')
                    ->label(__('capell-layout-builder::sections.form.heading'))
                    ->required(),
                Textarea::make('description')
                    ->label(__('capell-layout-builder::sections.form.description'))
                    ->rows(3),
            ]),
        ];
    }

    /**
     * A comparison keeps its list of columns under the same name. While a section holds that list, a save without a number of
     * columns keeps the list, so the list is still there when the section is a comparison again.
     */
    private function columnsSelect(string $default): Select
    {
        return Select::make('columns')
            ->label(__('capell-layout-builder::sections.form.columns'))
            ->options($this->columnOptions())
            ->default($default)
            ->dehydrateStateUsing(function (Select $component, mixed $state): mixed {
                $record = $component->getRecord();
                $stored = $record instanceof SectionModel ? data_get($record->meta, 'columns') : null;

                return is_array($stored) && (blank($state) || is_array($state)) ? $stored : $state;
            });
    }

    /**
     * @param  array<int, Component>  $schema
     */
    private function itemsRepeater(string $name, string $label, array $schema): Repeater
    {
        return SectionItemsRepeater::make($name)
            ->label($label)
            ->schema($schema)
            ->columnSpanFull()
            ->cloneable()
            ->collapsible()
            ->orderColumn()
            ->defaultItems(0)
            ->itemLabel(fn (array $state): ?string => $state['heading'] ?? $state['label'] ?? $state['name'] ?? $state['question'] ?? null)
            ->addActionLabel(__('capell-layout-builder::sections.button.add_item'));
    }

    /**
     * @return array<int|string, string>
     */
    private function alignmentOptions(): array
    {
        return [
            'start' => __('capell-layout-builder::sections.generic.align_start'),
            'center' => __('capell-layout-builder::sections.generic.align_center'),
            'end' => __('capell-layout-builder::sections.generic.align_end'),
        ];
    }

    /**
     * @return array<int|string, string>
     */
    private function columnOptions(): array
    {
        return [
            '2' => (string) __('capell-layout-builder::sections.generic.two_columns'),
            '3' => (string) __('capell-layout-builder::sections.generic.three_columns'),
            '4' => (string) __('capell-layout-builder::sections.generic.four_columns'),
        ];
    }
}
