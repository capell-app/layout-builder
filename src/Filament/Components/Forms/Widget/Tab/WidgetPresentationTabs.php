<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab;

use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\LayoutBuilder\Enums\BackgroundPosition;
use Capell\LayoutBuilder\Enums\BackgroundSize;
use Capell\LayoutBuilder\Filament\Components\Forms\AlignSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\ContainerWidthSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\CustomColorInput;
use Capell\LayoutBuilder\Filament\Components\Forms\HeadingStyleSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroup;
use Capell\LayoutBuilder\Filament\Components\Forms\Inspector\InspectorGroupValue;
use Capell\LayoutBuilder\Filament\Components\Forms\MarginSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\PaddingSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\ResponsiveLayoutPatternSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\SizeSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\ComponentSection;
use Capell\LayoutBuilder\Support\Media\BackgroundCompositionGuidance;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

class WidgetPresentationTabs
{
    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $layoutSchema
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $styleFields
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $styleSchema
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $itemsSchema
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $appearanceSchema
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $renderingSchema
     * @return array<int, Tab>
     */
    public static function make(
        array $layoutSchema = [],
        array $styleFields = [],
        array $styleSchema = [],
        bool $withComponentSection = true,
        array $itemsSchema = [],
        array $appearanceSchema = [],
        array $renderingSchema = [],
        ?string $itemsLabel = null,
    ): array {
        $itemsSchema = [
            ...$layoutSchema,
            ...$itemsSchema,
        ];

        $appearanceSchema = [
            ...$styleSchema,
            ...$appearanceSchema,
        ];

        return [
            ...($itemsSchema !== [] ? [self::itemsTab($itemsSchema, $itemsLabel)] : []),
            self::placementTab(),
            self::appearanceTab($styleFields, $appearanceSchema),
            self::backgroundTab(),
            ...(($withComponentSection || $renderingSchema !== []) ? [self::renderingTab($renderingSchema, $withComponentSection)] : []),
        ];
    }

    public static function placementTab(): StylePartTab
    {
        return StylePartTab::make(__('capell-layout-builder::tab.spacing_and_width'))
            ->icon('heroicon-o-squares-2x2')
            ->schema([
                Grid::make(1)
                    ->statePath('meta')
                    ->schema([
                        ContainerWidthSelect::make(),
                        PaddingSelect::make('padding'),
                        MarginSelect::make('margin'),
                        InspectorGroup::make(__('capell-layout-builder::generic.more_spacing_options'))
                            ->value(static fn (InspectorGroup $component): string => InspectorGroupValue::of($component))
                            ->schema([
                                SizeSelect::make('size'),
                                AlignSelect::make('align'),
                                // Not the width above: this limits the list of items inside the widget.
                                Select::make('max_width')
                                    ->label(__('capell-layout-builder::form.max_width'))
                                    ->placeholder(__('capell-layout-builder::form.max_width_none'))
                                    ->options([
                                        'sm' => __('capell-admin::generic.sm'),
                                        'md' => __('capell-admin::generic.md'),
                                        'lg' => __('capell-admin::generic.lg'),
                                        'xl' => __('capell-admin::generic.xl'),
                                        '2xl' => __('capell-admin::generic.2xl'),
                                        '3xl' => __('capell-admin::generic.3xl'),
                                    ]),
                                ...ResponsiveLayoutPatternSchema::make(),
                            ]),
                    ]),
            ]);
    }

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $schema
     */
    public static function itemsTab(array $schema = [], ?string $label = null): Tab
    {
        return Tab::make($label ?? __('capell-layout-builder::tab.items'))
            ->icon('heroicon-o-rectangle-stack')
            ->schema($schema);
    }

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $fields
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $schema
     */
    public static function appearanceTab(array $fields = [], array $schema = []): StylePartTab
    {
        $isHero = static fn (mixed $field): bool => $field instanceof Component
            && $field->getMeta(WidgetAdvancedTab::PART) === WidgetAdvancedTab::HERO;
        $hero = array_filter($fields, $isHero);
        $fields = array_filter($fields, static fn (mixed $field): bool => ! $isHero($field));

        return StylePartTab::make(__('capell-layout-builder::tab.appearance'))
            ->icon('heroicon-o-swatch')
            ->schema([
                Grid::make(1)
                    ->statePath('meta')
                    ->schema([
                        ...$fields,
                        HeadingStyleSelect::make('heading_style'),
                        Select::make('content_divider')
                            ->label(__('capell-layout-builder::form.content_divider'))
                            ->placeholder(__('capell-layout-builder::form.theme_default'))
                            ->options([
                                'none' => __('capell-admin::generic.none'),
                                'below_heading' => __('capell-layout-builder::generic.below_heading'),
                                'above_heading' => __('capell-layout-builder::generic.above_heading'),
                                'below_content' => __('capell-layout-builder::generic.below_content'),
                            ])
                            // Lists were installed with a bare "yes" here, which draws no line and made the form refuse to save.
                            ->afterStateHydrated(static fn (Select $component, mixed $state): mixed => is_string($state) ? null : $component->state(null)),
                        ...($hero === [] ? [] : [
                            InspectorGroup::make(__('capell-layout-builder::generic.inspector_hero'))
                                ->value(static fn (InspectorGroup $component): string => InspectorGroupValue::of($component, (string) __('capell-layout-builder::form.theme_default')))
                                ->schema($hero),
                        ]),
                    ]),
                ...$schema,
            ]);
    }

