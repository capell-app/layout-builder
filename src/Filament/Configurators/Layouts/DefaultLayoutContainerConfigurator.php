<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Layouts;

use Capell\Admin\Contracts\ConfiguratorInterface;
use Capell\Admin\Contracts\ConfiguratorTypeEnumInterface;
use Capell\Admin\Filament\Concerns\HasConfigurator;
use Capell\LayoutBuilder\Actions\ResetLayoutContainerThemeSettingsAction;
use Capell\LayoutBuilder\Contracts\Extenders\LayoutContainerSchemaExtender;
use Capell\LayoutBuilder\Data\LayoutContainerSchemaContextData;
use Capell\LayoutBuilder\Enums\ConfiguratorTypeEnum;
use Capell\LayoutBuilder\Enums\ContainerAlignmentEnum;
use Capell\LayoutBuilder\Enums\ResponsiveVisibilityEnum;
use Capell\LayoutBuilder\Enums\SchemaExtenderEnum;
use Capell\LayoutBuilder\Filament\Components\Forms\BackgroundSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\BorderSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\ColumnInput;
use Capell\LayoutBuilder\Filament\Components\Forms\ContainerWidthSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\HtmlClassInput;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\AdvancedAreaSection;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroup;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroupValue;
use Capell\LayoutBuilder\Filament\Components\Forms\MarginSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\PaddingSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\SpacingSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\TagSelect;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * @method array<int, Component|Action|ActionGroup|string|Htmlable> make(Schema $configurator, ?LayoutContainerSchemaContextData $context = null)
 */
class DefaultLayoutContainerConfigurator implements ConfiguratorInterface
{
    use HasConfigurator;

    protected static ConfiguratorTypeEnumInterface $configuratorType = ConfiguratorTypeEnum::LayoutContainer;

