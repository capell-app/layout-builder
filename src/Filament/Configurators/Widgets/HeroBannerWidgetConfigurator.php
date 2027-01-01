<?php

declare(strict_types=1);

namespace Capell\LayoutBuilder\Filament\Configurators\Widgets;

use Capell\Admin\Filament\Components\Forms\MediaLibraryFileUpload;
use Capell\LayoutBuilder\Filament\Components\Forms\ColorSchemeComponent;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetPresentationTabs;
use Capell\LayoutBuilder\Support\Media\BackgroundCompositionGuidance;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Override;

class HeroBannerWidgetConfigurator extends DefaultWidgetConfigurator
{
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
        );
    }

    #[Override]
    protected function detailsTab(): Tab
    {
        return Tab::make('hero_details')
            ->label(__('capell-admin::tab.details'))
            ->icon('heroicon-o-information-circle')
            ->statePath('meta')
            ->schema([
                Fieldset::make(__('capell-layout-builder::form.hero_settings'))
                    ->columns(1)
                    ->schema([
                        TextInput::make('primary_button_text')
                            ->label(__('capell-layout-builder::form.primary_button_text'))
                            ->placeholder(__('capell-layout-builder::form.primary_button_example')),
                        TextInput::make('primary_button_url')
                            ->label(__('capell-layout-builder::form.primary_button_url'))
                            ->placeholder('/signup')
                            ->url(),
                        TextInput::make('secondary_button_text')
                            ->label(__('capell-layout-builder::form.secondary_button_text'))
                            ->placeholder(__('capell-layout-builder::form.secondary_button_example')),
                        TextInput::make('secondary_button_url')
                            ->label(__('capell-layout-builder::form.secondary_button_url'))
                            ->placeholder('/docs')
                            ->url(),
                        BackgroundCompositionGuidance::apply(MediaLibraryFileUpload::make('background_image'))
                            ->label(__('capell-layout-builder::form.background_image'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
