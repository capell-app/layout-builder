<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\LayoutBuilder\Filament\Components\Forms\AssetsRepeater;
use Capell\LayoutBuilder\Filament\Components\Forms\ColorSchemeComponent;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\CreateDetailsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\PageHeadlineInput;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\ResultsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdminTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetPresentationTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetSettingsTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\TranslationsRepeater;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class AssetsWidgetConfigurator extends DefaultWidgetConfigurator
{
    #[Override]
    public function make(Schema $configurator): array
    {
        return match ($configurator->getOperation()) {
            'createOption', 'editOption', 'replicate' => $this->getOptionSchema($configurator),
            default => $this->getFormSchema($configurator),
        };
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getOptionSchema(Schema $configurator): array
    {
        return [
            PageHeadlineInput::make(),
            ...PageHeadlineInput::companions(),
            CreateDetailsSchema::make($configurator),
            WidgetAdvancedTab::apply(Tabs::make()
                ->columnSpanFull()
                ->tabs([
                    ...$this->contentTabs($configurator, [$this->picture($configurator)]),
                    ...$this->displayTabs($configurator),
                    $this->settingsTab($configurator),
                    $this->adminTab($configurator),
                ])),
        ];
    }

    #[Override]
    protected function getFormSchema(Schema $configurator): array
    {
        return [
            CreateDetailsSchema::make($configurator),
            FixedWidthSidebar::make()
                ->mainSchema([
                    WidgetAdvancedTab::apply(Tabs::make()
                        ->columnSpanFull()
                        ->tabs([
                            ...$this->contentTabs($configurator),
                            ...$this->displayTabs($configurator),
                            $this->adminTab($configurator),
                        ])),
                ])
                ->sidebarSchema([
                    Section::make()
                        ->gridContainer()
                        ->columns(['@md' => 2])
                        ->schema([
                            ...SettingsSchema::make($configurator),
                            $this->picture($configurator),
                        ]),
                ]),
        ];
    }

    /**
     * The words come first while the widget holds no items: the other tab has nothing to show then.
     *
     * @param  list<Component>  $besideWords
     * @return list<Tab>
     */
    protected function contentTabs(Schema $configurator, array $besideWords = []): array
    {
        $record = $configurator->getRecord();
        $words = $this->translationsTab($configurator, $besideWords);
        $items = $this->assetsTab($configurator);

        return $record instanceof Widget && $record->exists && ! $record->assets()->exists() ? [$words, $items] : [$items, $words];
    }

    protected function picture(Schema $configurator): ImageSourcePicker
    {
        return ImageSourcePicker::make('image')
            ->sourceStatePath('meta.image_source')
            ->imageSourcePolicy(blueprintSources: $this->blueprintImageSourcePolicy($configurator, 'image'));
    }

    protected function assetsTab(Schema $configurator): Tab
    {
        return Tab::make(__('capell-admin::tab.assets'))
            ->badge(function (Get $get): ?int {
                if ($get('widgetAssets') === null) {
                    return null;
                }

                $count = count($get('widgetAssets'));

                return $count > 0 ? $count : null;
            })
            ->schema([
                self::getAssetsComponent($configurator),
            ]);
    }

    /** @param  list<Component>  $besideWords */
    protected function translationsTab(Schema $configurator, array $besideWords = []): Tab
    {
        return Tab::make(__('capell-admin::tab.content'))
            ->icon(Heroicon::Language)
            ->schema([
                TranslationsRepeater::make($configurator)
                    ->contained(false),
                ...$besideWords,
            ]);
    }

    protected function adminTab(Schema $configurator): Tab
    {
        return WidgetAdminTab::make();
    }

    #[Override]
    protected function settingsTab(Schema $configurator): Tab
    {
        return WidgetSettingsTab::make($configurator);
    }

    /**
     * @return array<int, Tab>
     */
    #[Override]
    protected function displayTabs(Schema $configurator): array
    {
        return WidgetPresentationTabs::make(
            styleFields: [
                ...$this->extendDisplayComponents($configurator, [
                    ColorSchemeComponent::make('color'),
                ]),
            ],
            itemsSchema: [
                Fieldset::make(__('capell-admin::generic.results'))
                    ->columnSpanFull()
                    ->statePath('meta')
                    ->schema(ResultsSchema::make($configurator)),
            ],
        );
    }

    protected function getAssetsComponent(Schema $configurator): Component
    {
        return AssetsRepeater::make('widgetAssets')
            ->compactRepeater()
            ->hiddenLabel()
            // The editor's own panel has buttons that pick or create an item for this page.
            ->addable(fn (mixed $livewire): bool => ! $livewire instanceof LayoutBuilder)
            ->hint(__('capell-layout-builder::generic.widget_assets_repeater_hint'));
    }
}
