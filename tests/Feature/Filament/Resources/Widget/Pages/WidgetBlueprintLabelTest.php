<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\EditWidget;
use Capell\LayoutBuilder\Filament\Resources\Widgets\Pages\ListWidgets;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Support\LayoutBuilderAdminRegistrar;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    resolve(LayoutBuilderAdminRegistrar::class)->register();
    test()->actingAsAdmin();
});

it('names the widget blueprint as a Blueprint on the edit page and the list filter', function (string $locale, string $oldLabel): void {
    app()->setLocale($locale);

    $blueprint = Blueprint::factory()->create(['name' => 'Hero banner', 'key' => 'hero-banner', 'type' => 'widget']);
    $widget = Widget::factory()->create(['name' => 'Home hero', 'blueprint_id' => $blueprint->getKey()]);

    Livewire::test(EditWidget::class, ['record' => $widget->getRouteKey()])
        ->assertSee('Blueprint: Hero banner')
        ->assertDontSee($oldLabel);

    Livewire::test(ListWidgets::class)
        ->assertTableFilterExists('blueprint_id', fn (SelectFilter $filter): bool => $filter->getLabel() === 'Blueprint');
})->with([
    'English' => ['en', 'Widget Type'],
    'German' => ['de', 'Widget-Typ'],
]);