    /**
     * @return iterable<int, mixed>
     */
    public static function getExtenders(): iterable
    {
        return app()->tagged(SchemaExtenderEnum::LayoutContainer->value);
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    public function make(Schema $configurator, ?LayoutContainerSchemaContextData $context = null): array
    {
        $context ??= LayoutContainerSchemaContextData::fromSchema($configurator);

        return [
            Section::make(__('capell-layout-builder::tab.spacing_and_width'))
                ->statePath('meta')
                ->extraAttributes(['data-layout-container-section' => 'appearance'])
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->description(static fn (Section $component): string => InspectorGroupValue::of($component, self::themeDefault()))
                ->collapsed()
                ->columnSpanFull()
                ->columns(['sm' => 2, 'md' => 3])
                ->schema([
                    ContainerWidthSelect::make(),
                    PaddingSelect::make('padding'),
                    MarginSelect::make('margin'),
                    InspectorGroup::make(__('capell-layout-builder::generic.more_spacing_options'))
                        ->extraAttributes(['data-layout-container-section' => 'more-spacing'])
                        ->value(static fn (InspectorGroup $component): string => InspectorGroupValue::of($component))
                        ->columnSpanFull()
                        ->columns(['sm' => 2, 'md' => 3])
                        ->schema([
                            Select::make('alignment')
                                ->label(__('capell-layout-builder::form.alignment'))
                                ->options(ContainerAlignmentEnum::class)
                                ->default(ContainerAlignmentEnum::Stretch->value)
                                ->placeholder(ContainerAlignmentEnum::Stretch->getLabel()),
                            SpacingSelect::make('spacing'),
                            Toggle::make('responsive_padding_enabled')
                                ->label(__('capell-layout-builder::form.customise_padding_by_breakpoint'))
                                ->extraAttributes(['data-layout-container-control' => 'responsive-padding'])
                                ->live()
                                ->dehydrated(false)
                                ->afterStateHydrated(function (Toggle $component, Get $get): void {
                                    $component->state(filled($get('padding_tablet')) || filled($get('padding_desktop')));
                                })
                                ->afterStateUpdated(function (mixed $state, Set $set): void {
                                    if ($state === true) {
                                        return;
                                    }

                                    $set('padding_tablet', null);
                                    $set('padding_desktop', null);
                                }),
                            PaddingSelect::make('padding_tablet')
                                ->label(__('capell-layout-builder::form.padding_tablet'))
                                ->placeholder(__('capell-layout-builder::form.padding_as_smaller'))
                                ->extraAttributes(['data-layout-container-field' => 'padding-tablet'])
                                ->visible(fn (Get $get): bool => $get('responsive_padding_enabled') === true),
                            PaddingSelect::make('padding_desktop')
                                ->label(__('capell-layout-builder::form.padding_desktop'))
                                ->placeholder(__('capell-layout-builder::form.padding_as_smaller'))
                                ->visible(fn (Get $get): bool => $get('responsive_padding_enabled') === true),
                        ]),
                ]),
            Section::make(__('capell-layout-builder::generic.border_and_background'))
                ->icon(Heroicon::OutlinedPhoto)
                ->description(static fn (Section $component): string => InspectorGroupValue::look($component))
                ->collapsed()
                ->columnSpanFull()
                ->columns(['sm' => 2, 'md' => 3])
                ->schema([
                    Group::make()
                        ->statePath('meta')
                        ->schema([BorderSelect::make('border')]),
                    ...BackgroundSchema::make(
                        backgroundCollectionUsing: fn (Get $get): string => $get('key') . '-background',
                    ),
                ]),
            ...$this->themeSettingsSections($configurator, $context),
            AdvancedAreaSection::make(__('capell-layout-builder::generic.advanced'))
                ->description(static fn (Section $component): string => InspectorGroupValue::of($component))
                ->schema([
                    Group::make()
                        ->statePath('meta')
                        ->columnSpanFull()
                        ->columns(['sm' => 2, 'md' => 3])
                        ->schema([
                            ColumnInput::make('colspan')
                                ->label(__('capell-layout-builder::form.colspan'))
                                ->helperText(__('capell-admin::generic.colspan_info'))
                                ->default(12),
                            ColumnInput::make('column_start')
                                ->label(__('capell-layout-builder::form.column_start')),
                            CheckboxList::make('hidden_on')
                                ->label(__('capell-layout-builder::form.hide_on'))
                                ->options(ResponsiveVisibilityEnum::class)
                                ->default([])
                                ->columns(3),
                            TagSelect::make('tag'),
                            HtmlClassInput::make('html_class'),
                            TextInput::make('override_columns')
                                ->label(__('capell-layout-builder::form.override_columns'))
                                ->helperText(__('capell-admin::generic.override_columns_info')),
                        ]),
                ]),
        ];
    }

    private static function themeDefault(): string
    {
        return (string) __('capell-layout-builder::form.theme_default');
    }

    /**
     * @return array<int, Section>
     */
    private function themeSettingsSections(Schema $configurator, LayoutContainerSchemaContextData $context): array
    {
        $components = [];
        $themeLabel = null;
        $themeKey = null;

        foreach (static::getExtenders() as $extender) {
            if (! $extender instanceof LayoutContainerSchemaExtender) {
                continue;
            }

            if (! $this->supportsContext($extender, $context)) {
                continue;
            }

            $extendedComponents = $extender->extendContainerComponents($configurator, $context);

            if ($extendedComponents === []) {
                continue;
            }

            $themeLabel ??= $extender->themeLabel();
            $themeKey ??= $extender->themeKey();
            array_push($components, ...$extendedComponents);
        }

        if ($components === [] || $themeLabel === null || $themeKey === null) {
            return [];
        }

        return [
            Section::make(__('capell-layout-builder::generic.theme_settings_heading', [
                'theme' => $themeLabel,
            ]))
                ->description(static fn (Section $component): string => InspectorGroupValue::of($component, self::themeDefault()))
                ->statePath('meta.theme_settings.' . $themeKey)
                ->extraAttributes(['data-layout-container-section' => 'theme'])
                ->collapsed()
                ->icon(Heroicon::OutlinedSwatch)
                ->headerActions([
                    Action::make('reset_theme_settings')
                        ->label(__('capell-layout-builder::form.reset_theme_settings'))
                        ->extraAttributes(['data-layout-container-action' => 'reset-theme-settings'])
                        ->icon(Heroicon::OutlinedArrowPath)
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalHeading(__('capell-layout-builder::generic.reset_theme_settings_heading'))
                        ->modalDescription(__('capell-layout-builder::generic.reset_theme_settings_description'))
                        ->action(function (Get $get, Set $set) use ($themeKey): void {
                            $meta = $get('../../../meta');
                            $meta = is_array($meta) ? $meta : [];

                            $set('../../../meta', ResetLayoutContainerThemeSettingsAction::run($meta, $themeKey));
                        }),
                ])
                ->columnSpanFull()
                ->columns(['sm' => 2, 'md' => 3])
                ->schema($components),
        ];
    }

    private function supportsContext(LayoutContainerSchemaExtender $extender, LayoutContainerSchemaContextData $context): bool
    {
        return $context->themeKey !== null
            && $extender->themeKey() === $context->themeKey
            && $extender->supports($context);
    }
}
