<?php

declare(strict_types=1);

use Capell\ContentSections\Filament\Resources\Sections\Pages\EditSection;
use Capell\ContentSections\Models\Section;
use Capell\Core\Models\Layout;
use Capell\LayoutBuilder\Livewire\Filament\LayoutBuilder;
use Capell\LayoutBuilder\Models\Widget;
use Capell\LayoutBuilder\Models\WidgetAsset;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

use function Pest\Livewire\livewire;

uses(CreatesAdminUser::class)->group('content');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('keeps the settings of a section that its screen does not show', function (): void {
    $section = Section::factory()->create(['meta' => ['variant' => 'pricing-matrix', 'demo_kit_seed' => true, 'icon' => 'heroicon-o-star']]);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->fillForm(['name' => 'Another name'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($section->refresh()->name)->toBe('Another name')
        ->and($section->meta)->toMatchArray(['variant' => 'pricing-matrix', 'demo_kit_seed' => true, 'icon' => 'heroicon-o-star']);
});

it('forgets a setting of a section that the editor clears on its screen', function (): void {
    $section = Section::factory()->create(['meta' => ['variant' => 'pricing-matrix', 'icon' => 'heroicon-o-star', 'color' => 'primary']]);

    livewire(EditSection::class, ['record' => $section->getRouteKey()])
        ->set('data.meta.icon')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($section->refresh()->meta['icon'] ?? null)->toBeNull()
        ->and($section->meta['variant'] ?? null)->toBe('pricing-matrix');
});

it('keeps the settings of a section that the window in the layout editor does not show', function (): void {
    $section = Section::factory()->create(['name' => 'Prices', 'meta' => ['variant' => 'pricing-matrix', 'demo_kit_seed' => true, 'icon' => 'heroicon-o-star']]);
    $widget = Widget::factory()->create(['key' => 'featured']);
    WidgetAsset::factory()->widget($widget)->asset($section)->occurrence(1)->create(['order' => 1]);
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => [['widget_key' => $widget->key, 'occurrence' => 1]]]]]);

    livewire(LayoutBuilder::class, ['layout' => $layout])
        ->callAction('editWidgetAsset', data: ['asset' => ['name' => 'Another name']], arguments: ['containerKey' => 'main', 'widgetIndex' => 0, 'index' => 0, 'type' => 'section'])
        ->assertHasNoActionErrors();

    // With Publishing Studio the window saves a draft of the section, and publishing puts that in its place.
    $saved = Section::query()->withoutGlobalScopes()->where('name', 'Another name')->sole();

    expect($saved->meta)->toMatchArray(['variant' => 'pricing-matrix', 'demo_kit_seed' => true, 'icon' => 'heroicon-o-star']);
});
