<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Filament\Components\Forms\CarouselSettingsSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\ResponsiveLayoutPatternSchema;
use Capell\LayoutBuilder\Filament\Components\Forms\Widget\Tab\WidgetPresentationTabs;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component as SchemaComponent;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;

it('lays out every presentation tab one field per row, full width', function (): void {
    $host = new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed> */
        public array $data = [];
    };
    $tabs = WidgetPresentationTabs::make(
        styleFields: [TextInput::make('extension_field')->label('Extension field')],
        itemsSchema: [TextInput::make('items_field')->label('Items field')],
    );
    $schema = Schema::make($host)->statePath('data')->components([Tabs::make()->tabs($tabs)]);
    $schema->fill();

    $html = $schema->toHtml();

    expect($html)->toContain(__('capell-layout-builder::tab.spacing_and_width'))
        ->and($html)->toContain(__('capell-layout-builder::tab.items'))
        ->and($html)->toContain(__('capell-layout-builder::tab.appearance'))
        ->and($html)->toContain('Extension field')
        ->and($html)->not->toMatch('/repeat\\([2-9],/');
});

it('leaves out the widget options that have one sensible value', function (): void {
    $names = [];
    $collect = function (array $components) use (&$collect, &$names): void {
        foreach ($components as $component) {
            if ($component instanceof Field) {
                $names[] = $component->getName();
            }

            if ($component instanceof SchemaComponent) {
                $children = $component->getDefaultChildComponents();
                $collect(is_array($children) ? $children : []);
            }
        }
    };

    $collect([
        ...WidgetPresentationTabs::make(itemsSchema: CarouselSettingsSchema::make()),
        ...ResponsiveLayoutPatternSchema::make(),
    ]);

    expect($names)->toContain('background_size')
        ->toContain('carousel_auto_play')
        ->not->toContain('background_repeat')
        ->not->toContain('background_attachment')
        ->not->toContain('carousel_pause_on_hover')
        ->not->toContain('carousel_disable_on_interaction')
        ->not->toContain('carousel_speed');
});
