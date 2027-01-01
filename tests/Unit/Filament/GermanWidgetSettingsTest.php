<?php

declare(strict_types=1);

use Capell\LayoutBuilder\Filament\Configurators\Widgets\CTASectionWidgetConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\HeroBannerWidgetConfigurator;
use Capell\LayoutBuilder\Filament\Configurators\Widgets\SystemWidgetConfigurator;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Tests\Fixtures\LayoutBuilderCoverageSchemaHarness;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

uses(CreatesAdminUser::class);

/**
 * The label of every field, and the example text of every text field.
 *
 * @param  class-string  $configurator
 * @return array<string, string>
 */
// Outcome: a person who works in German reads each widget setting in German; the fields are only built inside the configurator.
function widgetSettingWords(string $configurator, string $method): array
{
    $made = new ReflectionMethod($configurator, $method)->invoke(new $configurator);

    /** @var array<int, Component> $components */
    $components = is_array($made) ? $made : [$made];
    $words = [];

    foreach (Schema::make(new LayoutBuilderCoverageSchemaHarness)->components($components)->getFlatComponents(withHidden: true) as $field) {
        if (! $field instanceof Field) {
            continue;
        }

        $label = $field->getLabel();
        $words[$field->getName() . ' label'] = $label instanceof Htmlable ? $label->toHtml() : (string) $label;

        if ($field instanceof TextInput) {
            $words[$field->getName() . ' example'] = (string) $field->getPlaceholder();
        }
    }

    return $words;
}

it('shows the settings of a widget in German', function (string $configurator, string $method, array $places): void {
    /** @var class-string $configurator */
    $english = widgetSettingWords($configurator, $method);

    app()->setLocale('de');

    $german = widgetSettingWords($configurator, $method);

    foreach ($places as $place) {
        expect($english[$place])->not->toBe('')
            ->and($german[$place])->not->toBe('')
            ->not->toBe($english[$place]);
    }
})->with([
    'breadcrumbs' => [SystemWidgetConfigurator::class, 'presentationTabs', ['show_home label', 'show_parent label', 'show_current_page label', 'minimum_items label']],
    'call to action' => [CTASectionWidgetConfigurator::class, 'detailsTab', ['primary_button_text example', 'secondary_button_text example']],
    'hero banner' => [HeroBannerWidgetConfigurator::class, 'detailsTab', ['primary_button_text example', 'secondary_button_text example']],
]);

it('names the kind of each widget of a layout in German', function (): void {
    test()->actingAsAdmin();
    app()->setLocale('de');

    $widget = Widget::factory()->create(['key' => 'opening-hours']);
    $html = view('capell-layout-builder::components.infolists.entries.layout-widgets', [
        'getState' => static fn (): array => ['opening-hours'],
        'widgets' => collect([$widget]),
    ])->render();

    expect($html)->toContain('opening-hours')
        ->toContain('Typ:')
        ->not->toContain('Type:');
});