    public static function backgroundTab(): StylePartTab
    {
        $picture = MediaLibraryFileUpload::make('background_image');
        $picturePath = 'background_image';

        // A package's picker keeps a reference, and a widget has room for one in its settings only. An upload is kept
        // with the widget itself.
        if ($picture->getName() !== $picturePath) {
            $picturePath = 'meta.' . $picture->getName();
            // Hidden means that the editor chose no picture, and that is stored too.
            $picture->statePath($picturePath)->dehydratedWhenHidden();
        }

        return StylePartTab::make(__('capell-layout-builder::tab.background'))
            ->icon('heroicon-o-photo')
            ->schema([
                ToggleButtons::make('background_mode')
                    ->label(__('capell-layout-builder::form.background_mode'))
                    ->inline()
                    ->grouped()
                    ->live()
                    ->dehydrated(false)
                    ->options([
                        'none' => __('capell-admin::generic.none'),
                        'color' => __('capell-layout-builder::form.background_mode_color'),
                        'image' => __('capell-layout-builder::form.background_mode_image'),
                        'color_image' => __('capell-layout-builder::form.background_mode_color_image'),
                    ])
                    ->afterStateHydrated(function (ToggleButtons $component, Get $get, ?Model $record): void {
                        $hasColor = filled($get('meta.background_color'));
                        // The upload hydrates its relationship state after this toggle.
                        $hasImage = filled(data_get($record, 'meta.background_image_id'))
                            || ($record instanceof HasMedia && $record->hasMedia(MediaCollectionEnum::BackgroundImage->value));

                        $component->state(match (true) {
                            $hasColor && $hasImage => 'color_image',
                            $hasColor => 'color',
                            $hasImage => 'image',
                            default => 'none',
                        });
                    })
                    ->afterStateUpdated(function (mixed $state, Set $set) use ($picturePath): void {
                        if ($state === 'none') {
                            $set('meta.background_color', null);
                            $set($picturePath, null);

                            return;
                        }

                        if ($state === 'color') {
                            $set($picturePath, null);

                            return;
                        }

                        if ($state === 'image') {
                            $set('meta.background_color', null);
                        }
                    }),

                Grid::make(1)
                    ->schema([
                        Group::make()
                            ->statePath('meta')
                            ->visible(fn (Get $get): bool => in_array($get('background_mode'), ['color', 'color_image'], true))
                            ->schema([
                                CustomColorInput::make(
                                    name: 'background_color',
                                    label: __('capell-admin::form.background_color'),
                                ),
                            ]),

                        BackgroundCompositionGuidance::apply($picture)
                            ->label(__('capell-layout-builder::form.background_image'))
                            ->reactive()
                            ->visible(fn (Get $get): bool => in_array($get('background_mode'), ['image', 'color_image'], true)),
                    ]),

                Grid::make(1)
                    ->statePath('meta')
                    ->visible(fn (Get $get): bool => in_array($get('background_mode'), ['image', 'color_image'], true) && filled($get($picturePath)))
                    ->schema([
                        Select::make('background_size')
                            ->label(__('capell-layout-builder::form.background_size'))
                            ->default('cover')
                            ->options(BackgroundSize::class),
                        Select::make('background_position')
                            ->label(__('capell-layout-builder::form.background_position'))
                            ->default('center')
                            ->options(BackgroundPosition::class),
                        Checkbox::make('background_overlay')
                            ->label(__('capell-layout-builder::form.background_overlay'))
                            ->helperText(__('capell-admin::generic.background_overlay_helper_text')),
                    ]),
            ]);
    }

    /**
     * @param  array<int, Component | Action | ActionGroup | string | Htmlable>  $schema
     */
    public static function renderingTab(array $schema = [], bool $withComponentSection = true): AdvancedPartTab
    {
        return AdvancedPartTab::make(__('capell-layout-builder::tab.rendering'))
            ->icon('heroicon-o-puzzle-piece')
            ->schema([
                ...$schema,
                ...($withComponentSection ? [ComponentSection::make()] : []),
            ]);
    }
}
