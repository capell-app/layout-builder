<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Filament\Components\Forms\CacheFrequencySelect;
use Capell\Admin\Filament\Components\Forms\ContentEditor;
use Capell\Admin\Filament\Components\Forms\FixedWidthSidebar;
use Capell\LayoutBuilder\Filament\Components\Forms\PageModelSelect;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\CreateDetailsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\ResultsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\SettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdminTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetAdvancedTab;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\TranslationsRepeater;
use Capell\LayoutBuilder\Support\ContentRights\WidgetContentFields;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Override;

class ResultsWidgetConfigurator extends DefaultWidgetConfigurator
{
    #[Override]
    public function make(Schema $configurator): array
    {
        $operation = $configurator->getOperation();

        return match ($operation) {
            'createOption', 'replicate', 'editOption' => $this->getOptionSchema($configurator),
            default => $this->getFormSchema($configurator),
        };
    }

    /**
     * @return array<int, Component | Action | ActionGroup | string | Htmlable>
     */
    protected function getOptionSchema(Schema $configurator): array
    {
        return [
            CreateDetailsSchema::make($configurator),
            TranslationsRepeater::make($configurator, components: [
                Group::make()
                    ->statePath('meta')
                    ->schema([
                        ContentEditor::make('no_results')
                            ->label(__('capell-admin::form.no_results'))
                            ->hint(__('capell-admin::generic.no_results_info')),
                    ]),
            ])
                ->contained(fn (string $operation): bool => $operation === 'create'),
            $this->getTabs($configurator),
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
            $this->getTabs($configurator),
        ];
    }

    #[Override]
    protected function getTabs(Schema $configurator, bool $withSettingsTab = false): Tabs
    {
        return WidgetAdvancedTab::apply(Tabs::make()
            ->columnSpanFull()
            ->tabs([
                Tab::make(__('capell-admin::generic.results'))
                    ->statePath('meta')
                    ->columns()
                    ->schema([
                        PageModelSelect::make('page_model')
                            ->meta(WidgetContentFields::MAIN_CHOICE, true),
                        TextInput::make('limit')
                            ->label(__('capell-layout-builder::form.limit'))
                            ->integer(),
                        CacheFrequencySelect::make('cache_frequency'),
                        Grid::make()
                            ->columnSpanFull()
                            ->schema([
                                Checkbox::make('pagination')
                                    ->label(__('capell-layout-builder::form.pagination'))
                                    ->default(true),
                                ...ResultsSchema::make($configurator),
                            ]),
                    ]),
                ...$this->displayTabs($configurator),
                WidgetAdminTab::make(),
            ]));
    }
}
