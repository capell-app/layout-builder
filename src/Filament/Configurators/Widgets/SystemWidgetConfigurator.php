<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\CreateDetailsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdminTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetPresentationTabs;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetSettingsTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\TranslationsRepeater;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class SystemWidgetConfigurator extends DefaultWidgetConfigurator
{
    #[Override]
    public function make(Schema $configurator): array
    {
        $operation = $configurator->getOperation();

        return match ($operation) {
            'createOption', 'editOption',  'replicate' => $this->getOptionSchema($configurator),
            default => $this->getFormSchema($configurator),
        };
    }

    /**
     * @return array<int, Tab>
     */
    protected function presentationTabs(): array
    {
        return WidgetPresentationTabs::make(
            renderingSchema: [
                Grid::make(2)
                    ->statePath('meta')
                    ->visible(fn (Get $get): bool => $get('meta.component') === 'capell.widget.page.breadcrumbs')
                    ->schema([
                        Checkbox::make('show_home')
                            ->label(__('capell-layout-builder::form.show_home'))
                            ->default(true),
                        Checkbox::make('show_parent')
                            ->label(__('capell-layout-builder::form.show_parent_page'))
                            ->default(true),
                        Checkbox::make('show_current_page')
                            ->label(__('capell-layout-builder::form.show_current_page'))
                            ->default(true),
                        TextInput::make('minimum_items')
                            ->label(__('capell-layout-builder::form.minimum_visible_crumbs'))
                            ->helperText(__('capell-layout-builder::form.minimum_visible_crumbs_helper'))
                            ->numeric()
                            ->minValue(1)
                            ->default(1),
                    ]),
            ],
        );
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getOptionSchema(Schema $configurator): array
    {
        return [
            CreateDetailsSchema::make($configurator),
            TranslationsRepeater::make($configurator)
                ->contained(fn (string $operation): bool => $operation === 'create'),
            WidgetAdvancedTab::apply(Tabs::make()
                ->columnSpanFull()
                ->tabs([
                    ...$this->presentationTabs(),
                    WidgetSettingsTab::make($configurator),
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
                    TranslationsRepeater::make($configurator)
                        ->contained(),
                ])
                ->sidebarSchema(
                    SettingsSchema::make($configurator),
                    contained: true,
                ),
            WidgetAdvancedTab::apply(Tabs::make()
                ->columnSpanFull()
                ->tabs([
                    ...$this->presentationTabs(),
                    WidgetAdminTab::make(),
                ])),
        ];
    }
}
